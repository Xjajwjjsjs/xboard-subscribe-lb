#!/usr/bin/env python3
"""Sample established TCP sockets and optional WAN counters on configured hosts."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import fcntl
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time


REMOTE = "set -eo pipefail; ss -Htn state established | awk 'END { print NR + 0 }'"
WINDOW = 300


def sample(machine, argv, interface):
    command = REMOTE
    if interface:
        address = f'/sys/class/net/{interface}/statistics'
        command += f'; if test -r {address}/rx_bytes && test -r {address}/tx_bytes; then cat {address}/rx_bytes {address}/tx_bytes; fi'
    try:
        result = subprocess.run([*argv, command], capture_output=True, text=True, timeout=14)
    except (OSError, subprocess.TimeoutExpired):
        return machine, None
    values = result.stdout.split()
    if result.returncode or len(values) not in ((1, 3) if interface else (1,)) or not all(v.isdigit() for v in values):
        return machine, None
    current = {'at': int(time.time()), 'established': int(values[0])}
    if len(values) == 3:
        current.update(interface=interface, rx_bytes=int(values[1]), tx_bytes=int(values[2]))
    return machine, current


def publish(path, results):
    with path.with_suffix('.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        try:
            history = json.loads(path.read_text())
        except (FileNotFoundError, ValueError):
            history = {}
        if not isinstance(history, dict):
            history = {}
        cutoff = int(time.time()) - WINDOW
        updated = {}
        for machine, current in results:
            previous = history.get(machine, [])
            records = previous if isinstance(previous, list) else []
            fresh = {row['at'] // 60: row for row in records if isinstance(row, dict)
                     and isinstance(row.get('at'), int) and row['at'] >= cutoff
                     and isinstance(row.get('established'), int) and row['established'] >= 0}
            if current is not None:
                if 'interface' in current:
                    usable = [row for row in fresh.values() if row.get('interface') == current['interface']
                              and 20 <= current['at'] - row['at'] <= 180
                              and all(isinstance(row.get(field), int) and row[field] <= current[field]
                                      for field in ('rx_bytes', 'tx_bytes'))]
                    if usable:
                        prior = max(usable, key=lambda row: row['at'])
                        seconds = current['at'] - prior['at']
                        for side in ('rx', 'tx'):
                            current[side + '_mbps'] = round((current[side + '_bytes'] - prior[side + '_bytes']) * 8 / (seconds * 1e6), 3)
                fresh[current['at'] // 60] = current
            updated[machine] = sorted(fresh.values(), key=lambda row: row['at'])
        with tempfile.NamedTemporaryFile(dir=path.parent, delete=False, mode='w', prefix='.lb-connections-') as out:
            staged = Path(out.name)
            try:
                json.dump(updated, out, separators=(',', ':'))
                out.write('\n')
                out.flush()
                os.fchmod(out.fileno(), 0o644)
                staged.replace(path)
            finally:
                staged.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('config', type=Path, help='JSON map of Xboard machine IDs to SSH arguments and optional interface')
    parser.add_argument('output', type=Path, help='Shared path to lb-machine-connections.json')
    args = parser.parse_args()
    config = json.loads(args.config.read_text())
    if not isinstance(config, dict) or not config:
        parser.error('config must map machine IDs to SSH commands')
    jobs = []
    for machine, item in config.items():
        argv = item.get('command') if isinstance(item, dict) else item
        interface = item.get('interface') if isinstance(item, dict) else None
        if not machine.isdecimal() or int(machine) < 1 or not isinstance(argv, list) or not argv \
                or any(not isinstance(arg, str) or not arg for arg in argv):
            parser.error('machine IDs must be positive and SSH commands must be nonempty argument lists')
        if interface is not None and (not isinstance(interface, str) or not re.fullmatch(r'[A-Za-z0-9_.:-]+', interface)):
            parser.error('invalid network interface name')
        jobs.append((machine, argv, interface))
    with ThreadPoolExecutor(max_workers=min(8, len(jobs))) as pool:
        results = list(pool.map(lambda item: sample(*item), jobs))
    publish(args.output, results)
    for machine, value in results:
        print(f"{machine}: {value['established'] if value else 'sample unavailable'}")
    return 0 if any(value for _, value in results) else 1


if __name__ == '__main__':
    raise SystemExit(main())
