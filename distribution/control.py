"""One private command per systemd socket connection. Never log the PIN."""
import fcntl
import json
import sys
from publish import ROOT, SLUG, configure, ios_projects


def projects(root):
    # Preserve the legacy pilot and configured apps even after build cleanup.
    names = {'nearby-places'}
    for slug in ios_projects():
        folder = root / slug
        if not folder.is_symlink() and not (folder / 'access.json').is_symlink():
            names.add(slug)
    for folder in root.iterdir():
        access = folder / 'access.json'
        if SLUG.fullmatch(folder.name) and not folder.is_symlink() and access.is_file() and not access.is_symlink():
            names.add(folder.name)
    return sorted(names)


def control(action, root=ROOT, project='nearby-places', **options):
    if set(options) - {'pin'} or ('pin' in options and (
            action not in ('enable', 'rotate') or not isinstance(options['pin'], str))):
        return dict(error='Invalid PIN or action parameters')
    if action == 'catalogue':
        return dict(projects=projects(root))
    if not isinstance(project, str) or project not in projects(root):
        return dict(error='Unknown distribution project')
    folder = root / project
    if folder.is_symlink() or (folder / 'access.json').is_symlink():
        return dict(error='Invalid distribution directory')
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
            try:
                code = configure(folder, True, options.get('pin'))
            except ValueError:
                return dict(error='Expected a six-digit PIN string')
            if 'pin' in options:
                return dict(enabled=True, pin_source='provided')
            return dict(enabled=True, pin_source='generated', pin=code)
        return dict(error='Invalid operation for current state')


def dispatch(line, root=ROOT):
    if line in ('enable', 'disable', 'rotate', 'status'):
        return control(line, root)  # Previous MCP revision during deployment.
    try:
        data = json.loads(line)
    except ValueError:
        return dict(error='Invalid control request')
    if not isinstance(data, dict) or set(data) - {'action', 'project', 'pin'} or not isinstance(data.get('action'), str):
        return dict(error='Invalid control request')
    if data['action'] != 'catalogue' and 'project' not in data:
        return dict(error='Distribution project required')
    return control(root=root, **data)


if __name__ == '__main__':
    line = sys.stdin.readline(512)
    print(json.dumps(dispatch(line.strip()) if line.endswith('\n') else dict(error='Incomplete request')))
