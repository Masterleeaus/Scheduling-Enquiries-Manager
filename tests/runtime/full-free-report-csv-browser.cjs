#!/usr/bin/env node
'use strict';
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
async function main() {
  const base = process.env.WP_URL;
  const admin = process.env.TZSEM_SETUP_ADMIN;
  const password = process.env.TZSEM_SETUP_PASS;
  const reader = process.env.TZSEM_REPORT_READER;
  assert(base && admin && password && reader);
  const origin = new URL(base);
  assert(['127.0.0.1','localhost'].includes(origin.hostname), 'loopback fixture required');
  assert.equal(process.env.TZSEM_OFFLINE_BROWSER, '1', 'private fixture mode required');
  const browser = await chromium.launch({headless:true,args:['--disable-background-networking','--disable-component-update','--disable-sync','--no-first-run']});
  const nonlocal = [];
  const context = async () => {
    const c = await browser.newContext();
    c.on('request', req => {
      const u = new URL(req.url());
      if (['http:','https:'].includes(u.protocol) && u.origin !== origin.origin) nonlocal.push(u.origin);
    });
    return c;
  };
  const login = async (ctx, name, returnPath) => {
    const page = await ctx.newPage();
    await page.goto(base+'/wp-login.php?redirect_to='+encodeURIComponent(base+returnPath));
    await page.locator('#user_login').fill(name);
    await page.locator('#user_pass').fill(password);
    await Promise.all([page.waitForNavigation(), page.locator('#wp-submit').click()]);
    const destination=new URL(base+returnPath), actual=new URL(page.url());
    assert.equal(actual.origin,origin.origin);assert.equal(actual.pathname,destination.pathname);assert.equal(actual.search,destination.search,'login stays on the requested local fixture route');
    return page;
  };
  try {
    const owner = await context();
    const page = await login(owner, admin, '/wp-admin/admin.php?page=tzsem-booking-report');
    const date = new Date().toISOString().slice(0,10);
    const route = '/wp-admin/admin.php?page=tzsem-booking-report&from='+date+'&to='+date;
    await page.goto(base+route);
    const link = page.locator('a[href*="action=tzsem_booking_report_csv"]');
    assert.equal(await link.count(),1,'installed report download link');
    const href = new URL(await link.getAttribute('href'),base);
    assert.equal(href.origin,origin.origin,'report link stays local');
    const csv = await owner.request.get(href.href,{maxRedirects:0});
    assert.equal(csv.status(),200);
    assert.equal(new URL(csv.url()).origin,origin.origin,'response stays on private loopback');
    assert.match(csv.headers()['content-type']||'',/^text\/csv/i);
    assert.match(csv.headers()['content-disposition']||'',/attachment;.*booking-report-/i);
    const text = await csv.text();
    assert.equal(text.split(/\r?\n/)[0].replace(/^\uFEFF/,''),'date,appointments,cancelled,active');
    assert(!text.includes('@example.test'),'no customer email in aggregate report');
    const invalid = new URL(href.href); invalid.searchParams.delete('_wpnonce');
    assert.equal((await owner.request.get(invalid.href,{maxRedirects:0})).status(),403,'missing nonce refused');
    await owner.close();
    const staff = await context();
    await login(staff,reader,'/wp-admin/profile.php');
    assert.equal((await staff.request.get(href.href,{maxRedirects:0})).status(),403,'unauthorized reader refused');
    await staff.close();
    assert.deepEqual(nonlocal,[],'no external browser requests');
    console.log('PASS installed report CSV bytes, local download, nonce and role boundary');
  } finally { await browser.close(); }
}
main().catch(err => { console.error(err.message); process.exitCode = 1; });
