#!/usr/bin/env node
'use strict';
// Issue #558: load every Front Desk screen in a real browser at five widths and walk it by keyboard.
// Report-only: prints one line per finding and a summary, and saves a screenshot per screen and width.
// A finding does not fail the job; only a crash of this script does (exit 2).
//
// Env: SCREEN_CHECK_URL (site root), SCREEN_CHECK_USER, SCREEN_CHECK_PASS (disposable admin),
//      SCREEN_CHECK_OUT (folder for screenshots and the JSON report), NODE_PATH (Playwright module).

const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const base = (process.env.SCREEN_CHECK_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
const user = process.env.SCREEN_CHECK_USER || 'admin';
const pass = process.env.SCREEN_CHECK_PASS || '';
const outDir = process.env.SCREEN_CHECK_OUT || path.join(process.cwd(), 'screen-check');
const WIDTHS = [320, 375, 768, 1024, 1440];
const KEYBOARD_WIDTHS = [375, 1440];
const MAX_TABS = 200;

fs.mkdirSync(outDir, { recursive: true });
const findings = [];
const seen = new Set();
function note(kind, screen, width, detail) {
  const key = `${kind}|${screen}|${detail}`;
  const line = `FINDING ${kind} [${screen} @${width}px] ${detail}`;
  if (seen.has(key)) return;
  seen.add(key);
  findings.push({ kind, screen, width, detail });
  process.stdout.write(line + '\n');
}

function slug(s) { return s.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').toLowerCase().slice(0, 60); }

async function login(page) {
  await page.goto(`${base}/wp-login.php`);
  await page.fill('#user_login', user);
  await page.fill('#user_pass', pass);
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  if (!page.url().includes('/wp-admin')) throw new Error('admin login failed');
}

async function adminScreens(page) {
  await page.goto(`${base}/wp-admin/admin.php?page=tzsem`);
  const hrefs = await page.$$eval('#adminmenu a[href]', as => as.map(a => a.getAttribute('href')));
  const screens = new Map();
  for (const h of hrefs) {
    const m = h && h.match(/^(admin|tools)\.php\?page=(tz[a-z0-9_-]*)$/i);
    if (m) screens.set(m[2], `/wp-admin/${h}`);
  }
  screens.set('tzsem (operations view)', '/wp-admin/admin.php?page=tzsem&view=operations');
  screens.set('tzsem (intelligence view)', '/wp-admin/admin.php?page=tzsem&view=intelligence');
  screens.set('tzsem-setup (smart setup)', '/wp-admin/admin.php?page=tzsem-setup&step=quick');
  for (let i = 1; i <= 9; i++) screens.set(`tzsem-setup (details step ${i})`, `/wp-admin/admin.php?page=tzsem-setup&step=${i}`);
  return [...screens].map(([name, url]) => ({ name, url, scope: '#wpbody-content' }));
}

function publicScreens() {
  const list = (process.env.SCREEN_CHECK_PUBLIC || '').split(',').filter(Boolean);
  return list.map(item => {
    const [name, id] = item.split('=');
    return { name: `public: ${name}`, url: `/?page_id=${id}`, scope: 'main', public: true };
  });
}

// Elements that stick out past the right edge of the window, outside any scrolling box.
async function overflow(page, scope) {
  return page.evaluate(sel => {
    const root = document.querySelector(sel) || document.body;
    const vw = document.documentElement.clientWidth;
    const pageWide = document.documentElement.scrollWidth > vw + 1;
    const scrolls = el => {
      for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
        const o = getComputedStyle(p).overflowX;
        if ((o === 'auto' || o === 'scroll' || o === 'hidden') && p.scrollWidth > p.clientWidth + 1) return true;
      }
      return false;
    };
    const out = [];
    for (const el of root.querySelectorAll('*')) {
      const r = el.getBoundingClientRect();
      if (r.width === 0 || r.height === 0) continue;
      if (getComputedStyle(el).visibility === 'hidden') continue;
      if (r.right > vw + 1 && !scrolls(el)) {
        // Keep only the outermost offender.
        let parentOut = false;
        for (let p = el.parentElement; p && p !== root.parentElement; p = p.parentElement) {
          if (p.getBoundingClientRect().right > vw + 1) { parentOut = true; break; }
        }
        if (parentOut) continue;
        const id = el.id ? `#${el.id}` : '';
        const cls = el.classList.length ? '.' + [...el.classList].slice(0, 3).join('.') : '';
        out.push(`${el.tagName.toLowerCase()}${id}${cls} right edge ${Math.round(r.right)}px`);
      }
    }
    return { pageWide, items: out.slice(0, 8) };
  }, scope);
}

async function describeFocus(page) {
  return page.evaluate(() => {
    const el = document.activeElement;
    if (!el || el === document.body) return null;
    const cs = getComputedStyle(el);
    const r = el.getBoundingClientRect();
    const outline = cs.outlineStyle !== 'none' && parseFloat(cs.outlineWidth) > 0;
    const shadow = cs.boxShadow && cs.boxShadow !== 'none';
    // A visually hidden control (common for toggles) is fine if a sibling or its label shows focus.
    let helper = false;
    const sib = el.nextElementSibling;
    if (sib) {
      const ss = getComputedStyle(sib);
      helper = (ss.outlineStyle !== 'none' && parseFloat(ss.outlineWidth) > 0) || (ss.boxShadow && ss.boxShadow !== 'none');
    }
    const id = el.id ? `#${el.id}` : '';
    const nm = el.getAttribute('name') ? `[name=${el.getAttribute('name')}]` : '';
    const txt = (el.innerText || el.value || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    let inScope = false;
    for (let p = el; p; p = p.parentElement) {
      if (p.id === 'wpbody-content' || p.tagName === 'MAIN') { inScope = true; break; }
    }
    return {
      key: `${el.tagName.toLowerCase()}${id}${nm}`,
      label: `${el.tagName.toLowerCase()}${id}${nm}${txt ? ` "${txt}"` : ''}`,
      visible: r.width > 1 && r.height > 1 && cs.visibility !== 'hidden' && parseFloat(cs.opacity) > 0.05,
      offscreen: r.bottom < -5 || r.right < -5,
      indicator: outline || shadow || helper,
      inScope,
    };
  });
}

async function keyboardWalk(page, screen, width) {
  await page.evaluate(sel => {
    const root = document.querySelector(sel) || document.body;
    const t = document.createElement('span');
    t.tabIndex = -1; t.id = 'tzsem-screen-check-start';
    root.prepend(t); t.focus();
  }, screen.scope);
  const order = [];
  let reachedEnd = false;
  for (let i = 0; i < MAX_TABS; i++) {
    await page.keyboard.press('Tab');
    const f = await describeFocus(page);
    if (!f) continue;
    if (!f.inScope) { reachedEnd = true; break; }
    if (order.length > 3 && order[order.length - 1] === f.key && order[order.length - 2] === f.key) {
      note('focus-stuck', screen.name, width, `focus stays on ${f.label}`);
      break;
    }
    order.push(f.key);
    if (!f.visible && !f.offscreen) note('focus-invisible', screen.name, width, `focus lands on a hidden element ${f.label}`);
    else if (f.offscreen) note('focus-offscreen', screen.name, width, `focus moves off screen to ${f.label}`);
    else if (!f.indicator) note('no-focus-ring', screen.name, width, `no visible focus indicator on ${f.label}`);
  }
  if (!reachedEnd && order.length >= MAX_TABS) note('long-tab-order', screen.name, width, `more than ${MAX_TABS} tab stops in the screen`);
  // Controls a mouse user can reach but the keyboard cannot.
  const unreachable = await page.evaluate(sel => {
    const root = document.querySelector(sel) || document.body;
    const out = [];
    for (const el of root.querySelectorAll('[onclick], [data-action], .button, [role="button"]')) {
      const r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) continue;
      const tag = el.tagName.toLowerCase();
      const natural = ['a', 'button', 'input', 'select', 'textarea', 'summary'].includes(tag) && !(tag === 'a' && !el.hasAttribute('href'));
      if (!natural && el.tabIndex < 0) {
        out.push(`${tag}${el.id ? '#' + el.id : ''}${el.classList.length ? '.' + [...el.classList].slice(0, 2).join('.') : ''} "${(el.innerText || '').trim().slice(0, 30)}"`);
      }
    }
    return out.slice(0, 8);
  }, screen.scope);
  for (const u of unreachable) note('not-keyboard-reachable', screen.name, width, u);
  return order.length;
}

async function checkScreen(context, screen) {
  const page = await context.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(String(e.message || e).slice(0, 160)));
  try {
    for (const width of WIDTHS) {
      await page.setViewportSize({ width, height: 900 });
      const resp = await page.goto(base + screen.url, { waitUntil: 'load', timeout: 45000 });
      if (!resp || resp.status() >= 400) { note('http-error', screen.name, width, `status ${resp ? resp.status() : 'none'}`); return; }
      const body = await page.content();
      const php = body.match(/(Fatal error|Warning|Notice|Deprecated)<\/b>:[^<]{0,140}/);
      if (php) note('php-output', screen.name, width, php[0].replace(/<[^>]+>/g, ''));
      const o = await overflow(page, screen.scope);
      if (o.pageWide || o.items.length) {
        note('overflow', screen.name, width, o.items.length ? o.items.join('; ') : 'page scrolls sideways');
      }
      await page.screenshot({ path: path.join(outDir, `${slug(screen.name)}-${width}.png`), fullPage: true });
      if (KEYBOARD_WIDTHS.includes(width)) {
        const stops = await keyboardWalk(page, screen, width);
        process.stdout.write(`CHECKED [${screen.name} @${width}px] ${stops} tab stops\n`);
      }
    }
    for (const e of errors) note('js-error', screen.name, 0, e);
  } finally {
    await page.close();
  }
}

