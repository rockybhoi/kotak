"""Optional, read-only recorder for Kotak's official SFeed SDK."""

import argparse
import asyncio
from contextlib import asynccontextmanager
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
MAX_CAPTURE_BYTES = 1024 * 1024 * 1024  # Match the streamed checkpoint disk budget.
CAPTURE_FOOTER_BYTES = 65536


class Capture:
    """Publish complete gzip members so the earlier capture survives a stopped runner."""

    def __init__(self, output):
        self.output = output
        self.pending = bytearray()
        self.written = os.fstat(output.fileno()).st_size
        self.finished = asyncio.Event()
        self.updated = asyncio.Event()
        self.future_diagnostics = {}

    def write(self, line):
        self.pending.extend(line.encode("utf-8"))
        if len(self.pending) >= 262144:
            self.publish()

    def flush(self):
        pass

    def publish(self):
        if not self.pending:
            return
        chunk = gzip.compress(self.pending, compresslevel=3, mtime=0)
        if self.written + len(chunk) > MAX_CAPTURE_BYTES - CAPTURE_FOOTER_BYTES:
            tail = json.loads(self.pending.rstrip(b"\n").rsplit(b"\n", 1)[-1])
            marker = (json.dumps({"ts": tail["ts"], "idx": {}, "research_stream": SOURCE,
                                  "research_capture_incomplete": True,
                                  "research_future_diagnostics": self.future_diagnostics}) + "\n").encode()
            footer = gzip.compress(marker, compresslevel=3, mtime=0)
            self.pending.clear()
            if self.written + len(footer) <= MAX_CAPTURE_BYTES:
                self.output.write(footer)
                self.output.flush()
                self.written += len(footer)
            self.updated.set()
            raise RuntimeError("Capture limit reached")
        self.output.write(chunk)
        self.output.flush()
        self.written += len(chunk)
        self.pending.clear()
        self.updated.set()

    async def forward(self, path, pipe):
        # Read both the restored prefix and new complete members from disk.
        with gzip.open(path, "rb") as source:
            while True:
                self.updated.clear()
                while chunk := source.read1(65536):
                    pipe.write(chunk)
                    await asyncio.wait_for(pipe.drain(), 5)
                if self.finished.is_set():
                    return
                await self.updated.wait()


def number(value):
    if isinstance(value, (int, float)) and math.isfinite(value) and value >= 0:
        return value
    return None


