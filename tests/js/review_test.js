// Jury queue: node tests/js/review_test.js  (needs jsdom)
const { JSDOM } = require('jsdom');
const fs = require('fs');
const path = require('path');
const script = fs.readFileSync(path.join(__dirname, '../../assets/js/review.js'), 'utf8');

let failed = 0;
const check = (name, ok) => { if (!ok) { failed++; console.log('FAIL: ' + name); } };
const wait = () => new Promise((r) => setTimeout(r, 10));

const group = (cards) => `<details class="jgroup"><summary><span class="jleft"></span></summary><div>${cards}</div></details>`;
const card = (id, user, words, open) => `<details id="e${id}" class="jcard is-pending" data-status="pending" data-user="${user}" data-title="Page ${id}" data-type="new" data-words="${words}" data-score="1"${open ? ' open' : ''}>
<summary><span class="jstatus">Pending</span></summary><form data-review><details class="jcomment"><summary>c</summary><textarea name="comment"></textarea></details>
<button name="decision" value="accepted">Accept</button><button name="decision" value="rejected">Reject</button><p class="jerror" hidden></p></form></details>`;

function page(reply, undo) {
    const dom = new JSDOM(`<b data-j-count="pending">3</b><b data-j-count="accepted">0</b>
        <div class="jtools" hidden><input data-j-search><select data-j-user><option value=""></option></select><select data-j-type><option value=""></option></select>
        <select data-j-sort><option value=""></option><option value="words"></option></select></div>
        <div class="jlist" data-tab="pending"${undo ? ' data-undo' : ''}>${group(card(1, 'Asha', 100, true) + card(3, 'Asha', 500))}${group(card(2, 'Bilal', 900))}</div>
        <div data-j-none hidden></div><div class="jtoast" hidden><span></span><button type="button">Undo</button></div>`, { runScripts: 'outside-only', url: 'https://example.org/contests?c=x' });
    const sent = [];
    dom.window.fetch = (url, o) => { sent.push(o.body.get('decision')); return Promise.resolve({ json: () => Promise.resolve(reply) }); };
    dom.window.eval(script);
    const d = dom.window.document;
    return { dom, d, sent, press: (id, v) => d.querySelector(`#e${id} button[value=${v}]`).click() };
}

(async () => {
    const counts = { pending: 2, accepted: 1, rejected: 0 };
    let p = page({ ok: true, counts }, true);
    p.press(1, 'accepted');
    await wait();
    const one = p.d.getElementById('e1');
    check('decided row collapses', !one.open && one.classList.contains('is-accepted'));
    check('next pending row opens', p.d.getElementById('e3').open);
    check('group shows what is left', one.closest('.jgroup').querySelector('.jleft').textContent === '1 pending');
    p.press(3, 'accepted');
    await wait();
    check('finished submitter folds away', !one.closest('.jgroup').open && one.closest('.jgroup').querySelector('.jleft').textContent === 'Done');
    check('next submitter opens', p.d.getElementById('e2').closest('.jgroup').open && p.d.getElementById('e2').open);
    check('counts update', p.d.querySelector('[data-j-count="accepted"]').textContent === '1');
    check('organiser gets undo', !p.d.querySelector('.jtoast').hidden);
    p.d.querySelector('.jtoast button').click();
    await wait();
    const three = p.d.getElementById('e3');
    check('undo sends pending', p.sent[2] === 'pending' && three.dataset.status === 'pending' && three.open && three.closest('.jgroup').open);

    const search = p.d.querySelector('[data-j-search]');
    search.value = 'bilal';
    search.dispatchEvent(new p.dom.window.Event('input', { bubbles: true }));
    check('search hides other submitters', one.closest('.jgroup').hidden && !p.d.getElementById('e2').closest('.jgroup').hidden);
    search.value = '';
    const sort = p.d.querySelector('[data-j-sort]');
    sort.value = 'words';
    sort.dispatchEvent(new p.dom.window.Event('change', { bubbles: true }));
    check('sorts by words', Array.from(p.d.querySelectorAll('.jcard'), (c) => c.id).join() === 'e2,e3,e1');   // Bilal's 900 words beat Asha's 600

    p = page({ ok: false, error: 'This entry has already been reviewed.' }, false);
    p.d.querySelector('#e1 textarea').value = 'keep me';
    p.press(1, 'accepted');
    await wait();
    check('failed save stays pending', p.d.getElementById('e1').dataset.status === 'pending');
    check('failed save shows why', p.d.querySelector('#e1 .jerror').textContent === 'This entry has already been reviewed.');
    check('failed save keeps the comment', p.d.querySelector('#e1 textarea').value === 'keep me');

    p = page({ ok: true, counts }, false);
    p.press(1, 'accepted');
    await wait();
    check('a juror decision is final', !p.d.querySelector('#e1 form') && p.d.querySelector('.jtoast').hidden);

    console.log(failed ? failed + ' failed' : 'review queue: OK');
    process.exit(failed ? 1 : 0);
})();
