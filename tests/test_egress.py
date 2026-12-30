import importlib.util
import json
from contextlib import redirect_stderr
from datetime import datetime
from io import StringIO
from types import SimpleNamespace
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
from zoneinfo import ZoneInfo

spec = importlib.util.spec_from_file_location('meter', Path(__file__).parents[1] / 'tools/sample-egress.py')
meter = importlib.util.module_from_spec(spec)
spec.loader.exec_module(meter)


class Sampling(unittest.TestCase):
    def setUp(self):
        self.now = int(datetime(2028, 2, 2, 6, tzinfo=ZoneInfo('UTC')).timestamp())
        self.entry = dict(name='East', interface='eth0', day=1, zone='UTC', command=['vnstat'])
        self.first = self.now - 30 * 3600
        self.data = dict(name='eth0', updated={'timestamp': self.now}, created={'timestamp': self.first},
                         traffic=dict(day=[dict(timestamp=self.first, rx=20, tx=30),
                                           dict(timestamp=self.now-6*3600, rx=10, tx=15)]))

    def read(self, previous=None, now=None):
        return meter.sample(self.entry, previous or {}, now or self.now, lambda _: self.data)

    def test_counter_and_rate(self):
        first = self.read()
        self.assertEqual((first['used'], first['daily']), (75, 0))
        later = self.now + 10800
        self.data['updated']['timestamp'] = later
        self.data['traffic']['day'][-1]['tx'] += 10
        self.assertEqual(self.read(first, later)['daily'], 80)
        self.data['traffic']['day'][-1]['tx'] = 0
        self.assertFalse(self.read(first, later)['ok'])

    def test_complete_hours_only(self):
        self.data['traffic']['hour'] = [dict(timestamp=self.first+i*3600, rx=1, tx=2) for i in range(31)]
        self.assertEqual(self.read()['daily'], 72)

    def test_invalid_and_stale(self):
        first = self.read()
        self.data['traffic']['day'][-1]['rx'] = -20
        stale = self.read(first)
        self.assertEqual((stale['ok'], stale['at'], stale['used']), (False, self.now, 75))
        self.assertNotIn('used', self.read(first, self.now + 31 * 86400))
        self.assertFalse(self.read(now=self.now+901)['ok'])
        self.assertRaises(ValueError, meter.validate, {'a': self.entry, 'b': self.entry})

    def test_leap_day_and_month_end(self):
        zone = ZoneInfo('Asia/Tokyo')
        start, end = meter.cycle(datetime(2028, 2, 29, tzinfo=zone), 31)
        self.assertEqual((start.day, end.day), (29, 31))
        self.assertEqual(meter.cycle(datetime(2028, 2, 28, tzinfo=zone), 31)[1], start)

    def test_retry_and_redaction(self):
        deadline = meter.time.monotonic() + 100
        raw = json.dumps({'interfaces': [self.data]}).encode()
        error = meter.subprocess.CalledProcessError(7, ['private-command'])
        with patch.object(meter.time, 'time', return_value=self.now), \
                patch.object(meter.time, 'sleep') as wait, \
                patch.object(meter.subprocess, 'run', side_effect=[error, SimpleNamespace(stdout=raw)]) as read, \
                redirect_stderr(StringIO()) as log:
            result = meter.sample_registered('east', self.entry, {}, self.now, deadline)
        self.assertEqual(read.call_count, 2)
        wait.assert_called_once_with(5)
        self.assertEqual((result['ok'], result['used']), (True, 75))
        self.assertIn('recovered', log.getvalue())
        self.assertIn('command_exit_7', log.getvalue())
        self.assertNotIn('private-command', log.getvalue())
        self.assertNotIn('errors', result)

    def test_no_retry_after_deadline_or_at_boundary(self):
        previous = self.read()
        boundary = previous['end'] - 10
        for at, budget in [(self.now, 5), (boundary, 100)]:
            with self.subTest(at=at), patch.object(meter.time, 'time', return_value=at), \
                    patch.object(meter.time, 'sleep') as wait, \
                    patch.object(meter.subprocess, 'run', side_effect=OSError('private')) as read, \
                    redirect_stderr(StringIO()) as log:
                result = meter.sample_registered('east', self.entry, previous, at, meter.time.monotonic() + budget)
                self.assertEqual(read.call_count, 1)
                wait.assert_not_called()
                self.assertEqual(result, dict(previous, ok=False))
                self.assertNotIn('private', log.getvalue())

    def test_publish_and_retain(self):
        with tempfile.TemporaryDirectory() as d, patch.object(meter.time, 'time', return_value=self.now), \
                patch.object(meter.time, 'sleep'), redirect_stderr(StringIO()):
            out = Path(d) / 'lb-egress.json'
            self.entry['command'] = [sys.executable, '-c', 'print(' + repr(json.dumps({'interfaces':[self.data]})) + ')']
            self.assertEqual(meter.collect({'east': self.entry}, out), [])
            self.assertNotIn('command', out.read_text())
            self.entry['command'] = [sys.executable, '-c', 'raise SystemExit(1)']
            self.assertEqual(meter.collect({'east': self.entry}, out), ['east'])
            self.assertEqual(json.loads(out.read_text())['east']['used'], 75)


if __name__ == '__main__':
    unittest.main()
