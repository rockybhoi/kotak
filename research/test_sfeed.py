import gzip
import io
import json
import unittest
import tempfile
from types import SimpleNamespace

from sfeed import Capture, MAX_TOKENS, Recorder, normalize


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
