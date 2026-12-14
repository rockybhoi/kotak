import asyncio
import gzip
import io
import json
import hashlib
import random
import unittest
import tempfile
import time
from pathlib import Path
from types import SimpleNamespace

from sfeed import Capture, MAX_TOKENS, Recorder, capture, normalize


class SFeedTests(unittest.TestCase):
    def setUp(self):
        options = [
            {"tk": str(strike), "e": 9000, "k": strike, "t": "CE"}
            for strike in range(100, 130)
        ]
        self.output = io.StringIO()
        self.recorder = Recorder({"SENSEX": {"segment": "bse_fo", "future": "1", "options": options}},
                                 self.output, offsets=2)
        self.future = ("bse_fo", "1")

    def quote(self, ts, price=112, oi=None):
        return dict(quote_ts=ts, ltp=price, prev_close=110, volume=None, oi=oi)

    def rows(self):
        return [json.loads(row) for row in self.output.getvalue().splitlines()]

    def test_timestamp_book_and_missing_fields(self):
        message = SimpleNamespace(last_update_time=100, last_traded_price=10, open_interest=0,
                                  volume_traded_today=0, close_price=9,
                                  buy=[SimpleNamespace(price=9.8, quantity=20)], sell=[])
        q = normalize(message, 101)
        self.assertEqual(q["bid_qty"], 20)
        self.assertIsNone(q["ask"])
        self.assertIsNone(q["volume"])
        self.assertIsNone(q["oi"])
        self.assertIsNone(normalize(message, 99))
        self.assertIsNone(normalize(message, 116))

    def test_dynamic_subscriptions_pin_active_contracts(self):
        self.assertEqual(self.recorder.wanted(set(), 500), {self.future})
        self.recorder.update(self.future, self.quote(500), 500)
        pinned = ("bse_fo", "128")
        wanted = self.recorder.wanted({pinned}, 500)
        self.assertIn(("bse_fo", "112"), wanted)
        self.assertIn(pinned, wanted)
        self.recorder.update(self.future, self.quote(505, 123), 505)
        moved = self.recorder.wanted({pinned}, 505)
        self.assertNotIn(("bse_fo", "112"), moved)
        self.assertIn(pinned, moved)

    def test_bars_require_continuity_and_disconnect_drops_partial_bars(self):
        for ts in range(600, 901, 5):
            self.recorder.update(self.future, self.quote(ts), ts)
        self.assertEqual(len([r for r in self.rows() if "c" in r["idx"]["SENSEX"]]), 5)
        self.assertEqual(self.rows()[-1]["idx"]["SENSEX"]["c5"]["t"], 600)
        self.assertIsNone(self.rows()[-1]["idx"]["SENSEX"]["c5"]["v"])
        self.recorder.reset()
        self.recorder.write(902, {}, reset=True)
        self.recorder.update(self.future, self.quote(960), 960)
        self.assertNotIn("c", self.rows()[-1]["idx"]["SENSEX"])

    def test_expansion_uses_only_recorded_volatility_and_keeps_paired_books_bounded(self):
        available = [
            {"tk": f"{strike}-{side}", "e": 9000, "k": strike, "t": side, "l": 20}
            for strike in range(83000, 86100, 100) for side in ("CE", "PE")
        ]
        recorder = Recorder({"SENSEX": {"segment": "bse_fo", "future": "1", "options": available}},
                            self.output, offsets=5)
        recorder.update(self.future, self.quote(500, price=84177), 500)
        desired = recorder.wanted(set(), 500)
        self.assertIn(("bse_fo", "85000-CE"), desired)
        self.assertIn(("bse_fo", "85000-PE"), desired)
        self.assertNotIn(("bse_fo", "85800-CE"), desired)
        recorder.completed["SENSEX"] = [{"l": 83900, "h": 84400}]
        widened = recorder.wanted(set(), 500)
        self.assertIn(("bse_fo", "85800-CE"), widened)
        self.assertLessEqual(len(widened), MAX_TOKENS)

    def test_forward_pin_subscribes_before_normal_refresh_and_retries_disconnect(self):
        class Offline(Exception):
            pass

        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            args = SimpleNamespace(output=root / "capture.jsonl", strikes_each_side=2,
                                   pins=None, forward_report=root / "forward.json", stop_file=root / "stop")
            subscriptions = []
            messages = asyncio.Queue()
            now = int(time.time())
            plan = {"day": "2026-12-14", "indices": {"SENSEX": {"segment": "bse_fo", "future": "1",
                    "options": [{"tk": "128", "e": now + 60, "s": "TEST-PIN"}]}}}

            class Socket:
                def __init__(self, **kwargs):
                    pass

                async def __aenter__(self):
                    return self

                async def __aexit__(self, *args):
                    pass

                async def __aiter__(self):
                    while True:
                        yield await messages.get()

                async def subscribe_depth(self, keys):
                    subscriptions.append(keys)
                    if len(subscriptions) == 1:
                        signal_at = time.time()
                        args.forward_report.write_text(json.dumps({"as_of": now, "watch": ["SENSEX|128"],
                            "published_at": time.time(), "pending": {"key": "SENSEX|128", "signal_ts": now,
                            "signal_at": signal_at, "quote_ts": now - 1, "symbol": "TEST-PIN"}}), encoding="utf-8")
                    elif len(subscriptions) == 2:
                        raise Offline
                    else:
                        messages.put_nowait(SimpleNamespace(exchange_segment="bse_fo", instrument_token=128,
                            last_update_time=int(time.time()), last_traded_price=10, open_interest=100,
                            volume_traded_today=50, close_price=9, buy=[], sell=[]))
                        args.stop_file.touch()

                async def unsubscribe_depth(self, keys):
                    raise AssertionError("Adding a pin must preserve the subscribed future")

            asyncio.run(capture(args, plan, False, None, None, None, None, time.time() + 4,
                                SimpleNamespace, Socket, lambda *key: key, Offline))
            self.assertEqual(subscriptions, [[self.future], [("bse_fo", "128")], [("bse_fo", "128")]])
            records = [json.loads(line) for line in args.output.read_text(encoding="utf-8").splitlines()]
            stages = {row["research_pending_quote"]["stage"]: row["research_pending_quote"]
                      for row in records if "research_pending_quote" in row}
            submitted, fresh = stages["subscription_sent"], stages["fresh_quote"]
            self.assertLess(submitted["at"] - submitted["published_at"], 3)
            self.assertLess(fresh["at"] - submitted["at"], 1)
            print(f"Mock pending pin: publish to send {submitted['at'] - submitted['published_at']:.3f}s, "
                  f"send to fresh quote {fresh['at'] - submitted['at']:.3f}s (one forced disconnect)")

    def test_duplicate_and_older_rows_are_ignored(self):
        self.recorder.update(self.future, self.quote(620, oi=50), 620)
        self.recorder.update(self.future, self.quote(620, oi=50), 621)
        self.recorder.update(self.future, self.quote(619, oi=51), 621)
        self.recorder.update(self.future, self.quote(621, oi=52), 621)
        self.assertEqual(len(self.rows()), 2)
        self.assertEqual(self.rows()[-1]["idx"]["SENSEX"]["fq"]["oi_change"], 2)

    def test_compressed_phase_append_keeps_complete_chunks(self):
        with tempfile.TemporaryFile() as output:
            first = Capture(output)
            first.write('{"phase":1}\n')
            first.publish()
            second = Capture(output)
            second.write('{"phase":2}\n')
            second.publish()
            output.seek(0)
            self.assertEqual(gzip.decompress(output.read()).decode().splitlines(), ['{"phase":1}', '{"phase":2}'])

    def test_full_session_capture_exceeds_previous_limit_and_preserves_order_and_depth(self):
        rng = random.Random(42)
        expected = hashlib.sha256()
        opened, handover, closed = 1797306300, 1797316380, 1797328800
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "capture.gz"
            for start, end in ((opened, handover), (handover, closed + 1)):
                with path.open("ab") as handle:
                    recorder = Capture(handle)
                    for ts in range(start, end):
                        for token in range(10):
                            book = {side: [{"price": rng.randrange(1000, 15000) / 100,
                                            "qty": rng.randrange(1, 1000) * 20} for _ in range(5)]
                                    for side in ("bid_depth", "ask_depth")}
                            quote = dict(book, quote_ts=ts, bid=100.0, ask=100.1, oi=rng.randrange(1000000),
                                         ltp=100.05, prev_close=95.0)
                            row = json.dumps({"ts": ts, "idx": {"SENSEX": {"ch": [{"tk": str(token), "q": quote}]}}}) + "\n"
                            expected.update(row.encode())
                            recorder.write(row)
                    recorder.publish()
            self.assertGreater(path.stat().st_size, 12 * 1024 * 1024)
            print(f"Full-session fixture: {10 * (closed - opened + 1):,} rows, {path.stat().st_size:,} compressed bytes")
            actual = hashlib.sha256()
            with gzip.open(path, "rb") as handle:
                for line in handle:
                    actual.update(line)
            self.assertEqual(expected.digest(), actual.digest())

    def test_forward_catches_up_and_reads_appended_members_after_eof(self):
        async def exercise(path):
            class Pipe:
                received = bytearray()

                def write(self, chunk):
                    self.received.extend(chunk)

                async def drain(self):
                    await asyncio.sleep(0)

            with path.open("ab") as handle:
                capture_file = Capture(handle)
                pipe = Pipe()
                job = asyncio.create_task(capture_file.forward(path, pipe))
                for line in ('{"phase":1}\n', '{"phase":2}\n'):
                    await asyncio.sleep(0.01)  # Let the reader reach the current file end.
                    capture_file.write(line)
                    capture_file.publish()
                capture_file.finished.set()
                await asyncio.wait_for(job, 1)
                self.assertEqual(bytes(pipe.received).splitlines(), [b'{"phase":1}', b'{"phase":2}'])

        with tempfile.TemporaryDirectory() as directory:
            asyncio.run(exercise(Path(directory) / "capture.gz"))

    def test_capture_cap_keeps_a_durable_incomplete_marker(self):
        from unittest.mock import patch

        with tempfile.TemporaryFile() as output, patch("sfeed.MAX_CAPTURE_BYTES", 300):
            capture = Capture(output)
            capture.write('{"ts":620,"idx":{"NIFTY":{"fq":{"quote_ts":620,"ltp":26000}}}}\n')
            with self.assertRaisesRegex(RuntimeError, "Capture limit reached"):
                capture.publish()
            output.seek(0)
            archive = output.read()
            self.assertLessEqual(len(archive), 300)
            marker = json.loads(gzip.decompress(archive))
            self.assertTrue(marker["research_capture_incomplete"])
            self.assertEqual(marker["ts"], 620)
