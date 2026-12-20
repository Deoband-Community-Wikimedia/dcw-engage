// Browser checks for assets/js/email-member.js, the script on /admin/email-member:
//   - the formatting buttons
//   - the live preview (a pause after typing, one request at a time, stale answers ignored, errors shown)
// Not part of CI (the project has no Node tooling); run it by hand after changing that script:
//
//     npm install --no-save jsdom && node tests/js/email_toolbar_test.js
//
// Runs the real script file against a copy of the page's markup, with a fake fetch. Exits with status 1 if any
// check fails.
const {JSDOM} = require('jsdom');
const fs = require('fs');
const path = require('path');

const js = fs.readFileSync(path.join(__dirname, '../../assets/js/email-member.js'), 'utf8');
const page = fs.readFileSync(path.join(__dirname, '../../views/admin/email_member.php'), 'utf8');

let ok = 0, bad = 0;
const T = (name, cond, extra) => { cond ? ok++ : (bad++, console.log('FAIL', name, extra === undefined ? '' : JSON.stringify(extra))); };
const sleep = ms => new Promise(r => setTimeout(r, ms));

// The markup the script depends on, as the view prints it (ids, data attributes, hidden panel).
const MARKUP = `
<form id="em-form" data-preview-url="/admin/email-member?preview=1" data-preview-delay="40">
  <input type="hidden" name="csrf_token" value="tok123">
  <input type="hidden" name="member_id" value="A48213977">
  <input type="text" id="em-subject" name="subject">
  <div id="em-toolbar" hidden>
    <button type="button" data-em="bold">B</button><button type="button" data-em="italic">I</button>
    <button type="button" data-em="bullets">b</button><button type="button" data-em="numbers">n</button>
    <button type="button" data-em="link">l</button>
  </div>
  <textarea id="em-message" name="message" maxlength="60"></textarea>
  <input type="file" id="em-file" name="attachment">
  <select id="em-doc" name="doc_type"><option value="support_letter">Support Letter</option><option value="other">Other</option></select>
  <div id="em-other-wrap"><input type="text" id="em-other" name="doc_other"></div>
</form>
<section id="em-live" hidden>
  <div id="em-live-error" hidden></div>
  <p id="em-live-subject-row" hidden><span id="em-live-subject"></span></p>
  <p id="em-live-file-row" hidden><span id="em-live-file"></span></p>
  <iframe id="em-live-frame" sandbox=""></iframe>
</section>`;

/** A fresh page with the script loaded and a fake fetch. replies: functions (call) => Promise of {status, body}. */
function load(replies, markup = MARKUP) {
    const dom = new JSDOM(markup, {runScripts: 'outside-only'});
    const w = dom.window;
    const calls = [];
    w.fetch = (url, opts) => {
        const call = {url, opts, fields: {}};
        for (const [k, v] of opts.body.entries()) call.fields[k] = v;
        calls.push(call);
        const make = replies[Math.min(calls.length - 1, replies.length - 1)];
        return make(call).then(r => ({status: r.status, json: () => Promise.resolve(r.body)}));
    };
    w.eval(js);
    return {w, d: w.document, calls};
}
const okReply = (html, subject = '', file = '') => () => Promise.resolve({status: 200, body: {ok: true, html, subject, file}});
const type = (w, el, value) => { el.value = value; el.dispatchEvent(new w.Event('input', {bubbles: true})); };

