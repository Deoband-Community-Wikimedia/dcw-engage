// Browser check for the validation summary in assets/js/a11y.js. Runs in CI (verify.yml); to run it by hand:
//
//     npm install --no-save jsdom && node tests/js/a11y_validation_test.js
//
// Exits with status 1 if any check fails.
const {JSDOM}=require('jsdom');const fs=require('fs');
const js=fs.readFileSync(require('path').join(__dirname,'../../assets/js/a11y.js'),'utf8');
const html=`<body><form id="f" action="/x"><div class="error-summary" data-server>Server summary</div><div class="field"><label for="a">Event name <span class="req-star">*</span></label><input id="a" name="a" required></div>
<div class="field"><label for="p">Phone</label><input id="p" name="p" type="tel" required pattern="[0-9]{10}" title="10 digits"></div>
<div class="field"><span class="lbl" id="g">Pick one *</span><div role="radiogroup" aria-labelledby="g"><input type="radio" name="r" value="1" required><input type="radio" name="r" value="2"></div></div>
<div class="field"><label for="srv">Server</label><input id="srv" name="srv"><span class="field-error">Server says no</span></div>
<div class="field"><label for="old">Old</label><input id="old" name="old"><span class="error-text">Old style error</span></div>
<button id="go">Send</button></form></body>`;
const dom=new JSDOM(html,{runScripts:'outside-only',pretendToBeVisual:true});
const w=dom.window;
// jsdom has no CSS.escape (browsers do); the ids in this page only need this much.
w.CSS={escape:s=>String(s).replace(/[^\w-]/g,'\\$&')};
w.eval(js);
const d=w.document,f=d.getElementById('f');
const wait=()=>new Promise(r=>setTimeout(r,20));
(async()=>{
 let ok=0,bad=0;const T=(n,c)=>{c?ok++:(bad++,console.log('FAIL',n))};
 T('server field aria-invalid at load',d.getElementById('srv').getAttribute('aria-invalid')==='true');
 T('error-text field marked invalid',d.getElementById('old').getAttribute('aria-invalid')==='true'&&d.getElementById('old').hasAttribute('aria-describedby'));
 let submitted=false;f.addEventListener('submit',e=>{submitted=true;e.preventDefault()});
 d.getElementById('go').click();await wait();
 T('blocked',!submitted);
 const sum=d.querySelector('.error-summary');
 T('summary exists',!!sum);
 T('server summary replaced',!d.querySelector('.error-summary[data-server]'));
 T('summary first child',f.firstElementChild===sum);
 T('3 links',sum&&sum.querySelectorAll('a').length===3);
 T('title plural',/3 problems/.test(sum.textContent));
 T('label star stripped',/^Event name: /.test(sum.querySelector('a').textContent));
 T('group label used',[...sum.querySelectorAll('a')].some(a=>/^Pick one: /.test(a.textContent)));
 T('focus on summary',d.activeElement===sum);
 T('aria-invalid a',d.getElementById('a').getAttribute('aria-invalid')==='true');
 T('describedby a',d.getElementById('a').getAttribute('aria-describedby')==='a-error');
 T('inline note text',d.getElementById('a-error').textContent.length>0);
  // fix field a
 const a=d.getElementById('a');a.value='Meetup';a.dispatchEvent(new w.Event('input',{bubbles:true}));
 T('a cleared',!a.hasAttribute('aria-invalid')&&!d.getElementById('a-error')&&!a.hasAttribute('aria-describedby'));
 T('2 links left',d.querySelectorAll('.error-summary a').length===2);
 // click summary link focuses
 d.querySelector('.error-summary a').click();T('link focuses field',d.activeElement===d.getElementById('p'));
 // fix phone and radio
 const p=d.getElementById('p');p.value='9876543210';p.dispatchEvent(new w.Event('input',{bubbles:true}));
 const r=d.querySelector('input[type=radio]');r.checked=true;r.dispatchEvent(new w.Event('change',{bubbles:true}));
 T('summary gone',!d.querySelector('.error-summary'));
 T('server error untouched',d.querySelector('.field-error:not([data-a11y])')&&d.getElementById('srv').getAttribute('aria-invalid')==='true');
 // resubmit valid
 d.getElementById('go').click();await wait();T('submits when valid',submitted);
 // second failed attempt does not duplicate
 a.value='';submitted=false;d.getElementById('go').click();await wait();d.getElementById('go').click();await wait();
 T('single summary after 2 attempts',d.querySelectorAll('.error-summary').length===1);
 T('single note',d.querySelectorAll('#a-error').length===1);
 console.log(bad===0?'OK: '+ok+' checks passed':bad+' of '+(ok+bad)+' checks FAILED');process.exit(bad===0?0:1);
})();
