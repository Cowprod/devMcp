import hashlib
import json
from pathlib import Path
import plistlib
import tempfile
import unittest
from unittest.mock import patch
from urllib.parse import parse_qs

from aiohttp.test_utils import TestClient, TestServer
from portal import create, ORIGIN, sign, valid
from publish import configure, publish


class TestPortal(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.folder = self.root/'demo'
        self.pin = configure(self.folder, True)
        self.client = TestClient(TestServer(create(self.root)))
        await self.client.start_server()
        self.addAsyncCleanup(self.client.close)

    def build(self, i, target='device', good=True):
        job = f'{i:032x}'
        token = f'{i:064x}'
        data = b'fixture'
        a = dict(target=target,signed=True,size=len(data),title='Demo',version=str(i),
                 sha256=hashlib.sha256(data).hexdigest(),bundle_id='net.example.demo')
        r = dict(artifact=a, token=token, job_id=job, project_id='demo', created_at=f'2026-12-{i:02}T00:00:00Z')
        (self.root/(job+'.json')).write_text(json.dumps(r))
        (self.root/(job+'.bin')).write_bytes(data if good else b'broken')
        (self.root/(token+'.ticket')).write_text(json.dumps(dict(job_id=job)))
        publish(self.folder,self.root,job)

    async def login(self, pin):
        return await self.client.post('/demo', data={'pin':pin},headers={'Origin':ORIGIN},allow_redirects=False)

    async def test_chosen_pin_and_session_revocation(self):
        from control import dispatch
        def change(verb, pin):
            return dispatch(json.dumps(dict(project='demo', action=verb, pin=pin)), self.root)
        response = await self.login(self.pin)
        self.assertEqual(303, response.status)
        old_cookie = response.cookies['__Host-distribution-demo'].value
        self.assertEqual({'enabled': True, 'pin_source': 'provided'}, change('rotate', '012345'))
        self.assertEqual(303, (await self.login('012345')).status)
        access = json.loads((self.folder/'access.json').read_bytes())
        self.assertFalse(valid(bytes.fromhex(access['key']), 'session:demo', old_cookie))
        self.assertNotIn('pin', access)
        saved = (self.folder/'access.json').read_bytes()
        for bad in (None, '', 123456, '12345', '1234567', '123456\n', '１２３４５６', 'abc123'):
            self.assertIn('error', change('rotate', bad))
        self.assertIn('error', change('disable', '012345'))
        self.assertEqual(saved, (self.folder/'access.json').read_bytes())
        self.assertFalse(dispatch('{"project":"demo","action":"disable"}',self.root)['enabled'])
        self.assertEqual('provided', change('enable', '000021')['pin_source'])
        self.assertEqual(303, (await self.login('000021')).status)
        self.assertEqual(403, (await self.login('012345')).status)

    async def test_install(self):
        self.build(1)
        self.build(2,'android')
        self.assertNotIn('itms-services',await (await self.client.get('/demo')).text())
        res = await self.login(self.pin)
        self.assertEqual(res.status,303)
        cookies = {k:v.value for k,v in res.cookies.items()}
        html = await (await self.client.get('/demo',cookies=cookies)).text()
        self.assertIn('.apk?',html)
        link = parse_qs('url=' + html.split('&amp;url=')[1].split('"')[0])['url'][0]
        self.assertTrue(link.startswith(ORIGIN+'/demo/'))
        manifest = await self.client.get(link[len(ORIGIN):])
        data = plistlib.loads(await manifest.read())
        url = data['items'][0]['assets'][0]['url'][len(ORIGIN):]
        self.assertEqual((await self.client.head(url)).status,200)
        part = await self.client.get(url,headers={'Range':'bytes=1-3'})
        self.assertEqual(part.status,206)
        self.assertEqual(await part.read(),b'ixt')
        self.assertEqual((await self.client.get(url+'x')).status,403)
        self.assertEqual((await self.client.get(url.split('?')[0])).status,403)
        configure(self.folder,True)
        self.assertEqual((await self.client.get(url)).status,403)
        self.assertNotIn('itms-services',await (await self.client.get('/demo',cookies=cookies)).text())
        configure(self.folder,False)
        self.assertEqual((await self.client.get('/demo')).status,404)

    async def test_limits(self):
        for i in range(8):
            self.assertEqual((await self.login('no')).status,403)
        self.assertEqual((await self.login(self.pin)).status,429)
        self.assertFalse(valid(b'key','demo',sign(b'key','demo',-2)))
        self.assertFalse(valid(b'key','demo',sign(b'key','other',10)))
        for path in ['/','/mcp','/admin','/demo/access.json']:
            self.assertIn((await self.client.get(path)).status,(403,404))

    async def test_versions(self):
        for i in range(1,8):
            self.build(i)
        self.build(8,'simulator')
        with self.assertRaises(ValueError):
            self.build(9,good=False)
        self.assertEqual(len(list(self.folder.glob('*.bin'))),5)
        rows = json.loads((self.folder/'versions.json').read_bytes())
        self.assertEqual([x['version'] for x in rows],list('76543'))
        self.assertNotIn('token',rows[0])

class TestControl(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.store = Path(tmp.name)
        sources = patch('publish.SOURCES', [self.store/'empty', self.store])
        sources.start()
        self.addCleanup(sources.stop)

    def test_first_distribution_from_ipa(self):
        from control import control
        root = self.store/'portal'
        root.mkdir()
        job, token = 'a'*32, 'b'*64
        meta = self.store/(job+'.json')
        ticket = self.store/(token+'.ticket')
        binary = self.store/(job+'.bin')
        def request(action):
            return control(action, root, 'fresh-app')
        def record(target='device', signed=True):
            meta.write_text(json.dumps(dict(project_id='fresh-app', job_id=job, token=token,
                                            artifact=dict(target=target, signed=signed))))
        record()
        ticket.write_text(json.dumps(dict(job_id=job)))
        self.assertIn('error', request('status'))
        binary.write_bytes(b'fixture')
        for target, signed in [('android', True), ('simulator', True), ('device', False)]:
            record(target, signed)
            self.assertIn('error', request('enable'))
        record()
        ticket.write_text(json.dumps(dict(job_id='wrong')))
        self.assertIn('error', request('status'))
        ticket.write_text(json.dumps(dict(job_id=job)))
        (self.store/('c'*32+'.bin')).touch()
        (self.store/('c'*32+'.json')).write_text('{')
        self.assertIn('fresh-app', request('catalogue')['projects'])
        self.assertEqual(request('status'), dict(enabled=False, versions=[]))
        self.assertIn('error', request('rotate'))
        self.assertFalse((root/'fresh-app').exists())
        self.assertTrue(request('enable')['enabled'])
        access = root/'fresh-app'/'access.json'
        before = access.read_bytes()
        self.assertTrue(request('status')['enabled'])
        self.assertIn('error', request('enable'))
        self.assertEqual(before, access.read_bytes())
        binary.unlink()
        self.assertTrue(request('rotate')['enabled'])
        self.assertNotEqual(before, access.read_bytes())

    def test_pilot(self):
        from control import control
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            self.assertFalse(control('status',root)['enabled'])
            self.assertIn('error',control('rotate',root))
            self.assertRegex(control('enable',root)['pin'],r'^[0-9]{6}$')
            self.assertIn('error',control('enable',root))
            self.assertNotIn('pin',control('status',root))
            self.assertIn('pin',control('rotate',root))
            self.assertFalse(control('disable',root)['enabled'])
            self.assertIn('error',control('trackme-mobile',root))

    def test_registered_projects_only(self):
        from control import dispatch
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for slug in ['other', '../escape', '/tmp', 'a/b']:
                request = json.dumps(dict(project=slug, action='enable'))
                self.assertIn('error', dispatch(request, root))
            configure(root/'second', False)
            self.assertIn('second', dispatch('{"action":"catalogue"}', root)['projects'])
            response = dispatch('{"action":"enable","project":"second","pin":"000002"}', root)
            self.assertEqual({'enabled': True, 'pin_source': 'provided'}, response)
            self.assertFalse(dispatch('status', root)['enabled'])
            self.assertIn('error', dispatch('{"action":"rotate","project":"second","unknown":1}',root))
            self.assertNotIn('pin', dispatch('{"action":"status","project":"second"}',root))
