"""Private publisher and build metadata checks shared with the control socket."""
import argparse
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import tempfile

ROOT = Path('/var/lib/devmcp-distribution')
SOURCES = [Path('/var/lib/devmcp-ios-artifacts'), Path('/var/lib/devmcp-local-artifacts')]
SLUG = re.compile('[a-z0-9][a-z0-9-]{0,62}')


def digest(pin, salt):
    return hashlib.scrypt(pin.encode(), salt=bytes.fromhex(salt), n=16384, r=8, p=1).hex()


def write(path, obj):
    with tempfile.NamedTemporaryFile(dir=path.parent, mode='w', delete=False) as f:
        json.dump(obj, f)
        os.fchmod(f.fileno(), 0o640)
    os.replace(f.name, path)


def configure(folder, enabled, pin=None):
    if pin is not None and (not enabled or not isinstance(pin, str) or not re.fullmatch('[0-9]{6}', pin)):
        raise ValueError('Expected exactly six ASCII digits')
    folder.mkdir(mode=0o750, exist_ok=True)
    if not enabled:
        write(folder / 'access.json', {})
        return
    if pin is None:
        pin = f'{secrets.randbelow(1000000):06}'
    salt = secrets.token_hex(16)
    write(folder / 'access.json', dict(salt=salt, verifier=digest(pin, salt),
                                      key=secrets.token_hex(32)))
    return pin


def build_record(source, job):
    if not re.fullmatch('[a-f0-9]{32}', job):
        return
    meta, binary = [source / (job + ext) for ext in ('.json', '.bin')]
    if meta.is_symlink() or binary.is_symlink() or not meta.is_file() or not binary.is_file():
        return
    rec = json.loads(meta.read_bytes())
    if rec['job_id'] != job or not SLUG.fullmatch(rec['project_id']):
        return
    a = rec['artifact']
    target = a['target']
    if target not in ('device', 'android') or a['signed'] is not True:
        return
    token = rec.get('token', '')
    if not re.fullmatch('[a-f0-9]{64}', token):
        return
    ticket = source / (token + '.ticket')
    if ticket.is_symlink() or not ticket.is_file() or json.loads(ticket.read_bytes())['job_id'] != job:
        return
    return rec


def ios_projects():
    # Discovery only reads metadata. Publication still verifies the full binary.
    for source in SOURCES:
        for meta in source.glob('*.json'):
            try:
                rec = build_record(source, meta.stem)
                if rec and rec['artifact']['target'] == 'device':
                    yield rec['project_id']
            except (OSError, KeyError, ValueError, TypeError):
                continue  # An incomplete or expired job must not hide other apps.


def publish(folder, source, job):
    rec = build_record(source, job)
    if not rec or rec['project_id'] != folder.name:
        return
    binary = source / (job + '.bin')
    a = rec['artifact']
    index = folder / 'versions.json'
    rows = json.loads(index.read_bytes()) if index.exists() else []
    if any(v['id'] == job for v in rows):
        return
    item = {k: a[k] for k in ('title','version','bundle_id','size','target','sha256')}
    item.update(id=job, date=rec['created_at'])
    rows.append(item)
    rows.sort(key=lambda x: (x['date'], x['id']), reverse=True)
    keep = [r for r in rows if r in [v for v in rows if v['target']==r['target']][:5]]
    if item not in keep:
        return
    with tempfile.NamedTemporaryFile(dir=folder, delete=False) as out:
        tmp = Path(out.name)
        try:
            with binary.open('rb') as stream:
                shutil.copyfileobj(stream, out)
            out.flush()
            out.seek(0)
            h = hashlib.sha256()
            for chunk in iter(lambda: out.read(1048576), b''):
                h.update(chunk)
            if h.hexdigest() != a['sha256'] or tmp.stat().st_size != a['size']:
                raise ValueError('Invalid build checksum or size')
            os.fchmod(out.fileno(), 0o640)
            tmp.replace(folder / (job + '.bin'))
        finally:
            tmp.unlink(missing_ok=True)
    write(index, keep)
    for r in rows:
        if r not in keep and re.fullmatch('[a-f0-9]{32}', r['id']):
            (folder / (r['id'] + '.bin')).unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('action', choices=['enable','rotate','disable','sync','list'])
    parser.add_argument('project', nargs='?', type=lambda s: s if SLUG.fullmatch(s) else parser.error('Invalid project'))
    args = parser.parse_args()
    os.umask(0o027)
    with (ROOT / '.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if args.action != 'sync' and not args.project:
            parser.error('Project required')
        folders = [ROOT / args.project] if args.project else list(ROOT.iterdir())
        for folder in folders:
            if args.action in ('enable','rotate','disable'):
                pin = configure(folder, args.action != 'disable')
                if pin:
                    print(pin)
                return
            if args.action == 'list':
                print((folder / 'versions.json').read_text())
                return
            if not (folder / 'access.json').is_file() or not json.loads((folder / 'access.json').read_bytes()):
                continue
            for source in SOURCES:
                for meta in source.glob('*.json'):
                    try:
                        publish(folder, source, meta.stem)
                    except (OSError, KeyError, ValueError, TypeError) as error:
                        print('Skipped', meta.stem, type(error).__name__)


if __name__ == '__main__':
    main()
