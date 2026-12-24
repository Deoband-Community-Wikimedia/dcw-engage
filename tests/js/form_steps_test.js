// Multi-step forms (assets/js/form-steps.js), with the conditional-section and error scripts it sits beside.
// Run: node tests/js/form_steps_test.js  (needs jsdom)
const fs = require('fs');
const path = require('path');
const {JSDOM} = require('jsdom');

const read = f => fs.readFileSync(path.join(__dirname, '../../assets/js', f), 'utf8');
let failed = 0, passed = 0;
function check(name, ok) { if (ok) passed++; else { failed++; console.log('FAIL: ' + name); } }

function part(title, body, cond) {
    return '<div class="step-part" data-step-title="' + title + '">'
        + (cond ? '<div class="cond-section" data-show-if-field="club" data-show-if-values=\'["AMU"]\'>' : '')
        + body + (cond ? '</div>' : '') + '</div>';
}
function page(parts, attr = 'data-multistep') {
    const dom = new JSDOM('<form ' + attr + ' method="post"><div class="boxed" data-step-lead><div class="field">'
        + '<input name="email" id="email" value="a@b.org"></div></div>' + parts.join('')
        + '<div class="btnrow"><button type="submit" name="intent" value="draft" formnovalidate>Save as draft</button>'
        + '<button type="submit" name="intent" value="submit">Submit</button></div></form>', {runScripts: 'outside-only'});
    const w = dom.window;
    w.CSS = {escape: s => s};
    ['conditional-sections.js', 'form-steps.js', 'a11y.js'].forEach(f => w.eval(read(f)));
    const d = w.document;
    return {
        w, d,
        $: s => d.querySelector(s),
        label: () => (d.querySelector('.steps-label') || {}).textContent,
        next: () => d.querySelector('.steps-next').click(),
        back: () => d.querySelector('.steps-back').click(),
        shown: () => [...d.querySelectorAll('.step-part')].map(p => (p.hidden ? 0 : 1)).join(''),
        set: (sel, v) => { const c = d.querySelector(sel); c.value = v; c.dispatchEvent(new w.Event('change', {bubbles: true})); },
    };
}
const tick = () => new Promise(r => setTimeout(r, 10));

const club = '<div class="field"><select name="club" id="club" required><option value=""></option>'
    + '<option>AMU</option><option>Other</option></select></div>';
const about = '<div class="field"><input name="about" id="about" required></div>';
const call = '<div class="field"><input name="call" id="call" required></div>';
const form = () => [part('Club', club), part('AMU call', call, true), part('About you', about)];

(async () => {
    let p = page(form());
    check('starts on step 1 of 2 while the conditional section is hidden', p.label() === 'Step 1 of 2: Club');
    check('only the first step shows', p.shown() === '100');
    check('Submit and Back are hidden on step 1', p.$('button[value="submit"]').hidden && p.$('.steps-back').hidden);
    check('Save as draft stays', !p.$('button[value="draft"]').hidden);

    p.next(); await tick();
    check('Next stays put while a required answer is missing', p.shown() === '100');
    check('and says why', !!p.$('.error-summary[data-a11y]'));

    p.set('#club', 'AMU');
    check('the answer adds a step', p.label() === 'Step 1 of 3: Club');
    p.next();
    check('Next goes to the conditional step', p.label() === 'Step 2 of 3: AMU call' && p.shown() === '010');
    check('the email box is on step 1 only', p.$('[data-step-lead]').hidden);
    p.back();
    p.set('#club', 'Other');
    p.next();
    check('a hidden step is skipped', p.label() === 'Step 2 of 2: About you' && p.shown() === '001');
    check('the last step has Submit and no Next', !p.$('button[value="submit"]').hidden && p.$('.steps-next').hidden);
    check('answers on other steps are still posted', new p.w.FormData(p.$('form')).get('club') === 'Other');

    // Enter goes to the next step instead of saving a draft.
    p = page(form());
    p.set('#club', 'Other');
    const enter = new p.w.KeyboardEvent('keydown', {key: 'Enter', bubbles: true, cancelable: true});
    p.$('#email').dispatchEvent(enter);
    check('Enter moves on', enter.defaultPrevented && p.shown() === '001');

    // A failed submit opens the earliest step with a problem.
    p.$('form').checkValidity(); await tick();
    check('stays on the step that has the only problem', p.shown() === '001');
    p.set('#club', '');
    p.$('form').checkValidity(); await tick();
    check('opens the earliest bad step', p.shown() === '100');

    // A server-side error decides the first step shown.
    p = page([part('One', '<div class="field"><input name="a"></div>'),
              part('Two', '<div class="field"><input name="b" id="b"><span class="field-error">Required</span></div>')]);
    check('starts on the step with the server error', p.shown() === '01');

    // An untitled section stays with the step before it.
    p = page([part('One', ''), part('', ''), part('Two', '')]);
    check('untitled sections join the step before', p.shown() === '110' && p.label() === 'Step 1 of 2: One');

    check('one step: nothing changes', !page([part('Only', about)]).$('.steps-nav'));
    check('no data-multistep: nothing changes', !page(form(), '').$('.steps-nav'));

    console.log(failed ? failed + ' failed' : 'OK: ' + passed + ' checks passed');
    process.exit(failed ? 1 : 0);
})();
