#!/usr/bin/env node
'use strict';
const assert=require('node:assert/strict');
let chromium; try{({chromium}=require('playwright'));}catch{({chromium}=require('playwright-core'));}
(async()=>{
 const base=new URL(process.env.WP_URL);
 assert(['127.0.0.1','localhost'].includes(base.hostname));
 const offline=process.env.TZSEM_OFFLINE_BROWSER==='1';
 const browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_BIN,args:['--no-sandbox',...(offline?['--disable-background-networking','--disable-component-update','--disable-sync','--no-first-run']:[])]});
 try{
  const ctx=await browser.newContext({javaScriptEnabled:false,viewport:{width:1024,height:900}});
  const blocked=[];
  if(offline){
   ctx.on('request',r=>{const url=new URL(r.url());if(['http:','https:'].includes(url.protocol)&&url.origin!==base.origin)blocked.push(url.origin);});
  }else{
   await ctx.route('**/*',r=>{const url=new URL(r.request().url());if(url.origin===base.origin||url.protocol==='data:')return r.continue();blocked.push(url.origin);return r.abort();});
  }
  const page=await ctx.newPage();
  const landing=base.origin+'/wp-admin/admin.php?page=tzsem-get-started';
  await page.goto(base.origin+'/wp-login.php'+(offline?'?redirect_to='+encodeURIComponent(landing):''));
  await page.locator('#user_login').fill(process.env.TZSEM_SETUP_ADMIN);
  await page.locator('#user_pass').fill(process.env.TZSEM_SETUP_PASS);
  await Promise.all([page.waitForURL('**/wp-admin/**'),page.locator('#wp-submit').click()]);
  if(offline){const actual=new URL(page.url()),expected=new URL(landing);assert.equal(actual.origin,expected.origin);assert.equal(actual.pathname,expected.pathname);assert.equal(actual.search,expected.search);}
  await page.goto(landing);
  const wrap=page.locator('.wrap').filter({has:page.getByRole('heading',{name:'Get started',exact:true})});
  await wrap.waitFor();
  const exactText=text=>wrap.getByText(text,{exact:true});
  const hasLink=async()=>await wrap.locator('a[href*="page=tzsem-agent-receipts"]').count()>0;
  const navigate=async button=>{await button.focus();await Promise.all([page.waitForNavigation(),page.keyboard.press('Enter')]);};
  const checkByKeyboard=async box=>{await box.focus();if(!await box.isChecked())await page.keyboard.press('Space');assert.equal(await box.isChecked(),true);};
  assert.equal(await exactText('Progress records are off. Nothing is recorded.').count(),1);
  assert.equal(await hasLink(),false);
  assert.equal(await wrap.getByText('Setup measures for this site',{exact:true}).count(),0);
  console.log('PASS fresh no-JS owner sees progress and discovery off and no hosted discovery link');
  const manual=wrap.locator('form:has(input[name=action][value=tzsem_setup_manual])');
  await checkByKeyboard(manual.locator('input[value=hours]'));
  await navigate(manual.getByRole('button',{name:'Save',exact:true}));
  await navigate(wrap.getByRole('button',{name:'Turn progress records on',exact:true}));
  await exactText('Progress records are on.').waitFor();
  await wrap.getByRole('heading',{name:'Setup measures for this site'}).waitFor();
  await page.reload();
  await exactText('Progress records are on.').waitFor();
  assert.equal(await wrap.getByRole('heading',{name:'Setup measures for this site'}).count(),1);
  console.log('PASS real nonce POST + redirect/reload persists explicit progress consent and local measures');
  await navigate(wrap.getByRole('button',{name:'Show links to optional services',exact:true}));
  await exactText('Links to optional services are on for this site.').waitFor();
  await page.reload();
  await exactText('Links to optional services are on for this site.').waitFor();
  assert.equal(await hasLink(),true,'fresh fixture has local calendar so owner opted-in discovery should show link');
  console.log('PASS actual discovery POST + redirect/reload persists owner opt-in and local contextual link');
  await navigate(wrap.getByRole('button',{name:'Hide links to optional services',exact:true}));
  assert.equal(await hasLink(),false);
  await navigate(wrap.getByRole('button',{name:'Turn progress records off',exact:true}));
  await exactText('Progress records are off. Nothing is recorded.').waitFor();
  assert.equal(await wrap.getByRole('heading',{name:'Setup measures for this site'}).count(),0);
  await checkByKeyboard(manual.locator('input[value=reminders]'));
  await navigate(manual.getByRole('button',{name:'Save',exact:true}));
  await exactText('Progress records are off. Nothing is recorded.').waitFor();
  assert.equal(await wrap.getByRole('button',{name:'Clear the records',exact:true}).count(),1,'old progress preserved until explicit clear');
  console.log('PASS owner opt-out persists and hides measures/discovery; old record remains for deliberate clear');
  await navigate(wrap.getByRole('button',{name:'Clear the records',exact:true}));
  await exactText('Progress recording is off and the saved records are cleared.').waitFor();
  await page.reload();
  await exactText('Progress records are off. Nothing is recorded.').waitFor();
  assert.equal(await wrap.getByRole('button',{name:'Clear the records',exact:true}).count(),0);
  assert.equal(await wrap.getByRole('heading',{name:'Setup measures for this site'}).count(),0);
  assert.equal(await manual.locator('input[value=hours]').isChecked(),true);
  console.log('PASS clear while off stays empty after redirect/reload and retains actual manual checklist');
  await navigate(wrap.getByRole('button',{name:'Turn progress records on',exact:true}));
  await wrap.getByRole('heading',{name:'Setup measures for this site'}).waitFor();
  await navigate(wrap.getByRole('button',{name:'Turn progress records off and clear the records',exact:true}));
  await exactText('Progress recording is off and the saved records are cleared.').waitFor();
  await page.reload();
  await page.goto(base.origin+'/wp-admin/admin.php?page=tzsem-get-started');
  await exactText('Progress records are off. Nothing is recorded.').waitFor();
  assert.equal(await wrap.getByRole('heading',{name:'Setup measures for this site'}).count(),0);
  assert.equal(await wrap.getByRole('button',{name:'Clear the records',exact:true}).count(),0);
  assert.equal(await manual.locator('input[value=hours]').isChecked(),true);
  console.log('PASS clear while on expressly stops recording and history stays empty on new GET, no JavaScript');
  if(offline){assert.equal(blocked.length,0,'no external browser requests');console.log('PASS setup opt-in browser made zero external requests (observed, not blocked)');}
  else{console.log('PASS all non-loopback browser attempts blocked; distinct origins '+new Set(blocked).size);}
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
