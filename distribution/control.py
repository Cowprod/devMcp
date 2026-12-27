"""One private command per systemd socket connection. Never log the PIN."""
import fcntl
import json
import sys
from publish import ROOT, configure


def control(action, root=ROOT):
    folder = root / 'nearby-places'
    with (root / '.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        access = folder / 'access.json'
        enabled = access.is_file() and bool(json.loads(access.read_bytes()))
        if action == 'status':
            index = folder / 'versions.json'
            rows = json.loads(index.read_bytes()) if index.is_file() else []
            return dict(enabled=enabled,versions=[{k:v[k] for k in ('date','target','version','size')} for v in rows])
        if action == 'disable':
            configure(folder,False)
            return dict(enabled=False)
        if (action == 'enable' and not enabled) or (action == 'rotate' and enabled):
            return dict(enabled=True,pin=configure(folder,True))
        return dict(error='Invalid operation for current state')


if __name__ == '__main__':
    print(json.dumps(control(sys.stdin.readline(32).strip())))
