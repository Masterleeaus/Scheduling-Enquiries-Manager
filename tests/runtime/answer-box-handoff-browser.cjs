#!/usr/bin/env node
'use strict';
// Run only against a disposable loopback WordPress site with managed pages and approved fixture answer.
const assert = require('node:assert/strict');
let chromium;
try { ({chromium} = require('playwright')); } catch { ({chromium} = require('playwright-core')); }
async function main() {
  const base = new URL(process.env.WP_URL);
  const answer = new URL(process.env.TZSEM_ANSWER_PAGE);
  const booking = new URL(process.env.TZSEM_BOOKING_PAGE);
  const enquiry = new URL(process.env.TZSEM_ENQUIRY_PAGE);
  assert(['127.0.0.1','localhost'].includes(base.hostname));
  for (const url of [answer,booking,enquiry]) assert.equal(url.origin,base.origin);
  const offline = process.env.TZSEM_OFFLINE_BROWSER === '1';
  const browser = await chromium.launch({headless:true,
    ...(process.env.CHROMIUM_BIN ? {executablePath:process.env.CHROMIUM_BIN} : {}),
    args:['--no-sandbox',...(offline?['--disable-background-networking','--disable-component-update','--disable-sync','--no-first-run']:[])]});

  try {
    const ctx=await browser.newContext({javaScriptEnabled:false,viewport:{width:320,height:900}});
    const blocked=[];
    if (offline) {
      // The full fixture enforces OS-level loopback-only egress, so observe rather than intercept.
      ctx.on('request',request=>{const url=new URL(request.url());if (['http:','https:'].includes(url.protocol) && url.origin!==base.origin) blocked.push(url.origin);});
    } else {
      await ctx.route('**/*',route=>{
        const url=new URL(route.request().url());
        if(url.origin===base.origin || url.protocol==='data:') return route.continue();
        blocked.push(url.origin);return route.abort();
      });
    }
    const page=await ctx.newPage();
    await page.goto(answer.href);
    const widget=page.locator('.tzsem-ai-box');
    await widget.waitFor();
    const input=widget.getByRole('searchbox',{name:'Your question'});
    await input.focus();
    await page.keyboard.type('What are the fixture opening hours?');
    await page.keyboard.press('Tab');
    assert.equal(await page.locator(':focus').textContent(),'Get answer');
    await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);
    assert.equal(await widget.locator('[role=status]').textContent(),'Synthetic opening hours: Monday to Friday, 9am to 5pm.');
    assert.equal(new URL(page.url()).searchParams.get('page_id'),answer.searchParams.get('page_id'));
    console.log('PASS no-JavaScript keyboard question submits on same local page and shows approved answer');
    for(const width of [320,375,768]) {
      await page.setViewportSize({width,height:900});
      const overflow=await widget.evaluate(root=>{
        const rect=root.getBoundingClientRect(), limit=document.documentElement.clientWidth;
        return rect.left< -2 || rect.right>limit+2 || root.scrollWidth>root.clientWidth+2;
      });
      assert.equal(overflow,false,'widget overflow at '+width);
    }
    console.log('PASS mobile and tablet width without widget overflow');
    await input.fill('Can I get a quote and a slot today?');
    await input.focus();
    await page.keyboard.press('Tab');
    await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);
    assert.match(await widget.locator('[role=status]').textContent(),/do not have an approved answer.*talk to a person/i);
    assert.equal(await widget.getByRole('link',{name:'Book an appointment'}).getAttribute('href'),booking.href);
    assert.equal(await widget.getByRole('link',{name:'Talk to a person'}).getAttribute('href'),enquiry.href);
    console.log('PASS uncertain/sensitive question refuses and shows local booking and enquiry handoffs');
    await widget.getByRole('link',{name:'Book an appointment'}).focus();
    await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);
    assert.equal(page.url(),booking.href);
    console.log('PASS keyboard booking link lands on actual tracked local page');
    await page.goto(answer.href);
    await widget.getByRole('link',{name:'Talk to a person'}).focus();
    await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);
    assert.equal(page.url(),enquiry.href);
    console.log('PASS keyboard enquiry link lands on actual tracked local page');
    assert.deepEqual(blocked,[],'unexpected external browser network attempt');
    console.log(offline?'PASS Answer Box made zero external browser requests (observed, not blocked)':'PASS zero external browser requests (all non-loopback destinations blocked)');
    await ctx.close();
  } finally {await browser.close();}
}
main().catch(error=>{console.error(error);process.exitCode=1;});
