// Local browser qualification. Requires Playwright and its Chromium runtime.
import { createRequire } from 'node:module';
const require = createRequire('/opt/devmcp-tools/playwright/package.json');
process.env.PLAYWRIGHT_BROWSERS_PATH = '/opt/devmcp-tools/playwright/browsers';
const { chromium } = require('playwright');
import { mkdir, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';
const [target, output] = process.argv.slice(2);
if (!target || !output) throw new Error('Usage: node web-capture.mjs URL OUTPUT_DIR');
const url = new URL(target);
if (!['http:', 'https:'].includes(url.protocol) || url.username || url.password) throw new Error('Invalid HTTP target');
const dir = resolve(output);
await mkdir(dir, { recursive: true });
const browser = await chromium.launch({headless:true});
const report = [];
try {
  for (const [name,width,height] of [['desktop',1440,900],['tablet',768,1024],['mobile',390,844]]) {
    const context = await browser.newContext({viewport:{width,height},deviceScaleFactor:1});
    try {
      await context.route('**/*', route => { const u = new URL(route.request().url()); return u.origin === url.origin ? route.continue() : route.abort(); });
      const page = await context.newPage();
      const errors = [];
      page.on('pageerror', e => errors.push(e.message));
      const response = await page.goto(url.href,{waitUntil:'domcontentloaded',timeout:30000});
      await page.evaluate(async () => { await Promise.race([document.fonts.ready, new Promise(r=>setTimeout(r,3000))]); });
      const metrics = await page.evaluate(() => ({
        title:document.title,
        viewport:document.documentElement.clientWidth,
        contentWidth:document.documentElement.scrollWidth,
        horizontalOverflow:document.documentElement.scrollWidth > document.documentElement.clientWidth
      }));
      await page.screenshot({path:resolve(dir,name+'.png'),fullPage:false,animations:'disabled',timeout:30000});
      report.push({name,width,height,status:response?.status(),...metrics,errors,screenshot:name+'.png'});
    } finally { await context.close(); }
  }
} finally { await browser.close(); }
await writeFile(resolve(dir,'report.json'),JSON.stringify(report,null,2));
console.log(JSON.stringify(report));
if (report.some(r=>r.horizontalOverflow || r.errors.length || !r.status || r.status>=400)) process.exitCode=1;
