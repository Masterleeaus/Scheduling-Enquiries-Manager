'use strict';
const {readFileSync}=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
const assert=require('node:assert/strict');
const test=require('node:test');
const source=readFileSync(path.join(__dirname,'../../titan-zero-scheduling-enquiries-manager/js/tzsem-form-json.js'),'utf8');
function evaluate(body){const context=vm.createContext({jQuery:{},assert});vm.runInContext(source,context);vm.runInContext(body,context);}
test('field and form configuration defaults, own edits and nested data survive',()=>evaluate(`
 const field=Object.create({ftype:'fapp',title:'Appointment',required:true,working_dates:[true,false], services:[{name:'Clean',price:24.99,capacity:1,duration:60}],allOH:[{name:'Default',openhours:[{d:'2026-12-27',h1:8,m1:0}]}],edit:function(){}});
 field.title='Clean "quote" \\n \\u2028 \\u0000 🧽';field.minDate='+1m +7d';field.invalidDates='12/20/2014-12/28/2014';field.fBuild={save:function(){}};field.tmpinvalidDates=[new Date('2026-12-25T00:00:00Z')];
 const form=Object.create({title:'Form',formlayout:'top_aligned',autocomplete:true});form.description='Description';
 const result=JSON.parse(jQuery.stringifyXX([field,form]));
 assert.equal(result[0].title,field.title); assert.equal(result[0].ftype,'fapp');assert.equal(result[0].required,true);
 assert.equal(result[0].working_dates[1],false);assert.equal(result[0].services[0].duration,60);assert.equal(result[0].allOH[0].openhours[0].d,'2026-12-27');
 assert.equal(result[0].minDate,field.minDate);assert.equal(result[0].invalidDates,field.invalidDates);assert.equal(JSON.stringify(result[0].tmpinvalidDates),'[{}]');
 assert.equal(JSON.stringify(result[0].fBuild),'{}');assert.equal('edit' in result[0],false);assert.equal(result[1].formlayout,'top_aligned');assert.equal(result[1].description,'Description');
`));
test('serialization never executes accessors, unsafe keys, cycles or nonfinite data',()=>evaluate(`
 let calls=0;const a={};Object.defineProperty(a,'danger',{enumerable:true,get(){calls++;return 1}});
 assert.throws(()=>jQuery.stringifyXX(a),/Invalid form property/);assert.equal(calls,0);
 const polluted=JSON.parse('{"__proto__":{"bad":true}}');assert.throws(()=>jQuery.stringifyXX(polluted),/Invalid form key/);assert.equal({}.bad,undefined);
 Object.prototype.inheritedPollution='bad';Array.prototype.toJSON=function(){calls++;return ['bad'];};
 try{assert.equal(jQuery.stringifyXX([{value:1}]),'[{"value":1}]');assert.equal(calls,0);}finally{delete Object.prototype.inheritedPollution;delete Array.prototype.toJSON;}
 const cycle={};cycle.self=cycle;assert.throws(()=>jQuery.stringifyXX(cycle),/Invalid form data/);assert.throws(()=>jQuery.stringifyXX({number:Infinity}),/Invalid form data/);
 assert.throws(()=>jQuery.stringifyXX([,1]),/Invalid form array/);
`));
