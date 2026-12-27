"""Public read-only service. Never expose the administrative HTTP listener."""
import asyncio
import hashlib
import hmac
from html import escape
import json
import os
import plistlib
import re
import time
from urllib.parse import quote

from aiohttp import web
from publish import ROOT, SLUG, digest

ORIGIN = 'https://ipa.archive.cowprod.net'
MONTH = 30 * 86400


def sign(key, scope, ttl):
    end = str(int(time.time()) + ttl)
    return end + '.' + hmac.new(key, (scope + ':' + end).encode(), hashlib.sha256).hexdigest()


def valid(key, scope, value):
    if not re.fullmatch(r'[0-9]{10}\.[0-9a-f]{64}', value):
        return False
    end = value[:10]
    return int(end) > time.time() and hmac.compare_digest(
        value[11:], hmac.new(key, (scope + ':' + end).encode(), hashlib.sha256).hexdigest())


def page(body, status=200):
    return web.Response(status=status, content_type='text/html', text="""<!doctype html>
<html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Cowprod · Versions de test</title><style>
body{background:#12132d;color:white;font:17px/1.5 system-ui;margin:10vh auto;padding:1rem;max-width:28rem}
article,form{padding:1.3rem;background:#252748;border-radius:20px;margin:1rem 0}
a,button,input{display:block;box-sizing:border-box;width:100%;text-align:center;padding:.85rem;
border:0;border-radius:12px;font:inherit;margin-top:1rem;text-decoration:none}
a,button{background:#a6f2dc;color:#132434;font-weight:650}small{color:#c3caeb}
</style><main><small>COWPROD · DISTRIBUTION</small>""" + body + '</main></html>')


async def headers(request, response):
    response.headers.update({'Cache-Control':'private, no-store', 'Referrer-Policy':'same-origin',
        'X-Content-Type-Options':'nosniff','X-Robots-Tag':'noindex, nofollow',
        'Content-Security-Policy':"default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'"})


def create(root=ROOT, peer=None):
    attempts = {}
    gate = asyncio.Semaphore(2)

    async def handle(req):
        slug = req.match_info['slug']
        if (peer and req.remote != peer) or not SLUG.fullmatch(slug):
            raise web.HTTPNotFound()
        folder = root / slug
        try:
            cfg = json.loads((folder / 'access.json').read_bytes())
            key = bytes.fromhex(cfg['key'])
        except (OSError, KeyError, ValueError):
            raise web.HTTPNotFound()
        resource = req.match_info.get('resource')
        session = 'session:' + slug
        cookie = '__Host-distribution-' + slug
        if req.method == 'POST':
            origin = req.headers.get('Origin')
            form = await req.post()
            if origin != ORIGIN:
                proof = form.get('proof', '')
                if (origin not in (None, 'null') or not isinstance(proof, str)
                        or not valid(key, 'form:' + slug, proof)):
                    return page('<h1>Formulaire expiré</h1><a href="/'+slug+'">Réessayer</a>', 403)
            now = time.monotonic()
            recent = [t for t in attempts.get(slug, []) if now-t < 300]
            if len(recent) >= 8:
                raise web.HTTPTooManyRequests()
            attempts[slug] = recent + [now]
            pin = form.get('pin','')
            if not isinstance(pin,str) or not re.fullmatch('[0-9]{6}', pin):
                return page('<h1>Six chiffres requis</h1><a href="/'+slug+'">Réessayer</a>', 403)
            async with gate:
                verifier = await asyncio.to_thread(digest, pin, cfg['salt'])
            if not hmac.compare_digest(cfg['verifier'], verifier):
                raise web.HTTPForbidden(text='Code incorrect')
            if now in attempts[slug]:
                attempts[slug].remove(now)
            response = web.HTTPSeeOther('/'+slug)
            response.set_cookie(cookie, sign(key,session,MONTH), secure=True,
                                httponly=True, samesite='Lax', max_age=MONTH, path='/')
            raise response
        if resource:
            if not valid(key, slug+'/'+resource, req.query.get('t','')):
                raise web.HTTPForbidden()
        elif not valid(key, session, req.cookies.get(cookie,'')):
            proof = sign(key, 'form:' + slug, 1800)
            return page('<h1>Accès au projet</h1><form method="post">'
                        f'<input type="hidden" name="proof" value="{proof}"><label>Code à six chiffres'
                        '<input type="password" inputmode="numeric" name="pin" maxlength="6" '
                        'pattern="[0-9]{6}" required></label><button>Afficher les versions</button></form>')
        index = folder / 'versions.json'
        versions = json.loads(index.read_bytes()) if index.exists() else []

        def url(name):
            path = slug+'/'+name
            return ORIGIN+'/'+path+'?t='+sign(key,path,900)

        cards = []
        for v in versions:
            job = v['id']
            if not re.fullmatch('[0-9a-f]{32}', job):
                continue
            ios = v['target']=='device'
            app = job + ('.ipa' if ios else '.apk')
            manifest = job+'.plist'
            if resource == app:
                print('download',slug,job,req.method,flush=True)
                return web.FileResponse(folder/(job+'.bin'),headers={
                    'Content-Type':'application/octet-stream' if ios else 'application/vnd.android.package-archive',
                    'Content-Disposition':f'attachment; filename="{slug}.{app[-3:]}"'})
            if ios and resource == manifest:
                data = {'items':[{'assets':[{'kind':'software-package','url':url(app)}],
                    'metadata':{'bundle-identifier':v['bundle_id'],'bundle-version':v['version'],
                                'kind':'software','title':v['title']}}]}
                return web.Response(body=plistlib.dumps(data),content_type='application/xml')
            href = 'itms-services://?action=download-manifest&url='+quote(url(manifest),safe='') if ios else url(app)
            label = 'Installer sur iPhone ou iPad' if ios else 'Télécharger pour Android'
            cards.append(f"""<article><strong>{escape(v['title'])} · {escape(v['version'])}</strong><br>
                <small>{escape(v['date'][:16].replace('T',' '))} UTC · {v['size']/1e6:.1f} Mo</small>
                <a href="{escape(href)}">{label}</a></article>""")
        if resource:
            raise web.HTTPNotFound()
        return page('<h1>Versions de test</h1>'+(''.join(cards) or '<p>Aucune version disponible.</p>')+
                    '<small>Liens valables 15 minutes. Rechargez la page pour les renouveler.</small>')

    app = web.Application(client_max_size=1024)
    app.on_response_prepare.append(headers)
    app.router.add_get('/{slug}',handle)
    app.router.add_post('/{slug}',handle)
    app.router.add_get('/{slug}/{resource}',handle)
    return app


if __name__ == '__main__':
    import ipaddress
    bind, peer = [ipaddress.IPv4Address(os.environ[k]) for k in ('ZT_BIND','ZT_PROXY')]
    if not all(ip.is_private and not ip.is_unspecified and not ip.is_loopback for ip in (bind,peer)):
        raise SystemExit('Private ZeroTier addresses required')
    web.run_app(create(peer=str(peer)),host=str(bind),port=8787,access_log=None)