def normalize(message, received, diagnostics=None):
    quote_time = message.last_update_time
    price = number(message.last_traded_price)
    reason = None
    if not isinstance(quote_time, int) or quote_time <= 0:
        reason = "missing_timestamp"
    elif quote_time > received:
        reason = "future_timestamp"
    elif received - quote_time > MAX_QUOTE_AGE:
        reason = "stale_timestamp"
    elif not price:
        reason = "missing_price"
    if diagnostics is not None:
        field = reason or "accepted"
        diagnostics[field] = diagnostics.get(field, 0) + 1
    if reason:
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

    def write_control(self, received, directory, forward_lagging=False):
        if received == getattr(self, "control_checked", None):
            return
        self.control_checked = received
        stopped = (directory / "KILL").is_file()
        paused = (directory / "PAUSE").is_file()
        shutdown = directory / "cloud_shutdown"
        if shutdown.is_file():
            try:
                stopped = stopped or shutdown.read_text().strip() == datetime.fromtimestamp(received, IST).date().isoformat()
            except OSError:
                stopped = True
        control = (paused or stopped or forward_lagging, stopped, forward_lagging)
        if control != getattr(self, "control", None):
            self.control = control
            self.output.write(json.dumps({"ts": received, "idx": {}, "research_stream": SOURCE,
                                          "research_paused": control[0], "research_kill": control[1],
                                          "research_forward_lagging": control[2]}) + "\n")

    def valid_pins(self, pins, now):
        return {key for key in pins if key in self.options and self.options[key][1]["e"] >= now}

    def wanted(self, pins, now, budget=8500):
        result = set(self.future.values()) | self.valid_pins(pins, now)
        if len(result) > MAX_TOKENS:
            raise ValueError("Pinned contracts exceed the recorder subscription limit")
        wings = []
        for name, key in self.future.items():
            future = self.quotes.get(key)
            if not future or not 0 <= now - future["quote_ts"] <= MAX_QUOTE_AGE:
                continue
            available = [(token, c) for token, (index, c) in self.options.items() if index == name and c["e"] >= now]
            recent = self.completed.get(name, [])
            volatility = max([bar["h"] - bar["l"] for bar in recent] or [0])
            for expiry in sorted({c["e"] for _, c in available})[:2]:
                current = [(token, c) for token, c in available if c["e"] == expiry]
                groups = {}
                for token, contract in current:
                    groups.setdefault(contract["k"], []).append((token, contract))
                nearest = sorted(groups, key=lambda strike: (abs(strike - future["ltp"]), strike))
                # Retain a calibration core for parity. Evaluate wings in rank order across indices.
                core = nearest[: self.offsets]
                for strike in core:
                    keys = {token for token, _ in groups[strike]}
                    if len(result | keys) <= MAX_TOKENS:
                        result.update(keys)
                if not nearest:
                    continue
                grid = sorted(groups)
                step = min((b - a for a, b in zip(grid, grid[1:])), default=0)
                radius = max(step * (2 * self.offsets), 4 * volatility)
                for strike in nearest[self.offsets:]:
                    distance = abs(strike - future["ltp"])
                    if distance > radius:
                        break
                    keys = {token for token, _ in groups[strike]}
                    confirmed = any(
                        (q := self.quotes.get(token)) and 0 <= now - q["quote_ts"] <= MAX_QUOTE_AGE
                        and q.get("ask") and q.get("bid") and q["ask"] >= q["bid"] > 0
                        and q["ask"] * contract.get("l", 0) <= budget
                        and min(q.get("ask_qty") or 0, q.get("bid_qty") or 0) >= contract.get("l", 0) > 0
                        for token, contract in groups[strike])
                    # Reserve a band of exploratory wings too, otherwise cold strikes never get quotes.
                    wings.append((0 if confirmed else 1, distance / max(radius, 1), expiry, name, strike, keys))
        wings.sort(key=lambda row: row[:-1])
        exploration_limit = len(result) + (MAX_TOKENS - len(result)) // 4
        for observed, *_, keys in wings:
            if observed and len(result | keys) <= exploration_limit:
                result.update(keys)
        for *_, keys in wings:
            if len(result | keys) <= MAX_TOKENS:
                result.update(keys)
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
        self.output.write(json.dumps({"ts": received, "research_stream": SOURCE, "idx": market,
                                     "research_reset": reset}, allow_nan=False) + "\n")
        self.output.flush()


@asynccontextmanager
async def forward_research(args):
    if not args.forward_report:
        yield None
        return
    args.forward_report.with_suffix(args.forward_report.suffix + ".final").unlink(missing_ok=True)
    try:
        child = await asyncio.create_subprocess_exec("php", "-d", "memory_limit=384M",
            str(Path(__file__).resolve().parents[1] / "research.php"), "--stream=php://stdin",
            "--forward-report=" + str(args.forward_report), stdin=asyncio.subprocess.PIPE,
            stdout=asyncio.subprocess.DEVNULL, stderr=asyncio.subprocess.DEVNULL)
    except OSError:
        yield None
        return
    try:
        yield child.stdin
    finally:
        child.stdin.close()
        try:
            await asyncio.wait_for(child.wait(), 5)
        except TimeoutError:
            child.kill()
            await child.wait()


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
    async with forward_research(args) as forward:
        await capture(args, plan, compressed, forward, url, user, auth, end,
                      SFeedScrip, SFeedWebSocket, WsToken, NotConnectedError)