(async () => {
  const browser = await chromium.launch();
  const context = await browser.newContext({ reducedMotion: 'reduce' });
  const page = await context.newPage();
  await login(page);
  const screens = [...(await adminScreens(page)), ...publicScreens()];
  await page.close();
  process.stdout.write(`Checking ${screens.length} screens at ${WIDTHS.join(', ')}px; keyboard at ${KEYBOARD_WIDTHS.join(', ')}px\n`);
  // Public pages are checked as a visitor, without the admin bar.
  const visitor = await browser.newContext({ reducedMotion: 'reduce' });
  for (const s of screens) {
    try { await checkScreen(s.public ? visitor : context, s); } catch (e) { note('check-error', s.name, 0, String(e.message || e).slice(0, 200)); }
  }
  await visitor.close();
  await browser.close();
  fs.writeFileSync(path.join(outDir, 'screen-check.json'), JSON.stringify({ screens: screens.map(s => s.name), findings }, null, 1));
  const byKind = {};
  for (const f of findings) byKind[f.kind] = (byKind[f.kind] || 0) + 1;
  process.stdout.write(`Summary (screen-check): ${screens.length} screens, ${findings.length} findings ${JSON.stringify(byKind)}\n`);
})().catch(e => { process.stderr.write(`screen-check crashed: ${e.stack || e}\n`); process.exit(2); });
