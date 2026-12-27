import re
import test_distribution
class TestOrigin(test_distribution.TestPortal):
    async def test_null_origin(self):
        html=await (await self.client.get('/demo')).text()
        proof=re.search('name="proof" value="([^"]+)',html)[1]
        for origin,token,expected in [('null','',403),('https://other.invalid',proof,403),('null',proof,303)]:
            r=await self.client.post('/demo',data={'proof':token,'pin':self.pin},headers={'Origin':origin},allow_redirects=False)
            self.assertEqual(r.status,expected)
