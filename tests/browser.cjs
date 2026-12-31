// Optional Chromium regression test. Serve the generated site locally, even with an empty catalog.
'use strict';
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

async function check(page) {
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  const targets = ['sgold2-240x320', 'sgold2-132x176'].map(platform => ({ platforms: [platform], screens: [] }));
  const app = {
    name: 'sample', title: 'Sample', description: 'Example listing', icon: 32, version: '1.0',
    size: 1024, screenshots: ['/static/img/install-ask.png', '/static/img/menu.png'], sha256: '1'.repeat(64), url: '/files/' + '1'.repeat(64) + '.pkg89',
  };
  let offline = false, limit;
  await page.route('**/v1/apps?*', route => {
    if (offline) return route.fulfill({ status: 503 });
    const query = new URL(route.request().url()).searchParams;
    if (query.has('page')) limit = query.get('limit');
    const target = targets.find(t => t.platforms.includes(query.get('platform')));
    const apps = target && app.name.includes(query.get('q') || '') ? [{ ...app, ...target }] : [];
    return route.fulfill({ json: { schema: 1, apps, targets, total: apps.length } });
  });

  await page.goto('/apps?phone=S75');
  const phone = page.locator('[data-phone]');
  const search = page.locator('[name=q]');
  const download = page.locator('[data-download]');
  await page.locator('[data-apps] a').waitFor();
  assert.equal(limit, '25');
  await search.fill('sam');
  await page.locator('[data-apps] a').click();
  await download.waitFor();
  const first = page.locator('[data-screens] button').first();
  await first.click();
  const viewer = page.locator('[data-viewer]');
  await viewer.waitFor();
  await page.keyboard.press('ArrowRight');
  const src = await viewer.locator('img').getAttribute('src');
  assert.equal(new URL(src).pathname, '/static/img/menu.png');
  await page.keyboard.press('Escape');
  await viewer.waitFor({ state: 'hidden' });
  assert.ok(await first.evaluate(button => document.activeElement === button));
  assert.match(await page.locator('[data-facts]').innerText(), /EL71.*S75/);
  await phone.selectOption('C65');
  await page.locator('[data-supported]').waitFor();
  assert.equal(await download.getAttribute('href'), null);
  assert.equal(await page.locator('[data-app]').isVisible(), false);
  await phone.selectOption('EL71');
  await download.waitFor();
  offline = true;
  await phone.selectOption('S75');
  await page.locator('[data-state]').filter({ hasText: 'could not be loaded' }).waitFor();
  assert.equal(await download.isVisible(), false);
  assert.equal(await download.getAttribute('href'), null);
  offline = false;
  await page.locator('[data-language][lang=ru]').click();
  await download.waitFor();
  await page.locator('[data-back]').click();
  await page.locator('[data-apps] a').waitFor();
  assert.equal(await search.inputValue(), 'sam');
  assert.equal(await phone.inputValue(), 'S75');
  assert.equal(await page.evaluate(() => document.documentElement.lang), 'ru');
  await page.locator('nav a[href*="/install"]').click();
  assert.equal(await phone.inputValue(), 'S75');
  await page.route('**/v1/firmware.json', route => route.fulfill({ json: { releases: [] } }));
  await page.goto('/firmware?phone=S75&channel=testing');
  await page.waitForFunction(() => !location.search.includes('channel'));
  assert.equal(await page.locator('[data-channel]:visible').count(), 0);
  assert.deepEqual(errors, []);
}

async function main() {
  const browser = await chromium.launch({ executablePath: process.env.CHROMIUM });
  try {
    const page = await browser.newPage({
      baseURL: process.argv[2] || 'http://127.0.0.1:8089',
      viewport: { width: 375, height: 790 },
    });
    page.setDefaultTimeout(5000);
    await check(page);
    console.log('Store navigation passed');
  } finally {
    await browser.close();
  }
}

main().catch(error => { console.error(error); process.exitCode = 1; });
