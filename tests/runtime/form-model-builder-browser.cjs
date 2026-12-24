const fs=require('node:fs'),path=require('node:path'),os=require('node:os'),{spawn,spawnSync}=require('node:child_process');
const root=fs.mkdtempSync(path.join(os.tmpdir(),'tzsem-form-builder-'));
const plug=path.resolve(__dirname,'../../titan-zero-scheduling-enquiries-manager');
const php=spawnSync(process.env.TZSEM_PHP_BINARY||'php',['-r','define("ABSPATH", "/"); require "tzsemform-loader-admin.php";'],{cwd:path.join(plug,'js'),encoding:'utf8',maxBuffer:32*1024*1024});
if(php.status!==0||php.error)throw Error('Dynamic PHP loader failed');
fs.writeFileSync(path.join(root,'dynamic-admin.local.js'),php.stdout);
const jquery=process.env.TZSEM_JQUERY_JS||'/usr/share/javascript/jquery/jquery.js';
const jqueryUi=process.env.TZSEM_JQUERY_UI_JS||'/usr/share/javascript/jquery-ui/jquery-ui.js';
const base=JSON.parse(fs.readFileSync(path.join(plug,'titan-zero-scheduling-enquiries-manager.php'),'utf8').match(/define\('TZSEM_BOOK_DEFAULT_form_structure', '([^']+)'\);/)[1]);
base[0][0].services=[{name:'Fixture Cleaning',price:24.99,capacity:1,duration:60,pb:0,pa:0,ohindex:0}];
const esc=x=>x.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
const markup='<form name="tzsemformconf"><input id="form_structure" name="form_structure" type="hidden" value="'+esc(JSON.stringify(base))+'"><input id="form_structure_crc"><input id="fp_from_email" value="fixture@example.test"><div id="tz_sem_email_warning"></div><input id="templates" value="{}"><select id="cu_user_email_field" def="email"></select><select name="paypal_recurrent_field" def=""></select><div id="tabs"><ul><li><a href="#tzsemtabs-1">Add</a></li><li><a href="#tzsemtabs-2">Field</a></li><li><a href="#tzsemtabs-3">Form</a></li></ul><div id="tzsemtabs-1"></div><div id="tzsemtabs-2"></div><div id="tzsemtabs-3"></div></div><div id="tzsemform"><div id="formheader"></div><div id="fieldlist"></div></div><div class="form-builder-error-messages"></div><button type="submit">Save</button></form><pre id="result">PENDING</pre>';
const check=`
jQuery(function(){
 try{
  const f=window.cff_form; if(!f||!f.fBuild)throw Error('builder not mounted');
  const b=f.fBuild, items=b.getItems();
  const require=(v,msg)=>{if(!v)throw Error(msg)};
  require(items.length===4,'default items');
  b.addItem('ftext');b.addItem('femail');b.addItem('facceptance');
  require(b.getItems().length===7,'add fields');
  const field=b.getItems().find(x=>x.ftype==='ftext'&&x.name.startsWith('fieldname')&&x.name!=='name');
  require(field,'fresh field');
  field.title='Cleaning "Unicode" '+String.fromCodePoint(0x1F9FD)+' '+String.fromCharCode(0x2028,10,0);
  field.required=true;
  jQuery.tzsemform.duplicateItem(b.getItems().indexOf(field));
  require(b.getItems().length===8,'duplicate');
  require(b.saveData('form_structure')===true,'save');
  const stored=document.getElementById('form_structure').value;const model=JSON.parse(stored);
  require(model[0].length===8 && model[1].length===1,'shape');
  const app=model[0].find(x=>x.ftype==='fapp');
  require(app.services[0].name==='Fixture Cleaning'&&app.services[0].duration===60&&app.allOH[0].openhours[0].h1===8&&app.working_dates.length===7,'booking defaults');
  const pair=model[0].filter(x=>x.title===field.title);
  require(pair.length===2&&pair.every(x=>x.required&&x.ftype==='ftext'&&x.size==='medium'),'inherited defaults Unicode duplicate');
  require(Number(document.getElementById('form_structure_crc').value)===stored.length,'CRC');
  b.loadData('form_structure','templates');require(b.getItems().length===8,'reload');
  require(b.saveData('form_structure')===true,'reload save');
  const current=document.getElementById('form_structure').value;
  let invoked=0;Object.defineProperty(b.getItems()[0],'invalidAccessor',{enumerable:true,configurable:true,get(){invoked++;return 1}});
  const event=new Event('submit',{cancelable:true,bubbles:true});document.forms[0].dispatchEvent(event);
  require(event.defaultPrevented&&invoked===0&&document.getElementById('form_structure').value===current,'failure prevented/no mutation');
  delete b.getItems()[0].invalidAccessor;require(b.saveData('form_structure')===true,'recovered save');
  document.getElementById('result').textContent='BUILDER_PASS 8 fields, duplicate, save/reload, booking shape, rejected accessor';console.log('BUILDER_PASS');
 }catch(e){document.getElementById('result').textContent='BUILDER_FAIL '+e.stack;console.log('BUILDER_FAIL:'+e.stack)}
});
`;
(async()=>{for(const mode of ['static','dynamic']){
 const scripts=[jquery,jqueryUi];
 if(mode==='static')scripts.push(path.join(plug,'js/tzsem-form-json.js'),path.join(plug,'js/tzsemform-admin.js'));
 else scripts.push(path.join(root,'dynamic-admin.local.js'));
 scripts.push(path.join(plug,'js/inline/admina-admin-int.js'));
 const html='<!doctype html><meta charset="utf-8">'+markup+'<script>window.addEventListener("error",e=>{document.getElementById("result").textContent="EARLY_FAIL "+e.message});window.tzsemAdminIntData={builderUrl:"",captchaUrl:""};</script>'+scripts.map(s=>'<script src="file://'+s+'"></script>').join('')+'<script>'+check+'</script>';
 const file=path.join(root,'builder-'+mode+'.local.html');fs.writeFileSync(file,html);
 // The hosted gate uses the already installed Playwright Chromium. Fail closed
 // on attempted network requests; all fixture assets are local file URLs.
 if(process.env.TZSEM_BROWSER_STRICT==='1'){
  const {chromium}=require('playwright');
  const browser=await chromium.launch({executablePath:process.env.CHROMIUM_BIN||undefined,headless:true,args:['--disable-background-networking','--disable-default-apps','--disable-sync','--host-resolver-rules=MAP * ~NOTFOUND']});
  try{
   const context=await browser.newContext({offline:true,serviceWorkers:'block'});
   let networkAttempts=0;const errors=[];
   await context.route(/^https?:\/\//,async route=>{networkAttempts++;await route.abort();});
   await context.routeWebSocket(/^wss?:\/\//,socket=>{networkAttempts++;socket.close();});
   const page=await context.newPage();
   page.on('pageerror',error=>errors.push(error.stack||error.message));
   await page.goto(require('node:url').pathToFileURL(file).href,{waitUntil:'load'});
   await page.waitForFunction(()=>document.getElementById('result')?.textContent!=='PENDING',{},{timeout:15000});
   const verdict=await page.locator('#result').textContent();
   // Check pending task queue after the synchronous save/reload fixture.
   await page.waitForTimeout(200);
   if(!verdict.startsWith('BUILDER_PASS')||networkAttempts||errors.length)throw Error(mode+' '+verdict+'; network attempts='+networkAttempts+'; JS errors='+errors.join('; '));
   console.log(mode,'BUILDER_PASS; zero network attempts and JS errors');
  }finally{await browser.close();}
  continue;
 }
 const verdict=await new Promise(resolve=>{
  const browser=spawn(process.env.CHROMIUM_BIN||'chromium',['--headless','--no-sandbox','--disable-gpu','--disable-background-networking','--disable-default-apps','--disable-sync','--no-first-run','--host-resolver-rules=MAP * ~NOTFOUND','--enable-logging=stderr','--user-data-dir='+path.join(root,'profile-'+mode),'file://'+file],{stdio:['ignore','ignore','pipe']});
  let output='';let done=false;const finish=v=>{if(done)return;done=true;clearTimeout(timer);browser.kill();resolve(v)};
  const timer=setTimeout(()=>finish('NO_RESULT '+output.slice(-2500)),15000);
  browser.stderr.on('data',b=>{output+=b.toString();const m=output.match(/"(BUILDER_(?:PASS|FAIL:[^"]+))", source:/);if(m)finish(m[1]);});
  browser.on('error',e=>finish('ERROR '+e));browser.on('exit',code=>finish('EXIT '+code+' '+output.slice(-2500)));
 });
 console.log(mode,verdict);if(verdict!=='BUILDER_PASS')process.exitCode=1;
}})().finally(()=>fs.rmSync(root,{recursive:true,force:true}));
