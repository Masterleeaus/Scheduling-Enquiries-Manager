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
  const key = `${kind}|${screen}|${width}|${detail}`;
  const line = `FINDING ${kind} [${screen} @${width}px] ${detail}`;
  if (seen.has(key)) return;
  seen.add(key);
  findings.push({ kind, screen, width, detail });
  process.stdout.write(line + '\n');
}

function slug(s) { return s.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').toLowerCase().slice(0, 60); }

async function login(page) {
  await page.goto(`${base}/wp-login.php`+(process.env.TZSEM_OFFLINE_BROWSER==='1'?'?redirect_to='+encodeURIComponent(base+'/wp-admin/admin.php?page=tzsem'):''));
  await page.fill('#user_login', user);
  await page.fill('#user_pass', pass);
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  if (!page.url().includes('/wp-admin')) throw new Error('admin login failed');
  if (process.env.TZSEM_OFFLINE_BROWSER==='1') { const actual=new URL(page.url()), expected=new URL(base+'/wp-admin/admin.php?page=tzsem'); if (actual.origin!==expected.origin || actual.pathname!==expected.pathname || actual.search!==expected.search) throw new Error('offline login did not land on the local plugin route'); }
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

// Describes the focused element and tags it with a number, so two links with the same tag are told apart.
async function describeFocus(page) {
  return page.evaluate(() => {
    const el = document.activeElement;
    if (!el || el === document.body) return null;
    if (!el.dataset.tzsemSc) el.dataset.tzsemSc = String(document.querySelectorAll('[data-tzsem-sc]').length + 1);
    const cs = getComputedStyle(el);
    const r = el.getBoundingClientRect();
    const id = el.id ? `#${el.id}` : '';
    const nm = el.getAttribute('name') ? `[name=${el.getAttribute('name')}]` : '';
    const txt = (el.innerText || el.value || el.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 40);
    let inScope = false;
    for (let p = el; p; p = p.parentElement) {
      if (p.id === 'wpbody-content' || p.tagName === 'MAIN') { inScope = true; break; }
    }
    const hidden = !(r.width > 1 && r.height > 1 && cs.visibility !== 'hidden' && parseFloat(cs.opacity) > 0.05);
    // A visually hidden control (a styled switch or checkbox) shows focus on its label, so measure the label.
    let box = el;
    if (hidden) {
      const lab = el.closest('label') || (el.id && document.querySelector(`label[for="${CSS.escape(el.id)}"]`));
      if (lab) box = lab;
    }
    const b = box.getBoundingClientRect();
    return {
      key: el.dataset.tzsemSc,
      // Date and time fields take one Tab per part (day, month, year), so repeats there are expected.
      segmented: el.tagName === 'INPUT' && ['date', 'time', 'datetime-local', 'month', 'week'].includes(el.type),
      label: `${el.tagName.toLowerCase()}${id}${nm}${txt ? ` "${txt}"` : ''}`,
      hidden: hidden && box === el,
      offscreen: b.bottom < -5 || b.right < -5 || b.top > window.innerHeight + 5,
      clip: { x: Math.max(0, b.left - 6), y: Math.max(0, b.top - 6), width: Math.max(4, Math.min(b.width + 12, window.innerWidth)), height: Math.max(4, Math.min(b.height + 12, window.innerHeight)) },
      inScope,
    };
  });
}

// True when the element looks the same focused and unfocused: no visible focus indicator.
async function focusLooksSame(page, f) {
  try {
    const clip = f.clip;
    if (clip.x + clip.width > page.viewportSize().width) clip.width = Math.max(4, page.viewportSize().width - clip.x);
    if (clip.y + clip.height > page.viewportSize().height) clip.height = Math.max(4, page.viewportSize().height - clip.y);
    const on = await page.screenshot({ clip, animations: 'disabled', caret: 'hide' });
    await page.evaluate(() => document.activeElement && document.activeElement.blur());
    const off = await page.screenshot({ clip, animations: 'disabled', caret: 'hide' });
    await page.evaluate(k => { const el = document.querySelector(`[data-tzsem-sc="${k}"]`); if (el) el.focus({ preventScroll: true }); }, f.key);
    return on.equals(off);
  } catch (e) {
    return false;
  }
}

async function keyboardWalk(page, screen, width) {
  await page.evaluate(sel => {
    const root = document.querySelector(sel) || document.body;
    const t = document.createElement('span');
    t.tabIndex = -1; t.id = 'tzsem-screen-check-start';
    root.prepend(t); t.focus();
  }, screen.scope);
  const visited = new Set();
  let last = null;
  let stops = 0;
  let repeats = 0;
  for (let i = 0; i < MAX_TABS; i++) {
    await page.keyboard.press('Tab');
    const f = await describeFocus(page);
    if (!f) continue;
    if (!f.inScope) break;
    if (f.key === last) {
      repeats++;
      if (f.segmented && repeats < 6) continue;
      note('focus-stuck', screen.name, width, `Tab does not move on from ${f.label}`); break;
    }
    repeats = 0;
    if (visited.has(f.key)) { note('focus-loop', screen.name, width, `Tab cycles back to ${f.label}`); break; }
    visited.add(f.key); last = f.key; stops++;
    if (f.hidden) { note('focus-invisible', screen.name, width, `focus lands on a hidden element ${f.label}`); continue; }
    if (f.offscreen) { note('focus-offscreen', screen.name, width, `focus moves off screen to ${f.label}`); continue; }
    if (await focusLooksSame(page, f)) note('no-focus-ring', screen.name, width, `no visible change when ${f.label} has focus`);
  }
  if (stops >= MAX_TABS) note('long-tab-order', screen.name, width, `more than ${MAX_TABS} tab stops in the screen`);
  // Controls a mouse user can reach but the keyboard cannot.
  const reachability = await page.evaluate(({ sel, booking, visitedKeys }) => {
    const root = document.querySelector(sel) || document.body;
    const out = [], disabledNav = [];
    const selector = '[onclick], [data-action], .button, [role="button"]' +
      (booking ? ', .fieldCalendar a.ui-datepicker-prev, .fieldCalendar a.ui-datepicker-next' : '');
    for (const el of root.querySelectorAll(selector)) {
      const r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) continue;
      const tag = el.tagName.toLowerCase();
      const calendar = booking && el.matches('a.ui-datepicker-prev, a.ui-datepicker-next') && el.closest('.fieldCalendar');
      if (calendar) {
        const dir = el.classList.contains('ui-datepicker-prev') ? 'previous' : 'next';
        const role = el.getAttribute('role');
        const aria = el.getAttribute('aria-disabled');
        const label = (el.getAttribute('aria-label') || '').trim();
        const disabled = el.classList.contains('ui-state-disabled');
        const hasActivation = ['href', 'onclick', 'data-handler', 'data-action', 'data-event'].some(k => el.hasAttribute(k));
        if (disabled && role === 'button' && aria === 'true' && el.tabIndex === -1 && !hasActivation && label &&
            !visitedKeys.includes(el.dataset.tzsemSc)) {
          // Verify disabled navigation cannot activate on either keyboard action.
          const monthState = () => Array.from(calendar.querySelectorAll('.ui-datepicker-title')).map(title =>
            [title.textContent, ...Array.from(title.querySelectorAll('select'), s => s.value)]);
          const before = JSON.stringify(monthState());
          const blocked = before !== '[]' && ['Enter', ' '].every(key => {
            const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
            return !el.dispatchEvent(event) && event.defaultPrevented && el.isConnected &&
              JSON.stringify(monthState()) === before;
          });
          if (blocked) { disabledNav.push(dir); continue; }
        }
        // Do not let the disabled-navigation exception hide an active or malformed control.
        if (disabled || role !== 'button' || aria !== 'false' || el.tabIndex !== 0 || !label ||
            el.getAttribute('data-handler') !== (dir === 'previous' ? 'prev' : 'next') ||
            !visitedKeys.includes(el.dataset.tzsemSc)) {
          out.push('datepicker ' + dir + ' navigation lacks verified disabled semantics or active keyboard reachability');
          continue;
        }
      }
      const natural = ['a', 'button', 'input', 'select', 'textarea', 'summary'].includes(tag) && !(tag === 'a' && !el.hasAttribute('href'));
      if (!natural && el.tabIndex < 0) {
        out.push(`${tag}${el.id ? '#' + el.id : ''}${el.classList.length ? '.' + [...el.classList].slice(0, 2).join('.') : ''} "${(el.innerText || '').trim().slice(0, 30)}"`);
      }
    }
    return { unreachable: out.slice(0, 8), disabledNav };
  }, { sel: screen.scope, booking: screen.name === 'public: tz_sem_booking_page', visitedKeys: [...visited] });
  for (const u of reachability.unreachable) note('not-keyboard-reachable', screen.name, width, u);
  for (const dir of reachability.disabledNav) {
    process.stdout.write(`VERIFIED_DISABLED_DATEPICKER_NAV [${screen.name} @${width}px] ${dir} (aria-disabled=true, tabindex=-1, no activation handler, Enter/Space suppressed)\n`);
  }
  return stops;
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
  const offline = process.env.TZSEM_OFFLINE_BROWSER === '1';
  const nonlocal = [];
  if (offline && !['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) throw new Error('loopback fixture required');
  const watch = context => {
    if (offline) context.on('request', request => {
      const target = new URL(request.url());
      if (['http:', 'https:'].includes(target.protocol) && target.origin !== new URL(base).origin) nonlocal.push(target.origin);
    });
  };
  const browser = await chromium.launch(offline ? {args: ['--disable-background-networking','--disable-component-update','--disable-sync','--no-first-run']} : {});
  const context = await browser.newContext({ reducedMotion: 'reduce' });
  watch(context);
  const page = await context.newPage();
  await login(page);
  const screens = [...(await adminScreens(page)), ...publicScreens()];
  await page.close();
  process.stdout.write(`Checking ${screens.length} screens at ${WIDTHS.join(', ')}px; keyboard at ${KEYBOARD_WIDTHS.join(', ')}px\n`);
  // Public pages are checked as a visitor, without the admin bar.
  const visitor = await browser.newContext({ reducedMotion: 'reduce' });
  watch(visitor);
  for (const s of screens) {
    try { await checkScreen(s.public ? visitor : context, s); } catch (e) { note('check-error', s.name, 0, String(e.message || e).slice(0, 200)); }
  }
  await visitor.close();
  await browser.close();
  if (offline && nonlocal.length) throw new Error('external browser requests attempted');
  fs.writeFileSync(path.join(outDir, 'screen-check.json'), JSON.stringify({ screens: screens.map(s => s.name), findings }, null, 1));
  const byKind = {};
  for (const f of findings) byKind[f.kind] = (byKind[f.kind] || 0) + 1;
  process.stdout.write(`Summary (screen-check): ${screens.length} screens, ${findings.length} findings ${JSON.stringify(byKind)}\n`);
})().catch(e => { process.stderr.write(`screen-check crashed: ${e.stack || e}\n`); process.exit(2); });