(async () => {
    // ---------------------------------------------------------------- formatting buttons
    {
        const {w, d} = load([okReply('<p>x</p>')]);
        const box = d.getElementById('em-message'), bar = d.getElementById('em-toolbar');
        const click = a => d.querySelector(`[data-em=${a}]`).click();
        const set = (v, a, b) => { box.value = v; box.setSelectionRange(a, b); };
        T('toolbar shown', bar.hidden === false);
        set('hello world', 0, 5); click('bold'); T('bold wraps selection', box.value === '**hello** world', box.value);
        T('selection kept on word', box.value.slice(box.selectionStart, box.selectionEnd) === 'hello');
        set('', 0, 0); click('italic'); T('italic sample', box.value === '*italic text*', box.value);
        set('a\nb\nc', 0, 5); click('bullets'); T('bullets', box.value === '- a\n- b\n- c', box.value);
        click('bullets'); T('bullets toggle off', box.value === 'a\nb\nc', box.value);
        set('a\n\nb', 0, 4); click('numbers'); T('numbers skip blank', box.value === '1. a\n\n2. b', box.value);
        set('- a\n- b', 0, 7); click('numbers'); T('bullets to numbers', box.value === '1. a\n2. b', box.value);
        set('see docs', 4, 8); click('link'); T('link wraps selection', box.value === 'see [docs](https://)', box.value);
        T('url part selected', box.value.slice(box.selectionStart, box.selectionEnd) === 'https://', box.value.slice(box.selectionStart, box.selectionEnd));
        set('x', 0, 0); click('link'); T('link sample', box.value === '[link text](https://)x', box.value);
        set('y'.repeat(58), 0, 0); click('bold'); T('limit respected', box.value.length === 58, box.value.length);
        let n = 0; box.addEventListener('input', () => n++); set('q', 0, 1); click('bold'); T('input event fired', n === 1, n);
    }

    // ---------------------------------------------------------------- "Other" document name
    {
        const {w, d} = load([okReply('')]);
        const sel = d.getElementById('em-doc'), wrap = d.getElementById('em-other-wrap');
        T('other field hidden for a preset type', wrap.hidden === true);
        sel.value = 'other'; sel.dispatchEvent(new w.Event('change'));
        T('other field shown for Other', wrap.hidden === false);
    }

    // ---------------------------------------------------------------- live preview: the pause and the request
    {
        const {w, d, calls} = load([okReply('<p>hi</p>', 'Hello', '')]);
        const msg = d.getElementById('em-message'), sub = d.getElementById('em-subject');
        type(w, sub, 'Hello');
        type(w, msg, 'a'); type(w, msg, 'ab'); type(w, msg, 'abc');
        T('nothing is sent while typing', calls.length === 0, calls.length);
        await sleep(20);
        T('still nothing before the pause ends', calls.length === 0, calls.length);
        await sleep(80);
        T('one request after the pause, not three', calls.length === 1, calls.length);
        const c = calls[0];
        T('posts to the preview url', c.url === '/admin/email-member?preview=1', c.url);
        T('uses POST and sends cookies', c.opts.method === 'POST' && c.opts.credentials === 'same-origin');
        T('sends the CSRF token', c.fields.csrf_token === 'tok123');
        T('sends the Member ID and not an address', c.fields.member_id === 'A48213977' && !('email' in c.fields));
        T('sends subject and the latest message', c.fields.subject === 'Hello' && c.fields.message === 'abc', c.fields);
        T('sends the document type', c.fields.doc_type === 'support_letter');
        T('no has_file when none chosen', !('has_file' in c.fields));
        T('the file itself is never sent', !('attachment' in c.fields));
        await sleep(10);
        T('panel shown with the answer', d.getElementById('em-live').hidden === false);
        T('answer put in the frame', d.getElementById('em-live-frame').srcdoc === '<p>hi</p>');
        T('subject shown', d.getElementById('em-live-subject').textContent === 'Hello' && d.getElementById('em-live-subject-row').hidden === false);
        T('no attachment row without a name', d.getElementById('em-live-file-row').hidden === true);
        T('frame stays sandboxed', d.getElementById('em-live-frame').getAttribute('sandbox') === '');
    }

    // ---------------------------------------------------------------- live preview: a chosen file
    {
        const {w, d, calls} = load([okReply('<p>x</p>', 'S', 'Asha Verma - Support Letter.pdf')]);
        const file = d.getElementById('em-file');
        Object.defineProperty(file, 'files', {value: [{name: 'letter.pdf', size: 10}], configurable: true});
        type(w, d.getElementById('em-message'), 'Body');
        await sleep(100);
        T('has_file is sent when a file is chosen', calls[0].fields.has_file === '1', calls[0].fields);
        T('file contents are still not sent', !('attachment' in calls[0].fields));
        T('attachment name shown', d.getElementById('em-live-file').textContent === 'Asha Verma - Support Letter.pdf' && d.getElementById('em-live-file-row').hidden === false);
        // Changing the document type re-runs the preview.
        const sel = d.getElementById('em-doc'); sel.value = 'other';
        sel.dispatchEvent(new w.Event('change'));
        await sleep(100);
        T('changing the document type asks again', calls.length === 2 && calls[1].fields.doc_type === 'other', calls.length);
    }

    // ---------------------------------------------------------------- live preview: one request at a time, stale answers ignored
    {
        let release1;
        const first = () => new Promise(res => { release1 = () => res({status: 200, body: {ok: true, html: '<p>OLD</p>', subject: 'old', file: ''}}); });
        const second = okReply('<p>NEW</p>', 'new', '');
        const {w, d, calls} = load([first, second]);
        const msg = d.getElementById('em-message');
        type(w, msg, 'one');
        await sleep(100);
        T('first request is in flight', calls.length === 1 && calls[0].opts.signal.aborted === false);
        type(w, msg, 'one two');
        await sleep(100);
        T('second request started', calls.length === 2);
        T('the first request was cancelled', calls[0].opts.signal.aborted === true);
        await sleep(10);
        T('newest answer shown', d.getElementById('em-live-frame').srcdoc === '<p>NEW</p>');
        release1();   // the old answer arrives late
        await sleep(20);
        T('a late old answer does not overwrite the new one', d.getElementById('em-live-frame').srcdoc === '<p>NEW</p>', d.getElementById('em-live-frame').srcdoc);
        T('nor the subject', d.getElementById('em-live-subject').textContent === 'new');
    }

    // ---------------------------------------------------------------- live preview: empty message
    {
        const {w, d, calls} = load([okReply('<p>x</p>', 'S')]);
        const msg = d.getElementById('em-message');
        type(w, msg, 'text'); await sleep(100);
        T('panel visible with text', d.getElementById('em-live').hidden === false);
        type(w, msg, '   '); await sleep(100);
        T('clearing the message hides the panel', d.getElementById('em-live').hidden === true);
        T('and sends nothing for an empty message', calls.length === 1, calls.length);
        T('the old preview is removed from the frame', !d.getElementById('em-live-frame').hasAttribute('srcdoc'));
    }

    // ---------------------------------------------------------------- live preview: errors
    {
        const {w, d, calls} = load([() => Promise.resolve({status: 422, body: {ok: false, error: 'Please write a message (maximum 5,000 characters).'}}), okReply('<p>ok</p>', 'S')]);
        const msg = d.getElementById('em-message');
        type(w, msg, 'x'); await sleep(100);
        const err = d.getElementById('em-live-error');
        T('a refusal is shown', err.hidden === false && err.textContent.indexOf('maximum 5,000') !== -1, err.textContent);
        type(w, msg, 'xy'); await sleep(100);
        T('typing again still asks after a 422', calls.length === 2, calls.length);
        T('a good answer clears the error', err.hidden === true && d.getElementById('em-live-frame').srcdoc === '<p>ok</p>');
    }
    {
        const {w, d, calls} = load([() => Promise.resolve({status: 401, body: {ok: false, error: 'You are signed out. Reload the page and sign in again.'}}), okReply('<p>never</p>')]);
        const msg = d.getElementById('em-message');
        type(w, msg, 'x'); await sleep(100);
        T('signed out is shown', d.getElementById('em-live-error').textContent.indexOf('signed out') !== -1);
        type(w, msg, 'xy'); await sleep(100);
        T('no more requests after 401', calls.length === 1, calls.length);
    }
    {
        const {w, d, calls} = load([() => Promise.resolve({status: 403, body: {ok: false, error: 'Your session expired. Reload the page.'}}), okReply('<p>never</p>')]);
        type(w, d.getElementById('em-message'), 'x'); await sleep(100);
        type(w, d.getElementById('em-message'), 'xy'); await sleep(100);
        T('no more requests after 403 either', calls.length === 1, calls.length);
    }
    {
        const {w, d} = load([() => Promise.reject(new Error('offline'))]);
        type(w, d.getElementById('em-message'), 'x'); await sleep(100);
        T('a network failure points to the Preview button', d.getElementById('em-live-error').textContent.indexOf('Preview button') !== -1, d.getElementById('em-live-error').textContent);
    }
    {
        // Typed text that is already in the box (kept after a failed send) is previewed without another keystroke.
        const kept = MARKUP.replace('<textarea id="em-message" name="message" maxlength="60"></textarea>',
                                    '<textarea id="em-message" name="message" maxlength="60">kept text</textarea>');
        const {calls} = load([okReply('<p>k</p>')], kept);
        await sleep(100);
        T('text kept after a failed send is previewed on load', calls.length === 1, calls.length);
    }
    {
        // Without fetch (an old browser) the script leaves the page alone: the Preview button still works.
        const dom = new JSDOM(MARKUP, {runScripts: 'outside-only'});
        dom.window.fetch = undefined;
        dom.window.eval(js);
        type(dom.window, dom.window.document.getElementById('em-message'), 'x');
        await sleep(100);
        T('no fetch: panel stays hidden and nothing breaks', dom.window.document.getElementById('em-live').hidden === true);
    }

    // ---------------------------------------------------------------- the page itself
    T('no inline <script> block is left in the view', !/<script(?![^>]*\bsrc=)[^>]*>/i.test(page));
    T('the view loads the script file', /assets\/js\/email-member\.js/.test(page));
    T('every iframe in the view is sandboxed', (page.match(/<iframe\b[^>]*>/gi) || []).every(t => /\bsandbox=""/.test(t)));

    console.log(bad === 0 ? 'OK: ' + ok + ' checks passed' : bad + ' of ' + (ok + bad) + ' checks FAILED');
    process.exit(bad === 0 ? 0 : 1);
})();
