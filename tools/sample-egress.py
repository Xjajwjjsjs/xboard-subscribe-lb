#!/usr/bin/env python3
"""Collect vnStat JSON with operator-configured commands. Run every 15 minutes."""
import argparse
import calendar
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
import fcntl
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time
from zoneinfo import ZoneInfo


def cycle(now, day):
    def boundary(month):
        last = calendar.monthrange(month.year, month.month)[1]
        return month.replace(day=min(day, last), hour=0, minute=0, second=0, microsecond=0)

    first = now.replace(day=1)
    if boundary(first) > now:
        first = (first - timedelta(days=1)).replace(day=1)
    return boundary(first), boundary((first + timedelta(days=32)).replace(day=1))


def checked(value):
    if type(value) is not int or not 0 <= value <= 2**63 - 1:
        raise ValueError('invalid counter')
    return value


def read_meter(spec):
    # Only the local, administrator-owned registry supplies commands.
    result = subprocess.run(spec['command'], stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                            stderr=subprocess.DEVNULL, check=True, timeout=25)
    matches = [row for row in json.loads(result.stdout)['interfaces']
               if row.get('name') == spec['interface']]
    if len(matches) != 1:
        raise ValueError('interface mismatch')
    return matches[0]


def usage(rows, start, stop):
    return checked(sum(checked(row['rx']) + checked(row['tx']) for row in rows
                       if start <= checked(row['timestamp']) < stop))


def failure_code(error):
    # Use fixed labels only. A subprocess exception can contain the full command.
    if isinstance(error, subprocess.TimeoutExpired):
        return 'read_timeout'
    if isinstance(error, subprocess.CalledProcessError):
        return f'command_exit_{error.returncode}'
    if isinstance(error, OSError):
        return 'read_error'
    return {'interface mismatch': 'interface',
            'stale or wrong cycle': 'stale_or_cycle',
            'vnStat day does not match billing timezone': 'day_boundary',
            'insufficient daily history': 'history',
            'counter regressed': 'counter_regressed',
            'invalid counter': 'counter_range'}.get(str(error), 'invalid_response')


def sample(spec, previous, now, read=read_meter, *, errors=None):
    zone = ZoneInfo(spec['zone'])
    first, end = cycle(datetime.fromtimestamp(now, zone), spec['day'])
    start = int(first.timestamp())
    out = dict(name=spec['name'], start=start, end=int(end.timestamp()),
               reset=end.strftime('%Y-%m-%d %H:%M %Z'), ok=False)
    old = previous if previous.get('start') == start else {}
    try:
        meter = read(spec)
        at = checked(meter['updated']['timestamp'])
        if not start <= at <= now or now - at > 900:
            raise ValueError('stale or wrong cycle')
        local = datetime.fromtimestamp(at, zone)
        midnight = int(local.replace(hour=0, minute=0, second=0, microsecond=0).timestamp())
        days = meter['traffic']['day']
        if not days or days[-1]['timestamp'] != midnight:
            raise ValueError('vnStat day does not match billing timezone')
        created = checked(meter['created']['timestamp'])
        if created > at or days[0]['timestamp'] > max(start, created):
            raise ValueError('insufficient daily history')
        used = usage(days, start, at + 1)
        if used < old.get('used', 0) or at < old.get('at', 0):
            raise ValueError('counter regressed')
        points = [p for p in old.get('points', []) if 0 < at - p[0] <= 6 * 3600 + 450]
        if not points or at - points[-1][0] >= 300:
            points.append([at, used])
        span = at - points[0][0]
        daily, window = 0, 0
        if span >= 3 * 3600:
            daily, window = (used - points[0][1]) * 86400 // span, span
        else:
            # Cold start only. Use complete hours from this cycle, at most three days.
            hours = meter['traffic'].get('hour', [])
            stop = int(local.replace(minute=0, second=0, microsecond=0).timestamp())
            if hours:
                begin = max(start, stop - 72 * 3600, checked(hours[0]['timestamp']),
                            (created + 3599) // 3600 * 3600)
                if stop - begin >= 86400:
                    window = stop - begin
                    daily = usage(hours, begin, stop) * 86400 // window
        out.update(at=at, used=used, daily=checked(daily), window=window, points=points, ok=True)
    except (KeyError, IndexError, AttributeError, TypeError, ValueError, OSError, subprocess.SubprocessError) as error:
        if errors is not None:
            errors.append(failure_code(error))
        # Never make an old reading look new or carry it over a billing boundary.
        out.update({k: old[k] for k in ('at', 'used', 'daily', 'window', 'points') if k in old})
    return out


def sample_registered(key, spec, previous, now, deadline):
    errors = []
    result = sample(spec, previous, now, errors=errors)
    if result['ok']:
        return result
    # One retry for a failed source, only while the current collection is fresh.
    if time.monotonic() + 30 <= deadline and time.time() + 30 < result['end']:
        time.sleep(5)
        retry_at = int(time.time())
        if now <= retry_at < result['end']:
            result = sample(spec, previous, retry_at, errors=errors)
    status = 'recovered' if result['ok'] else 'unavailable'
    print('egress meter', key, status, 'errors', ','.join(errors), file=sys.stderr)
    return result


def validate(config):
    if not isinstance(config, dict) or not 1 <= len(config) <= 512:
        raise ValueError('expected 1–512 registered meters')
    seen = set()
    for key, spec in config.items():
        args = spec['command']
        if (not re.fullmatch('[a-z][a-z0-9-]{0,47}', key)
                or not isinstance(spec['name'], str) or not 1 <= len(spec['name']) <= 60
                or not re.fullmatch('[a-zA-Z0-9_.:@-]{1,32}', spec['interface'])
                or not 1 <= checked(spec['day']) <= 31 or not isinstance(args, list)
                or not args or not all(isinstance(v, str) and v and '\0' not in v for v in args)):
            raise ValueError('invalid meter configuration')
        ZoneInfo(spec['zone'])
        identity = (tuple(args), spec['interface'])
        if identity in seen:
            raise ValueError('duplicate meter')
        seen.add(identity)


def collect(config, output):
    validate(config)
    with output.with_suffix('.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        previous = json.loads(output.read_text()) if output.exists() else {}
        now = int(time.time())
        deadline = time.monotonic() + 120
        with ThreadPoolExecutor(max_workers=min(8, len(config))) as pool:
            rows = dict(zip(config, pool.map(
                lambda key: sample_registered(key, config[key], previous.get(key, {}), now, deadline), config)))
        if int(time.time()) >= min(row['end'] for row in rows.values()):
            raise RuntimeError('cycle changed, retry sampling')
        body = json.dumps(rows, ensure_ascii=False, separators=(',', ':')).encode()
        if len(body) > 1048576:
            raise ValueError('snapshot too large')
        with tempfile.NamedTemporaryFile(dir=output.parent, delete=False) as tmp:
            staged = Path(tmp.name)
            try:
                tmp.write(body)
                tmp.flush()
                os.fchmod(tmp.fileno(), 0o644)
                os.fsync(tmp.fileno())
                staged.replace(output)
            finally:
                staged.unlink(missing_ok=True)
    return [key for key, row in rows.items() if not row['ok']]


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('config', type=Path, help='private JSON meter registry')
    parser.add_argument('output', type=Path, help='shared lb-egress.json path')
    args = parser.parse_args()
    if args.config.resolve() == args.output.resolve():
        parser.error('config and output must be different files')
    failed = collect(json.loads(args.config.read_text()), args.output)
    if failed:
        parser.exit(1, 'No fresh sample for ' + ', '.join(failed) + '\n')
