// Browser checks for assets/js/email-bulk.js (the "Choose recipients" list on /admin/email-bulk).
// Not part of CI; run by hand after changing that script:
//
//     npm install --no-save jsdom && node tests/js/email_bulk_test.js
const {JSDOM} = require('jsdom');
const fs = require('fs');
const path = require('path');
const js = fs.readFileSync(path.join(__dirname, '../../assets/js/email-bulk.js'), 'utf8');
const page = fs.readFileSync(path.join(__dirname, '../../views/admin/email_bulk.php'), 'utf8');

let ok = 0, bad = 0;
const T = (n, c, x) => { c ? ok++ : (bad++, console.log('FAIL', n, x === undefined ? '' : JSON.stringify(x))); };

const rows = [['Asha Verma', 'A00000001'], ['Bilal Khan', 'A00000002'], ['Chitra Rao', 'A00000003'], ['Asha Nair', 'A00000009']]
    .map(([n, id], i) => `<tr data-search="${(n + ' ' + id).toLowerCase()}"><td><input type="checkbox" name="pick[]" id="pk-${i}" value="${id}" checked></td><td>${n}</td><td>${id}</td></tr>`).join('');
const HTML = `<form><div id="eb-tools" hidden><input type="search" id="eb-filter"><button type="button" id="eb-all"></button><button type="button" id="eb-none"></button></div>
<p id="eb-count">4 of 4 selected</p><div class="eb-list"><table><tbody>${rows}</tbody></table></div></form>`;

function load() { const w = new JSDOM(HTML, {runScripts: 'outside-only'}).window; w.eval(js); return w; }
const checked = w => [...w.document.querySelectorAll('input[name="pick[]"]')].filter(b => b.checked).map(b => b.value);
const shown = w => [...w.document.querySelectorAll('tbody tr')].filter(r => !r.hidden).length;
const typeFilter = (w, v) => { const f = w.document.getElementById('eb-filter'); f.value = v; f.dispatchEvent(new w.Event('input')); };

{
    const w = load(), d = w.document;
    T('tools shown once the script runs', d.getElementById('eb-tools').hidden === false);
    T('count starts right', d.getElementById('eb-count').textContent === '4 of 4 selected');
    d.getElementById('pk-1').click();
    T('unticking updates the count', d.getElementById('eb-count').textContent === '3 of 4 selected', d.getElementById('eb-count').textContent);
    d.getElementById('eb-none').click();
    T('clear all shown clears everyone when nothing is filtered', checked(w).length === 0 && d.getElementById('eb-count').textContent === '0 of 4 selected');
    d.getElementById('eb-all').click();
    T('select all shown ticks everyone', checked(w).length === 4);
}
{
    const w = load(), d = w.document;
    typeFilter(w, 'asha');
    T('filter hides non-matching rows', shown(w) === 2, shown(w));
    typeFilter(w, 'A00000002');
    T('filter matches a Member ID', shown(w) === 1);
    typeFilter(w, '  BILAL ');
    T('filter ignores case and outer spaces', shown(w) === 1);
    typeFilter(w, 'asha');
    d.getElementById('eb-none').click();
    T('clear all shown only clears the filtered rows', JSON.stringify(checked(w)) === JSON.stringify(['A00000002', 'A00000003']), checked(w));
    T('the count covers everyone, not just the shown rows', d.getElementById('eb-count').textContent === '2 of 4 selected', d.getElementById('eb-count').textContent);
    typeFilter(w, '');
    T('an empty filter shows everyone again', shown(w) === 4);
    typeFilter(w, 'zzz');
    d.getElementById('eb-all').click();
    T('select all shown with no matches changes nothing', checked(w).length === 2);
    typeFilter(w, 'asha');
    d.getElementById('eb-all').click();
    T('select all shown ticks only the filtered rows', checked(w).length === 4, checked(w));
}
{
    const w = load(), f = w.document.getElementById('eb-filter');
    const ev = new w.KeyboardEvent('keydown', {key: 'Enter', cancelable: true, bubbles: true});
    f.dispatchEvent(ev);
    T('Enter in the filter does not submit the form', ev.defaultPrevented === true);
}
T('the view loads the script file', /assets\/js\/email-bulk\.js/.test(page));
T('no inline <script> block in the view', !/<script(?![^>]*\bsrc=)[^>]*>/i.test(page));
T('every iframe in the view is sandboxed', (page.match(/<iframe\b[^>]*>/gi) || []).every(t => /\bsandbox=""/.test(t)));
console.log(bad === 0 ? 'OK: ' + ok + ' checks passed' : bad + ' of ' + (ok + bad) + ' checks FAILED');
process.exit(bad === 0 ? 0 : 1);
