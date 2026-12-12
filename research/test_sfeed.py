import gzip
import io
import json
import unittest
import tempfile
from types import SimpleNamespace

from sfeed import Capture, Recorder, normalize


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