async def capture(args, plan, compressed, forward, url, user, auth, end,
                  SFeedScrip, SFeedWebSocket, WsToken, NotConnectedError):
    status_path = args.output.parent / f"research-capture-{plan['day']}.json"
    previous = []
    if compressed and args.output.exists():
        status = json.loads(status_path.read_text(encoding="utf-8"))
        if status["bytes"] != args.output.stat().st_size or not status["sealed"]:
            raise RuntimeError("Previous capture could not be verified")
        previous = status["phases"]

    phase = {"start": int(time.time()), "end": None, "cutoff": int(end)}

    def save_status(sealed, size):
        staged = status_path.with_suffix(".tmp")
        staged.write_text(json.dumps({"sealed": sealed, "bytes": size, "phases": [*previous, phase]}), encoding="utf-8")
        staged.replace(status_path)

    with (args.output.open("ab") if compressed else args.output.open("x", encoding="utf-8")) as handle:
        output = Capture(handle) if compressed else handle
        recorder = Recorder(plan["indices"], output, args.strikes_each_side)
        futures_by_key = {key: name for name, key in recorder.future.items()}
        market_open = datetime.fromisoformat(plan["day"] + "T09:15:00").replace(tzinfo=IST).timestamp()
        futures_stats = {name: {"subscribed": 0, "accepted": 0} for name in recorder.future}
        if compressed:
            output.future_diagnostics = futures_stats
            save_status(False, output.written)
        ws = SFeedWebSocket(url=url, user=user, auth=auth)

        def reset():
            recorder.reset()
            recorder.write(int(time.time()), {}, reset=True)

        ws.on_connect = reset
        ws.on_disconnect = reset
        async with ws:
            subscribed = set()
            sent_at = {}
            pending = None
            forward_lagging = args.forward_report is not None

            def track_pending(stage, at, quote_ts=None):
                event = {"stage": stage, "symbol": pending["symbol"], "signal_ts": pending["signal_ts"],
                         "signal_at": pending["signal_at"], "published_at": pending["published_at"], "at": at,
                         "subscription_at": sent_at.get(pending["token"]), "quote_ts": quote_ts}
                recorder.output.write(json.dumps({"ts": int(at), "idx": {}, "research_stream": SOURCE,
                                                  "research_pending_quote": event}) + "\n")

            async def flush_capture():
                while True:
                    await asyncio.sleep(0.25)
                    output.publish()

            async def update_subscriptions():
                nonlocal subscribed, pending, forward_lagging
                next_refresh = 0
                while time.time() < end:
                    now = int(time.time())
                    pins = json.loads(args.pins.read_text(encoding="utf-8")) if args.pins and args.pins.exists() else []
                    budget = plan.get("premium_budget", 8500)
                    watch = None
                    forward_lagging = args.forward_report is not None
                    if args.forward_report and args.forward_report.exists():
                        status = json.loads(args.forward_report.read_text(encoding="utf-8"))
                        forward_lagging = not 0 <= now - status["as_of"] <= MAX_QUOTE_AGE
                        if 0 <= now - status["as_of"] <= 30:
                            budget = min(budget, status.get("available_capital", budget))
                            for item in status["watch"]:
                                index, token = item.split("|", 1)
                                if index in recorder.future:
                                    pins.append([recorder.future[index][0], token])
                            if status.get("pending") and status.get("published_at"):
                                watch = status["pending"] | {"published_at": status["published_at"]}
                                index, token = watch["key"].split("|", 1)
                                if index in recorder.future:
                                    watch["token"] = (recorder.future[index][0], token)
                                else:
                                    watch = None
                    if watch is None or pending is None or watch["published_at"] != pending["published_at"]:
                        pending = watch
                        if pending is not None:
                            track_pending("already_subscribed" if pending["token"] in subscribed else "watch_seen", time.time())
                    active = recorder.valid_pins({tuple(pair) for pair in pins}, now)
                    refresh = now >= next_refresh
                    # Keep the existing broad chain until its normal refresh unless a pin needs space.
                    wanted = subscribed | active
                    if refresh or len(wanted) > MAX_TOKENS:
                        wanted = recorder.wanted(active, now, budget)
                    try:
                        if subscribed - wanted:
                            await ws.unsubscribe_depth([WsToken(*key) for key in sorted(subscribed - wanted)])
                            for key in subscribed - wanted:
                                sent_at.pop(key, None)
                            subscribed &= wanted
                        if wanted - subscribed:
                            added = wanted - subscribed
                            for key in added & futures_by_key.keys():
                                stat = futures_stats[futures_by_key[key]]
                                stat["requested"] = stat.get("requested", 0) + 1
                            await ws.subscribe_depth([WsToken(*key) for key in sorted(added)])
                            sent_at.update(dict.fromkeys(added, time.time()))
                            if pending and pending["token"] in added:
                                track_pending("subscription_sent", sent_at[pending["token"]])
                            for key in added & futures_by_key.keys():
                                futures_stats[futures_by_key[key]]["subscribed"] += 1
                            subscribed = wanted
                        if refresh:
                            next_refresh = now + REFRESH_SECONDS
                    except NotConnectedError:
                        # Let the SDK reconnect and restore its previous subscriptions.
                        pass
                    await asyncio.sleep(1)

            async def receive():
                async for message in ws:
                    now = int(time.time())
                    if now >= end:
                        return
                    if isinstance(message, SFeedScrip):
                        key = (message.exchange_segment, str(message.instrument_token))
                        if key not in recorder.options and key not in recorder.future.values():
                            continue
                        index = futures_by_key.get(key)
                        quote = normalize(message, now, futures_stats[index] if index is not None and now >= market_open else None)
                        if quote is not None:
                            if compressed:
                                recorder.write_control(now, args.plan.parent, forward_lagging)
                            recorder.update(key, quote, now)
                            if (pending and key == pending["token"] and not pending.get("observed")
                                    and quote["quote_ts"] > pending["quote_ts"]):
                                pending["observed"] = True
                                track_pending("fresh_quote", time.time(), quote["quote_ts"])

            async def wait_for_stop():
                while not (args.stop_file and args.stop_file.exists()):
                    await asyncio.sleep(1)

            tasks = {asyncio.create_task(update_subscriptions()), asyncio.create_task(receive()),
                     asyncio.create_task(wait_for_stop())}
            if compressed:
                tasks.add(asyncio.create_task(flush_capture()))
            forward_task = asyncio.create_task(output.forward(args.output, forward)) if compressed and forward else None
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
                    phase["end"] = int(time.time())
                    complete = sys.exc_info()[1] is None and phase["end"] >= int(end) - 1
                    if not complete:
                        phase["incomplete"] = True
                    try:
                        if output.written < MAX_CAPTURE_BYTES - CAPTURE_FOOTER_BYTES:
                            output.write(json.dumps({"ts": phase["end"], "research_stream": SOURCE, "idx": {},
                                                     "research_capture_incomplete": not complete,
                                                     "research_future_diagnostics": futures_stats}) + "\n")
                            output.publish()
                        save_status(True, output.written)
                    finally:
                        output.finished.set()
                        output.updated.set()
                        if forward_task is not None:
                            try:
                                await asyncio.wait_for(forward_task, 15)
                            except (OSError, EOFError, TimeoutError):
                                pass  # The archive is independent of the forward pipe.


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--plan", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--pins", type=Path, help="Optional JSON array of [segment, token] pairs to retain")
    parser.add_argument("--strikes-each-side", type=int, choices=range(2, 11), default=5)
    parser.add_argument("--session-stdin", action="store_true", help="Read session from a private pipe and append gzip")
    parser.add_argument("--stop-file", type=Path)
    parser.add_argument("--until", default="15:30:00")
    parser.add_argument("--forward-report", type=Path)
    try:
        asyncio.run(record(parser.parse_args()))
    except Exception as error:
        # SDK exceptions may include session metadata.
        sys.exit("SFeed recording stopped: " + type(error).__name__)
