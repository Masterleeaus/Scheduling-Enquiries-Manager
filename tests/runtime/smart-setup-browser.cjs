#!/usr/bin/env node
'use strict';

const assert = require('node:assert/strict');
const { chromium } = require('playwright');

async function main() {
  const base = process.env.WP_URL;
  const user = process.env.TZSEM_SETUP_ADMIN;
  const password = process.env.TZSEM_SETUP_PASS;
  assert(base && user && password, 'disposable WordPress fixture credentials are required');
  assert(['127.0.0.1', 'localhost'].includes(new URL(base).hostname), 'loopback fixture required');
  const offline = process.env.TZSEM_OFFLINE_BROWSER === '1';
  const nonlocal = [];
  const browser = await chromium.launch({headless: true, args: offline ? ['--disable-background-networking','--disable-component-update','--disable-sync','--no-first-run'] : []});
  try {
    // All three steps are ordinary HTML forms. A no-JS browser must be able to finish them.
    const context = await browser.newContext({javaScriptEnabled: false, viewport: {width: 320, height: 900}});
    if (offline) context.on('request', request => {
      const target = new URL(request.url());
      if (['http:', 'https:'].includes(target.protocol) && target.origin !== new URL(base).origin) nonlocal.push(target.origin);
    });
    const page = await context.newPage();
    await page.goto(base + '/wp-login.php' + (offline ? '?redirect_to='+encodeURIComponent(base+'/wp-admin/admin.php?page=tzsem-setup&step=quick') : ''));
    await page.locator('#user_login').fill(user);
    await page.locator('#user_pass').fill(password);
    await Promise.all([page.waitForURL('**/wp-admin/**'), page.locator('#wp-submit').click()]);
    if (offline) { const actual=new URL(page.url()), expected=new URL(base+'/wp-admin/admin.php?page=tzsem-setup&step=quick'); assert.equal(actual.origin,expected.origin);assert.equal(actual.pathname,expected.pathname);assert.equal(actual.search,expected.search); }
    await page.goto(base + '/wp-admin/admin.php?page=tzsem-setup&step=quick');
    const setup = page.locator('.tzsem-quick-setup');
    async function verifyStage(label) {
      await setup.waitFor({state: 'visible'});
      assert.equal(await setup.locator('[aria-current="step"]').textContent(), label);
      for (const width of [320, 375, 768, 1280]) {
        await page.setViewportSize({width, height: 900});
        // Evaluate DOM geometry, not screenshots, without enabling page scripts.
        const violations = await setup.evaluate(root => {
          const bounds = root.getBoundingClientRect();
          const right = Math.min(document.documentElement.clientWidth, bounds.right);
          const left = Math.max(0, bounds.left);
          const nodes = [...root.querySelectorAll('p,li,a.button,button,input:not([type=hidden]),select,textarea,h1,h2')];
          return nodes.filter(node => {
            const rect = node.getBoundingClientRect();
            if (rect.width === 0 || rect.height === 0) return false;
            const textOverflow = !node.matches('input,select,textarea') && node.scrollWidth > node.clientWidth + 2;
            return rect.left < left - 2 || rect.right > right + 2 || textOverflow;
          }).map(node => node.tagName + ':' + (node.name || node.textContent.trim().slice(0, 30)));
        });
        assert.deepEqual(violations, [], label + ' @ ' + width + 'px');
        console.log('PASS setup viewport ' + label + ' @ ' + width + 'px');
      }
      await page.setViewportSize({width: 320, height: 900});
    }
    await verifyStage('Your business');
    // A legal maximum-length identifier exposes unbroken text overflow at preview.
    const businessName = 'CleaningBusiness'.repeat(12).slice(0, 190);
    await setup.locator('input[name="business_name"]').fill(businessName);
    await setup.locator('select[name="vertical"]').selectOption('other');
    await setup.locator('input[name="service_area"]').fill('Melbourne');
    await Promise.all([page.waitForURL('**step=quick-review**'), setup.getByRole('button', {name:'Continue'}).click()]);
    await verifyStage('Review configuration');
    await setup.locator('textarea[name="services"]').fill('Regular clean\nDeep clean');
    await setup.locator('textarea[name="opening_hours"]').fill('Monday to Friday');
    await setup.locator('select[name="calendar"]').selectOption('0');
    await setup.locator('select[name="intake_mode"]').selectOption('request');
    await Promise.all([page.waitForURL('**step=quick-launch**'), setup.getByRole('button', {name:'Continue'}).click()]);
    await verifyStage('Preview and launch');
    assert.equal(await setup.locator('strong').first().textContent(), businessName);
    await Promise.all([page.waitForNavigation(), setup.getByRole('button', {name:'Save configuration'}).click()]);
    await setup.getByText('Business details and booking confirmation settings saved.', {exact:true}).waitFor();
    await verifyStage('Preview and launch');
    if (offline) assert.deepEqual(nonlocal, [], 'no external browser requests');
    console.log('PASS all smart setup steps saved without JavaScript in disposable installed ZIP');
    await context.close();
  } finally {
    await browser.close();
  }
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
