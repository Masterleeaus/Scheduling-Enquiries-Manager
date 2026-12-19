#!/usr/bin/env node
'use strict';

const { spawnSync } = require('node:child_process');
const path = require('node:path');

const root = process.env.WP_ROOT;
const baseUrl = process.env.FREE_CANDIDATE_BROWSER_URL;
const stage = process.env.CANDIDATE_STAGE || 'candidate';
const runtimeDir = __dirname;
const cliCommand = (process.env.WP_CLI || 'wp').trim().split(/\s+/);
const wpBin = cliCommand.shift();

function wp(args, extraEnv = {}) {
  const flags = process.getuid?.() === 0 ? ['--allow-root'] : [];
  const result = spawnSync(wpBin, [...cliCommand, ...flags, `--path=${root}`, ...args], {
    encoding: 'utf8',
    env: { ...process.env, ...extraEnv },
    timeout: 60000,
  });
  if (result.error || result.status !== 0) {
    throw new Error(`WP-CLI ${args.join(' ')} failed: ${result.error?.message || result.stderr || result.stdout}`);
  }
  return result.stdout.trim();
}

function check(name, ok, detail = '') {
  if (!ok) throw new Error(`${name}: ${detail || 'acceptance failed'}`);
  process.stdout.write(`PASS [${stage}] ${name}${detail ? ` -- ${detail}` : ''}\n`);
}

function values(output, prefix) {
  const found = {};
  for (const line of output.split(/\r?\n/)) {
    const match = line.match(new RegExp(`^${prefix}([A-Z0-9_]+)=(.*)$`));
    if (match) found[match[1]] = match[2];
  }
  return found;
}

async function restoreOfferedDate(calendar, targetMonth, day) {
  for (let step = 0; step < 3; step++) {
    const months = await calendar.locator('td[data-month][data-year]:not(.ui-datepicker-other-month)').evaluateAll(cells =>
      [...new Set(cells.map(cell => Number(cell.dataset.year) * 12 + Number(cell.dataset.month)))]);
    if (months.length !== 1 || !Number.isSafeInteger(months[0])) {
      throw new Error('cannot identify one rendered datepicker month');
    }
    if (months[0] === targetMonth) {
      await day.waitFor({ state: 'visible', timeout: 3000 });
      return;
    }
    if (step === 2) break;
    const delta = months[0] < targetMonth ? 1 : -1;
    const adjacent = months[0] + delta;
    const month = adjacent % 12;
    const year = Math.floor(adjacent / 12);
    await calendar.locator(delta === 1 ? '.ui-datepicker-next' : '.ui-datepicker-prev').click({ timeout: 3000 });
    await calendar.locator(`td[data-month="${month}"][data-year="${year}"]:not(.ui-datepicker-other-month)`)
      .first().waitFor({ state: 'attached', timeout: 3000 });
  }
  throw new Error('could not restore the original offered datepicker month');
}

async function activateDatepickerDay(calendar, day, slot, targetMonth) {
  const clickExactDay = async () => {
    if ((await day.count()) !== 1 || !(await day.isEnabled({ timeout: 3000 }))) {
      throw new Error('expected one enabled original offered day');
    }
    await day.click({ timeout: 10000 });
  };
  try {
    await clickExactDay();
  } catch (error) {
    const message = error instanceof Error ? error.message : String(error);
    const afterCount = await day.count();
    const redrawn = /element is not stable|detached from the DOM|not attached to the DOM/i.test(message);
    const vanished = afterCount === 0 && /timeout|expected one enabled original offered day/i.test(message);
    if ((!redrawn && !vanished) || afterCount > 1) throw error;
    // A real click may have already selected the exact day just before the redraw.
    if (await slot.isVisible()) return;
    await restoreOfferedDate(calendar, targetMonth, day);
    await clickExactDay();
  }
}

