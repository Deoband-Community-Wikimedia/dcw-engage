// Browser check for the formatting buttons on /admin/email-member (the inline script in views/admin/email_member.php).
// Not part of CI (the project has no Node tooling); run it by hand after changing that script:
//
//     npm install --no-save jsdom && node tests/js/email_toolbar_test.js
//
// Exits with status 1 if any check fails.
const {JSDOM}=require('jsdom');const fs=require('fs');
const src=fs.readFileSync(require('path').join(__dirname,'../../views/admin/email_member.php'),'utf8');
const js=src.match(/<script>\s*\/\/ Formatting buttons[\s\S]*?<\/script>/i)[0].replace(/<\/?script>/gi,'');
const html=`<div id="em-toolbar" hidden><button type="button" data-em="bold">B</button><button type="button" data-em="italic">I</button><button type="button" data-em="bullets">b</button><button type="button" data-em="numbers">n</button><button type="button" data-em="link">l</button></div><textarea id="em-message" maxlength="60"></textarea>`;
const w=new JSDOM(html,{runScripts:'outside-only'}).window;w.eval(js);
const d=w.document,box=d.getElementById('em-message'),bar=d.getElementById('em-toolbar');
let ok=0,bad=0;const T=(n,c,extra)=>{c?ok++:(bad++,console.log('FAIL',n,JSON.stringify(extra)))};
const click=a=>d.querySelector(`[data-em=${a}]`).click();
const set=(v,a,b)=>{box.value=v;box.setSelectionRange(a,b)};
T('toolbar shown',bar.hidden===false);
set('hello world',0,5);click('bold');T('bold wraps selection',box.value==='**hello** world',box.value);
T('selection kept on word',box.value.slice(box.selectionStart,box.selectionEnd)==='hello');
set('',0,0);click('italic');T('italic sample',box.value==='*italic text*',box.value);
set('a\nb\nc',0,5);click('bullets');T('bullets',box.value==='- a\n- b\n- c',box.value);
click('bullets');T('bullets toggle off',box.value==='a\nb\nc',box.value);
set('a\n\nb',0,4);click('numbers');T('numbers skip blank',box.value==='1. a\n\n2. b',box.value);
set('- a\n- b',0,7);click('numbers');T('bullets to numbers',box.value==='1. a\n2. b',box.value);
set('see docs',4,8);click('link');T('link wraps selection',box.value==='see [docs](https://)',box.value);
T('url part selected',box.value.slice(box.selectionStart,box.selectionEnd)==='https://',box.value.slice(box.selectionStart,box.selectionEnd));
set('x',0,0);click('link');T('link sample',box.value==='[link text](https://)x',box.value);
set('y'.repeat(58),0,0);click('bold');T('limit respected',box.value.length===58,box.value.length);
let n=0;box.addEventListener('input',()=>n++);set('q',0,1);click('bold');T('input event fired',n===1,n);
console.log(bad===0?'OK: '+ok+' checks passed':bad+' of '+(ok+bad)+' checks FAILED');process.exit(bad===0?0:1);
