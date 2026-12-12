"""Optional, read-only recorder for Kotak's official SFeed SDK."""

import argparse
import asyncio
import gzip
from datetime import datetime, timedelta, timezone
import json
import math
import os
from pathlib import Path
import sys
import time
from urllib.parse import urlparse

IST = timezone(timedelta(hours=5, minutes=30))
SOURCE = "kotak-sfeed"
MAX_TOKENS = 200
REFRESH_SECONDS = 15
MAX_QUOTE_AGE = 15


class Capture:
    """Publish complete gzip members so the earlier capture survives a stopped runner."""

    def __init__(self, output):
        self.output = output
        self.pending = bytearray()
        self.written = os.fstat(output.fileno()).st_size

    def write(self, line):
        self.pending.extend(line.encode("utf-8"))
        if len(self.pending) >= 65536:
            self.publish()

    def flush(self):
        pass

    def publish(self):
        if not self.pending:
            return
        chunk = gzip.compress(self.pending, compresslevel=3, mtime=0)
        if self.written + len(chunk) > 12 * 1024 * 1024:
            raise RuntimeError("Capture limit reached")
        self.output.write(chunk)
        self.output.flush()
        self.written += len(chunk)
        self.pending.clear()


def number(value):
    if isinstance(value, (int, float)) and math.isfinite(value) and value >= 0:
        return value
    return None


def normalize(message, received):
    quote_time = message.last_update_time
    price = number(message.last_traded_price)
    if not isinstance(quote_time, int) or not 0 <= received - quote_time <= MAX_QUOTE_AGE or not price:
        return None
    # The SDK can expose zero for fields the wire feed did not populate.
    quote = {
        "quote_ts": quote_time,
        "ltp": price,
        "oi": number(message.open_interest) or None,
        "volume": number(message.volume_traded_today) or None,
        "prev_close": number(message.close_price) or None,
    }
    for name, depth in (("bid", message.buy), ("ask", message.sell)):
        quote[name] = (number(depth[0].price) or None) if depth else None
        quote[name + "_qty"] = (number(depth[0].quantity) or None) if depth else None
        quote[name + "_depth"] = [{"price": number(row.price), "qty": number(row.quantity)} for row in depth]
    return quote


class Recorder:
    def __init__(self, plan, output, offsets):
        self.future = {name: (spec["segment"], str(spec["future"])) for name, spec in plan.items()}
        self.options = {(spec["segment"], str(contract["tk"])): (name, contract)
                        for name, spec in plan.items() for contract in spec["options"]}
        if not self.future or len(self.future) > MAX_TOKENS:
            raise ValueError("Invalid futures universe")
        self.output = output
        self.offsets = offsets
        self.reset()

    def reset(self):
        self.quotes = {}
        self.bars = {}
        self.completed = {}

    def wanted(self, pins, now):
        valid_pins = {key for key in pins if key in self.options and self.options[key][1]["e"] >= now}
        result = set(self.future.values()) | valid_pins
        if len(result) > MAX_TOKENS:
            raise ValueError("Pinned contracts exceed the recorder subscription limit")
        ranked = []
        for name, key in self.future.items():
            future = self.quotes.get(key)
            if not future or now - future["quote_ts"] > MAX_QUOTE_AGE:
                continue
            available = [(token, c) for token, (index, c) in self.options.items() if index == name and c["e"] >= now]
            for expiry in sorted({c["e"] for _, c in available})[:2]:
                current = [(token, c) for token, c in available if c["e"] == expiry]
                nearest = sorted({c["k"] for _, c in current}, key=lambda strike: (abs(strike - future["ltp"]), strike))
                strikes = set(nearest[: 2 * self.offsets + 1])
                ranked.extend((abs(c["k"] - future["ltp"]) / future["ltp"], token)
                              for token, c in current if c["k"] in strikes)
        for _, key in sorted(ranked):
            if len(result) == MAX_TOKENS:
                break
            result.add(key)
        return result

    def update(self, key, q, received):
        previous = self.quotes.get(key)
        if previous and (q["quote_ts"] < previous["quote_ts"] or q == previous):
            return
        self.quotes[key] = q
        record = dict(q)
        if previous and q["oi"] is not None and previous["oi"] is not None:
            record["oi_change"] = q["oi"] - previous["oi"]
        if key in self.options:
            index, contract = self.options[key]
            market = {"ch": [dict(contract, q=record)]}
        else:
            index = next(name for name, token in self.future.items() if token == key)
            market = {"fq": record, "pc": q["prev_close"]}
            minute = q["quote_ts"] // 60 * 60
            bar = self.bars.get(index)
            if bar and minute > bar["t"]:
                # Only publish a closed bar if we observed the transition into its next minute.
                if minute == bar["t"] + 60 and bar["full"] and q["quote_ts"] - previous["quote_ts"] <= MAX_QUOTE_AGE:
                    closed = {field: bar[field] for field in ("t", "o", "h", "l", "c", "v")}
                    market["c"] = closed
                    complete = self.completed.setdefault(index, [])
                    complete.append(closed)
                    del complete[:-5]
                    if len(complete) == 5 and minute % 300 == 0 and complete[0]["t"] == minute - 300:
                        volumes = [c["v"] for c in complete]
                        market["c5"] = {"t": complete[0]["t"], "o": complete[0]["o"],
                                        "h": max(c["h"] for c in complete), "l": min(c["l"] for c in complete),
                                        "c": closed["c"], "v": sum(volumes) if None not in volumes else None}
                bar = None
            price = q["ltp"]
            delta = None
            if previous and q["volume"] is not None and previous["volume"] is not None:
                if q["volume"] >= previous["volume"] and q["quote_ts"] - previous["quote_ts"] <= MAX_QUOTE_AGE:
                    delta = q["volume"] - previous["volume"]
            if bar is None:
                full = q["quote_ts"] - minute <= MAX_QUOTE_AGE
                self.bars[index] = {"t": minute, "o": price, "h": price, "l": price,
                                    "c": price, "v": delta, "full": full}
            else:
                bar.update(h=max(price, bar["h"]), l=min(price, bar["l"]), c=price)
                bar["full"] = bar["full"] and q["quote_ts"] - previous["quote_ts"] <= MAX_QUOTE_AGE
                bar["v"] = bar["v"] + delta if bar["v"] is not None and delta is not None else None
        self.write(received, {index: market})

    def write(self, received, market, reset=False):
        print(json.dumps({"ts": received, "research_stream": SOURCE, "idx": market,
                          "research_reset": reset}, allow_nan=False), file=self.output, flush=True)


