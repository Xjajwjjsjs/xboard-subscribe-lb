#!/usr/bin/env python3
"""Manage the physical relay inventory consumed by SubscribeLb."""
import argparse
import concurrent.futures
import fcntl
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile


def normalized(name):
    host = name.strip(' []\t\r\n').lower().rstrip('.')
    try:
        return str(ipaddress.ip_address(host))
    except ValueError:
        if not re.fullmatch(r'[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?', host) or '..' in host:
            raise ValueError(f'Invalid relay address {name!r}')
        return host


def modify(file, change):
    with file.with_suffix('.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        original = file.read_text() if file.is_file() else '{"machines":{}}'
        state = json.loads(original)
        assert isinstance(state['machines'], dict)
        changed = change(state['machines'])
        if not changed:
            return
        ownership = {}
        for machine, values in state['machines'].items():
            if not machine.isdigit() or int(machine) < 1:
                raise ValueError('Invalid machine ID')
            for host in values['addresses']:
                if host in ownership and ownership[host] != machine:
                    raise ValueError(f'Address {host} already belongs to machine {ownership[host]}')
                ownership[host] = machine
        fd, temp = tempfile.mkstemp(prefix='.'+file.name, dir=file.parent)
        try:
            with os.fdopen(fd, 'w') as writer:
                writer.write(json.dumps(state, indent=2, ensure_ascii=False)+'\n')
                writer.flush()
                os.fsync(writer.fileno())
            os.chmod(temp, file.stat().st_mode & 0o777 if file.exists() else 0o644)
            if file.is_file():
                config = file.stat()
                os.chown(temp, config.st_uid, config.st_gid)
            os.replace(temp, file)
        finally:
            Path(temp).unlink(missing_ok=True)


def discover(machine, config):
    # Only use the operator's existing, host-key-checked telemetry commands.
    argv = config['command']
    try:
        check = subprocess.run([*argv, 'ip -j address show'], capture_output=True, timeout=10, check=True)
        data = json.loads(check.stdout)
        ips = {str(ipaddress.ip_address(a['local'])) for interface in data
               if interface['ifname'] in ('lo', config.get('interface'))
               for a in interface['addr_info']
               if ipaddress.ip_address(a['local']).is_global}
    except (KeyError, ValueError, OSError, subprocess.SubprocessError):
        print(f'Machine {machine} address discovery unavailable')
        return machine, set()
    return machine, ips


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--file', type=Path, required=True)
    commands = parser.add_subparsers(dest='action', required=True)
    register = commands.add_parser('register')
    register.add_argument('machine', type=int)
    register.add_argument('--country', required=True)
    register.add_argument('--capacity-mbps', type=int, required=True)
    register.add_argument('--bandwidth-mode', choices=('combined', 'duplex'), required=True)
    register.add_argument('--state', choices=('active', 'retiring', 'disabled'), default='active')
    register.add_argument('--address', action='append', type=normalized, default=[])
    address = commands.add_parser('address')
    address.add_argument('machine', type=int)
    address.add_argument('--add', type=normalized, action='append', default=[])
    address.add_argument('--remove', type=normalized, action='append', default=[])
    refresh = commands.add_parser('refresh')
    refresh.add_argument('--telemetry-machines', type=Path, required=True)
    args = parser.parse_args()

    if args.action == 'register':
        if args.machine <= 0 or not re.fullmatch(r'[A-Za-z]{2}', args.country) or args.capacity_mbps <= 0:
            parser.error('Use a positive machine ID, alpha-2 country and positive Mbps')
        key = str(args.machine)
        def register_machine(machines):
            old = machines.get(key, {})
            machines[key] = {**old, 'country': args.country.upper(), 'capacity_mbps': args.capacity_mbps,
                'bandwidth_mode': args.bandwidth_mode,'state':args.state,
                'addresses': sorted(set(old.get('addresses', [])) | set(args.address))}
            return machines[key] != old
        modify(args.file, register_machine)
    elif args.action == 'address':
        def update_addresses(machines):
            machine = machines[str(args.machine)]
            before = set(machine['addresses'])
            after = (before | set(args.add)) - set(args.remove)
            machine['addresses'] = sorted(after)
            return before != after
        modify(args.file, update_addresses)
    else:
        configs = json.loads(args.telemetry_machines.read_text())
        state = json.loads(args.file.read_text())['machines']
        active = {m:info for m,info in configs.items() if state.get(m,{}).get('state')=='active'}
        with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
            current = dict(pool.map(lambda item: discover(*item), active.items()))
        def discover_new(machines):
            changed = False
            claims = {}
            for m, ips in current.items():
                for ip in ips:
                    claims.setdefault(ip, set()).add(m)
            known = {host:mid for mid,m in machines.items() for host in m['addresses']}
            for mid, ips in current.items():
                if machines.get(mid,{}).get('state')!='active':
                    continue
                new = {ip for ip in ips if ip not in known and claims[ip]=={mid}}
                if new:
                    machines[mid]['addresses'] = sorted(set(machines[mid]['addresses']) | new)
                    print(f'Machine {mid}: registered {len(new)} bound addresses')
                    changed = True
            return changed
        modify(args.file, discover_new)


if __name__=='__main__':
    main()