async function main() {
  if (!root || !baseUrl || !process.env.CANDIDATE_ZIP_SHA) {
    throw new Error('Set WP_ROOT, FREE_CANDIDATE_BROWSER_URL and CANDIDATE_ZIP_SHA');
  }
  const { chromium } = require('playwright');
  const browser = await chromium.launch({
    headless: true,
    args: ['--disable-background-networking', '--disable-component-update', '--disable-sync', '--no-first-run'],
  });
  const context = await browser.newContext();
  const page = await context.newPage();
  const externalBrowserRequests = new Set();
  page.on('request', request => {
    const url = new URL(request.url());
    if ((url.protocol === 'http:' || url.protocol === 'https:') && !['127.0.0.1', 'localhost', '::1'].includes(url.hostname)) {
      externalBrowserRequests.add(url.hostname);
    }
  });
  let bookingPageId = '';
  let rescheduleId = '';
  let enquiryPageId = '';
  const enquiryEmail = `candidate-${process.pid}-${Date.now()}@example.test`;
  const enquiryMarker = 'Please confirm availability for a local Free browser journey.';

  try {
    // Public booking: render the installed form in Chromium, complete its real fields and CAPTCHA, and submit it.
    const setup = wp(['eval-file', path.join(runtimeDir, 'oversell-state.php'), '--user=1'], {
      TZSEM_OS_MODE: 'setup', TZSEM_OS_FIXTURE_DAYS: stage === 'upgraded' ? '37' : '30',
    });
    const booking = values(setup, 'TZSEM_OS_');
    check('stored booking fixture declares a valid name-field shape',
      /^(0|1)$/.test(booking.HAS_NAME ?? '') && (stage !== 'fresh' || booking.HAS_NAME === '1'));
    const expectedNames = Number(booking.HAS_NAME);
    bookingPageId = booking.PAGE;
    check('booking fixture exists', Boolean(bookingPageId && booking.DATE), setup.replace(/\s+/g, ' '));

    // The preceding upgraded HTTP oversell test intentionally leaves its +30 day booking.
    const beforeBooking = values(wp(['eval-file', path.join(runtimeDir, 'oversell-state.php'), '--user=1'], {
      TZSEM_OS_MODE: 'count', TZSEM_OS_DATE: booking.DATE, TZSEM_OS_SLOT: '09:00/10:00',
    }), 'TZSEM_OS_').OCCUPIED;
    check('exact booking fixture slot is empty before browser entry', beforeBooking === '0',
      `${booking.DATE} 09:00/10:00 occupied=${beforeBooking ?? 'unknown'}`);

    await page.goto(`${baseUrl}/?page_id=${encodeURIComponent(bookingPageId)}`, { waitUntil: 'domcontentloaded' });
    const form = page.locator('form.tz_sem_p_form');
    await form.waitFor({ state: 'visible', timeout: 30000 });
    const sequence = await form.locator('input[name="tz_sem_pform_psequence"]').inputValue();
    const name = form.locator(`[name="name${sequence}"]`);
    const email = form.locator(`[name="email${sequence}"]`);
    const slotField = form.locator(`[name="fieldname1${sequence}"]`);
    try {
      await Promise.all([...(expectedNames ? [name] : []), email, slotField].map(control =>
        control.waitFor({ state: 'attached', timeout: 10000 })));
      check('public booking form renders required controls', (await name.count()) === expectedNames && (await email.count()) === 1 && (await slotField.count()) === 1);
    } catch (error) {
      const controls = await form.locator('input, select, textarea').evaluateAll(nodes =>
        nodes.slice(0, 40).map(node => ({
          name: (node.getAttribute('name') || '').replace(/[^a-z0-9_:[\]-]/gi, '?').slice(0, 80),
          type: (node.getAttribute('type') || node.tagName).replace(/[^a-z0-9_-]/gi, '?').slice(0, 24),
        })));
      process.stderr.write(`[${stage}] booking control shape (no values): ${JSON.stringify(controls)}\n`);
      throw error;
    }
    if (expectedNames) await name.fill('Free browser booking');
    await email.fill(`booking-${process.pid}-${Date.now()}@example.test`);
    await form.locator('.tz_sem_field_service').selectOption({ label: 'Oversell visit' });
    const calendar = form.locator('.ui-datepicker-inline');
    await calendar.waitFor({ state: 'visible', timeout: 30000 });
    const [year, month, day] = booking.DATE.split('-').map(Number);
    const dateCell = calendar.locator(
      `td[data-handler="selectDay"][data-month="${month - 1}"][data-year="${year}"] a[data-date="${day}"]`,
    );
    for (let attempt = 0; attempt < 18 && (await dateCell.count()) === 0; attempt++) {
      await calendar.locator('.ui-datepicker-next').click();
    }
    check('booking date is available in the public datepicker', (await dateCell.count()) === 1, booking.DATE);
    const requestedSlot = form.locator(
      `.slotsCalendar .slots a[d="${booking.DATE}"][h1="9"][m1="0"][h2="10"][m2="0"]`,
    );
    await activateDatepickerDay(calendar, dateCell, requestedSlot, year * 12 + month - 1);
    await requestedSlot.waitFor({ state: 'visible', timeout: 30000 });
    await requestedSlot.click();
    check('booking slot is selected through the public controls',
      (await slotField.inputValue()).includes(`${booking.DATE} 09:00/10:00 0 1`), await slotField.inputValue());

    const captchaImage = form.locator('img[id^="captchaimg_"]');
    await captchaImage.waitFor({ state: 'attached', timeout: 30000 });
    await captchaImage.evaluate(img => img.decode());
    const cookieName = `rand_code${sequence}`;
    const cookie = (await context.cookies(baseUrl)).find(item => item.name === cookieName);
    check('booking CAPTCHA was issued to the browser', Boolean(cookie));
    const captchaOutput = wp(['eval-file', path.join(runtimeDir, 'oversell-state.php'), '--user=1'], {
      TZSEM_OS_MODE: 'answer',
      TZSEM_OS_CHALLENGE: cookie.value,
    });
    const captchaAnswer = values(captchaOutput, 'TZSEM_OS_').CODE;
    check('booking CAPTCHA answer exists for the issued browser challenge', Boolean(captchaAnswer));
    await form.locator('[name="hdcaptcha_tz_sem_scheduling_post"]').evaluate((field, answer) => {
      field.value = answer;
      field.dispatchEvent(new Event('input', { bubbles: true }));
      field.dispatchEvent(new Event('change', { bubbles: true }));
    }, captchaAnswer);

    const bookingOrigin = new URL(baseUrl).origin;
    const bookingRequests = [];
    const browserErrors = [];
    page.on('request', request => {
      const url = new URL(request.url());
      if (request.method() === 'POST' && url.origin === bookingOrigin) {
        const params = new URLSearchParams(request.postData() || '');
        const action = params.get('tz_sem_app_action') || url.searchParams.get('tz_sem_app_action') ||
          (request.isNavigationRequest() ? 'form_submit' : 'none');
        bookingRequests.push(`${request.method()} ${url.pathname}${url.search} action=${action} navigation=${request.isNavigationRequest()}`);
      }
    });
    page.on('requestfailed', request => {
      const url = new URL(request.url());
      if (request.method() === 'POST' && url.origin === bookingOrigin) {
        const params = new URLSearchParams(request.postData() || '');
        const action = params.get('tz_sem_app_action') || url.searchParams.get('tz_sem_app_action') ||
          (request.isNavigationRequest() ? 'form_submit' : 'none');
        bookingRequests.push(`${request.method()} ${url.pathname}${url.search} action=${action} navigation=${request.isNavigationRequest()} (${request.failure()?.errorText || 'request failed'})`);
      }
    });
    page.on('pageerror', error => browserErrors.push(error.message));
    page.on('console', message => {
      if (message.type() === 'error') browserErrors.push(message.text());
    });
    const submitButton = form.locator('.pbSubmit');
    await submitButton.waitFor({ state: 'visible', timeout: 30000 });
    await page.evaluate(() => {
      window.__tzsemBookingEvents = { click: false, submit: false };
      document.addEventListener('click', event => {
        if (event.target?.closest?.('.pbSubmit')) window.__tzsemBookingEvents.click = true;
      }, true);
      document.addEventListener('submit', event => {
        if (event.target?.matches?.('form.tz_sem_p_form')) window.__tzsemBookingEvents.submit = true;
      }, true);
    });
    const bookingResponse = page.waitForResponse(response => {
      const request = response.request();
      const url = new URL(response.url());
      const params = new URLSearchParams(request.postData() || '');
      const action = params.get('tz_sem_app_action') || url.searchParams.get('tz_sem_app_action') || '';
      return request.method() === 'POST' && request.isNavigationRequest() &&
        url.origin === bookingOrigin &&
        url.searchParams.get('page_id') === String(bookingPageId) &&
        !['get_slots', 'mv'].includes(action);
    }, { timeout: 45000 });
    await submitButton.click();
    const booked = await bookingResponse.catch(async error => {
      const formState = await form.evaluate(node => ({
        action: node.action,
        method: node.method,
        events: window.__tzsemBookingEvents,
        jqueryAvailable: typeof window.jQuery === 'function',
        jqueryValidatorAttached: typeof window.jQuery === 'function' && Boolean(window.jQuery(node).data('validator')),
        inlineSubmitHandler: node.getAttribute('onsubmit'),
        nativeValid: node.checkValidity(),
        invalidFields: Array.from(node.elements)
          .filter(field => field.willValidate && !field.checkValidity())
          .map(field => ({ name: field.name, type: field.type, message: field.validationMessage })),
        visibleErrors: Array.from(node.querySelectorAll('.tz_sem_efb_error'))
          .filter(message => getComputedStyle(message).display !== 'none')
          .map(message => message.textContent.trim()),
        submitControls: Array.from(node.querySelectorAll('.pbSubmit')).map(button => ({
          visible: !!(button.offsetWidth || button.offsetHeight || button.getClientRects().length),
          disabled: button.disabled,
          text: button.textContent.trim(),
        })),
        visibleValues: Array.from(node.querySelectorAll('input:not([type="hidden"]), select, textarea'))
          .filter(field => !!(field.offsetWidth || field.offsetHeight || field.getClientRects().length))
          .map(field => ({ name: field.name, type: field.type, value: field.value, required: field.required })),
      }));
      throw new Error(`${error.message}; browser requests: ${bookingRequests.join(', ') || 'none'}; browser errors: ${browserErrors.join(' | ') || 'none'}; form state: ${JSON.stringify(formState)}`);
    });
    const acceptedBookingStatus = [200, 201, 202, 204, 301, 302, 303].includes(booked.status());
    check('public booking is accepted by the installed ZIP', acceptedBookingStatus, `HTTP ${booked.status()}`);
    await page.waitForLoadState('domcontentloaded');
    const bookingText = (await page.locator('body').innerText()).replace(/\s+/g, ' ').trim();
    const instantOutcome = /Your booking is confirmed/i.test(bookingText);
    const requestOutcome = /Your booking request has been received and is pending review/i.test(bookingText);
    const occupied = values(wp(['eval-file', path.join(runtimeDir, 'oversell-state.php'), '--user=1'], {
      TZSEM_OS_MODE: 'count',
      TZSEM_OS_DATE: booking.DATE,
      TZSEM_OS_SLOT: '09:00/10:00',
    }), 'TZSEM_OS_').OCCUPIED;
    const bookingResponseType = (await booked.allHeaders())['content-type'] || 'unknown';
    check('browser receives the booking mode outcome', instantOutcome || requestOutcome,
      `HTTP ${booked.status()} ${booked.url()} -> ${page.url()} content-type=${bookingResponseType} occupied=${occupied} POSTs=${bookingRequests.join(', ') || 'none'} page=${bookingText.slice(0, 360) || '[empty page]'}`);
    check('booking is stored locally', occupied === '1', `occupied=${occupied}`);

    // Public enquiry: use the rendered consent-gated form and verify its local row and consent timestamp.
    const pageOutput = wp(['post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Free candidate browser enquiry', '--post_content=[tzsem_enquiry_form]', '--porcelain']);
    enquiryPageId = pageOutput.split(/\r?\n/).pop();
    check('public enquiry page is published', /^\d+$/.test(enquiryPageId), `page=${enquiryPageId}`);
    await page.goto(`${baseUrl}/?page_id=${encodeURIComponent(enquiryPageId)}`, { waitUntil: 'domcontentloaded' });
    const enquiryForm = page.locator('form.tzsem-public-enquiry');
    await enquiryForm.waitFor({ state: 'visible', timeout: 30000 });
    await enquiryForm.locator('[name="name"]').fill('Free browser enquiry');
    await enquiryForm.locator('[name="email"]').fill(enquiryEmail);
    await enquiryForm.locator('[name="enquiry"]').fill(enquiryMarker);
    await enquiryForm.locator('[name="privacy_consent"]').check();
    const enquiryResponse = page.waitForResponse(response =>
      response.request().method() === 'POST' && new URL(response.url()).pathname.endsWith('/wp-admin/admin-post.php'),
    { timeout: 30000 });
    await enquiryForm.getByRole('button', { name: 'Send enquiry' }).click();
    const received = await enquiryResponse;
    check('public enquiry submits successfully in the browser', [200, 201, 202, 204, 301, 302, 303].includes(received.status()), `HTTP ${received.status()}`);
    await page.getByRole('status').filter({ hasText: 'Your enquiry has been received' }).waitFor({ timeout: 30000 });
    const enquiryCode = `$email='${enquiryEmail}'; global $wpdb; $company=(int)TZSEM_Scoped_Store::company_id(); $table=$wpdb->prefix.TZSEM_Tables::ENQUIRIES; $row=$wpdb->get_row($wpdb->prepare('SELECT id,privacy_consent_utc FROM %i WHERE company_id=%d AND email=%s ORDER BY id DESC LIMIT 1',$table,$company,$email),ARRAY_A); echo wp_json_encode($row);`;
    const enquiryRow = JSON.parse(wp(['eval', enquiryCode, '--user=1']).split(/\r?\n/).pop());
    check('enquiry and consent receipt are stored locally', Boolean(enquiryRow?.id && enquiryRow?.privacy_consent_utc), `enquiry_id=${enquiryRow?.id || 'missing'}`);

    // Customer reschedule: preview, confirm, read the saved local time, then remove the fixture.
    const rescheduleOutput = wp(['eval-file', path.join(runtimeDir, 'customer-reschedule-state.php'), '--user=1'], { TZSEM_RS_MODE: 'setup' });
    const reschedule = values(rescheduleOutput, 'TZSEM_RS_');
    rescheduleId = reschedule.ID;
    check('customer reschedule fixture exists', Boolean(reschedule.ID && reschedule.TOKEN && reschedule.NEWDATE),
      `booking=${reschedule.ID || 'missing'} date=${reschedule.NEWDATE || 'missing'}`);
    const rescheduleUrl = new URL('/wp-admin/admin-post.php', baseUrl);
    for (const [key, value] of Object.entries({
      action: 'tzsem_customer_reschedule', booking_id: reschedule.ID, form_id: reschedule.FORM,
      version: reschedule.VERSION, issued: reschedule.ISSUED, expires: reschedule.EXPIRES, token: reschedule.TOKEN,
    })) rescheduleUrl.searchParams.set(key, value);
    await page.goto(rescheduleUrl.toString(), { waitUntil: 'domcontentloaded' });
    await page.getByLabel('New appointment date').fill(reschedule.NEWDATE);
    await page.getByLabel('New start time').fill(reschedule.NEWSTART);
    await page.getByRole('button', { name: 'Preview appointment change' }).click();
    await page.getByRole('button', { name: 'Confirm appointment change' }).waitFor({ timeout: 30000 });
    const rescheduleResponse = page.waitForResponse(response =>
      response.request().method() === 'POST' && response.url().includes('admin-post.php'), { timeout: 30000 });
    await page.getByRole('button', { name: 'Confirm appointment change' }).click();
    const moved = await rescheduleResponse;
    check('customer confirms reschedule in the browser', moved.status() === 303 || moved.ok(), `HTTP ${moved.status()}`);
    await page.getByText(/This appointment change is already saved/i).waitFor({ timeout: 30000 });
    const stateOutput = wp(['eval-file', path.join(runtimeDir, 'customer-reschedule-state.php'), '--user=1'], {
      TZSEM_RS_MODE: 'state', TZSEM_RS_ID: reschedule.ID,
    });
    const state = values(stateOutput, 'TZSEM_RS_');
    check('reschedule is stored locally with one receipt', state.APP_DATE === reschedule.NEWDATE && state.APP_SLOT === `${reschedule.NEWSTART}/12:00` && state.RECEIPT === '1',
      `date=${state.APP_DATE || 'missing'} slot=${state.APP_SLOT || 'missing'} receipt=${state.RECEIPT || 'missing'}`);
    check('browser requested no external resources', externalBrowserRequests.size === 0,
      [...externalBrowserRequests].join(', '));

    process.stdout.write(`CANDIDATE_ZIP_SHA=${process.env.CANDIDATE_ZIP_SHA}\n`);
  } finally {
    if (rescheduleId) {
      try { wp(['eval-file', path.join(runtimeDir, 'customer-reschedule-state.php'), '--user=1'], { TZSEM_RS_MODE: 'restore', TZSEM_RS_ID: rescheduleId }); } catch (error) { process.stderr.write(`reschedule cleanup: ${error.message}\n`); }
    }
    if (bookingPageId) {
      try { wp(['eval-file', path.join(runtimeDir, 'oversell-state.php'), '--user=1'], { TZSEM_OS_MODE: 'restore' }); } catch (error) { process.stderr.write(`booking cleanup: ${error.message}\n`); }
    }
    if (enquiryPageId) {
      const cleanup = `$email='${enquiryEmail}'; global $wpdb; $company=(int)TZSEM_Scoped_Store::company_id(); $wpdb->delete($wpdb->prefix.TZSEM_Tables::ENQUIRIES,array('company_id'=>$company,'email'=>$email),array('%d','%s'));`;
      try { wp(['eval', cleanup, '--user=1']); wp(['post', 'delete', enquiryPageId, '--force']); } catch (error) { process.stderr.write(`enquiry cleanup: ${error.message}\n`); }
    }
    await browser.close();
  }
}

if (require.main === module) main().catch(error => {
  process.stderr.write(`FAIL [${stage}] ${error.stack || error.message}\n`);
  process.exitCode = 1;
});

module.exports = { activateDatepickerDay };