async def record(args):
    from neo_api_client.websocket.feed import SFeedScrip, SFeedWebSocket, WsToken
    from neo_api_client.websocket.feed.exceptions import NotConnectedError

    session = json.loads(sys.stdin.readline(8192)) if args.session_stdin else {}
    url = session.get("url") or os.environ.get("KOTAK_SFEED_URL", "wss://sfeed.kotaksecurities.com/apifeed")
    endpoint = urlparse(url)
    if (endpoint.scheme != "wss" or not (endpoint.hostname or "").endswith(".kotaksecurities.com")
            or endpoint.username is not None or endpoint.password is not None or endpoint.port not in (None, 443)
            or endpoint.query or endpoint.fragment):
        raise ValueError("Unexpected SFeed host")
    user = session.get("user") or os.environ["KOTAK_SFEED_USER"]
    auth = session.get("auth") or os.environ["KOTAK_SFEED_AUTH"]
    plan = json.loads(args.plan.read_text(encoding="utf-8"))
    today = datetime.now(IST).date().isoformat()
    if plan["day"] != today:
        raise ValueError("Instrument plan must match the current trading date")
    end = datetime.fromisoformat(today + "T" + args.until).replace(tzinfo=IST).timestamp()
    if time.time() >= end:
        raise ValueError("Research recording session has ended")
    args.output.parent.mkdir(parents=True, exist_ok=True)
    compressed = args.session_stdin
    with (args.output.open("ab") if compressed else args.output.open("x", encoding="utf-8")) as handle:
        output = Capture(handle) if compressed else handle
        recorder = Recorder(plan["indices"], output, args.strikes_each_side)
        ws = SFeedWebSocket(url=url, user=user, auth=auth)

        def reset():
            recorder.reset()
            recorder.write(int(time.time()), {}, reset=True)

        ws.on_connect = reset
        ws.on_disconnect = reset
        async with ws:
            subscribed = set()

            async def update_subscriptions():
                nonlocal subscribed
                while time.time() < end:
                    pins = json.loads(args.pins.read_text(encoding="utf-8")) if args.pins and args.pins.exists() else []
                    wanted = recorder.wanted({tuple(pair) for pair in pins}, int(time.time()))
                    try:
                        if subscribed - wanted:
                            await ws.unsubscribe_depth([WsToken(*key) for key in sorted(subscribed - wanted)])
                            subscribed &= wanted
                        if wanted - subscribed:
                            await ws.subscribe_depth([WsToken(*key) for key in sorted(wanted - subscribed)])
                            subscribed = wanted
                    except NotConnectedError:
                        # Let the SDK reconnect and restore its previous subscriptions.
                        pass
                    await asyncio.sleep(REFRESH_SECONDS)

            async def receive():
                async for message in ws:
                    now = int(time.time())
                    if now >= end:
                        return
                    if isinstance(message, SFeedScrip):
                        key = (message.exchange_segment, str(message.instrument_token))
                        if key not in recorder.options and key not in recorder.future.values():
                            continue
                        quote = normalize(message, now)
                        if quote is not None:
                            recorder.update(key, quote, now)

            async def wait_for_stop():
                while not (args.stop_file and args.stop_file.exists()):
                    await asyncio.sleep(1)

            tasks = {asyncio.create_task(update_subscriptions()), asyncio.create_task(receive()),
                     asyncio.create_task(wait_for_stop())}
            try:
                done, _ = await asyncio.wait(tasks, timeout=max(0, end - time.time()),
                                             return_when=asyncio.FIRST_COMPLETED)
                for task in done:
                    task.result()
            finally:
                for task in tasks:
                    task.cancel()
                await asyncio.gather(*tasks, return_exceptions=True)
                if compressed:
                    output.publish()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--plan", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--pins", type=Path, help="Optional JSON array of [segment, token] pairs to retain")
    parser.add_argument("--strikes-each-side", type=int, choices=range(2, 11), default=5)
    parser.add_argument("--session-stdin", action="store_true", help="Read session from a private pipe and append gzip")
    parser.add_argument("--stop-file", type=Path)
    parser.add_argument("--until", default="15:30:00")
    try:
        asyncio.run(record(parser.parse_args()))
    except Exception as error:
        # SDK exceptions may include session metadata.
        sys.exit("SFeed recording stopped: " + type(error).__name__)
