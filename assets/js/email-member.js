/*
 * DCW Engage - /admin/email-member
 *
 * Three small pieces, each of which does nothing when its elements are not on the page:
 *   1. Formatting buttons. They only type the marks into the message box, so the message stays plain text
 *      and works without JavaScript too (the toolbar stays hidden then). Nothing is sent from here.
 *   2. The "Document name" field shows only for the "Other" document type.
 *   3. Live preview. A pause after typing, the typed text is posted to /admin/email-member?preview=1 and the
 *      answer is shown in a sandboxed frame. The server builds it with the same code as the real send, so what
 *      is shown is what is sent. A chosen PDF is not uploaded: only the fact that one is chosen is sent.
 *      The Preview button under the form still works without JavaScript.
 *
 * No inline script in the page: this file is the only script, so a Content-Security-Policy can be enforced.
 */
(function () {
    'use strict';

    // ---- 1. Formatting buttons ---------------------------------------------------------------------------
    (function () {
        var box = document.getElementById('em-message'), bar = document.getElementById('em-toolbar');
        if (!box || !bar || typeof box.setRangeText !== 'function') return;
        var max = parseInt(box.getAttribute('maxlength') || '0', 10);
        function put(start, end, text, selStart, selEnd) {
            if (max && box.value.length - (end - start) + text.length > max) return;   // would pass the limit
            box.focus();
            box.setRangeText(text, start, end, 'end');
            box.setSelectionRange(selStart, selEnd);
            box.dispatchEvent(new Event('input', { bubbles: true }));
        }
        function wrap(mark, sample) {
            var a = box.selectionStart, b = box.selectionEnd, sel = box.value.slice(a, b);
            var inner = sel || sample;
            put(a, b, mark + inner + mark, a + mark.length, a + mark.length + inner.length);
        }
        function lines(makePrefix, isPrefixed, stripPrefix) {
            var v = box.value, a = box.selectionStart, b = box.selectionEnd;
            var from = v.lastIndexOf('\n', a - 1) + 1;
            var to = v.indexOf('\n', b); if (to < 0) to = v.length;
            var rows = v.slice(from, to).split('\n');
            var all = rows.every(function (r) { return r.trim() === '' || isPrefixed(r); });
            var out = rows.map(function (r, i) {
                if (r.trim() === '') return r;
                return all ? stripPrefix(r) : makePrefix(i) + stripPrefix(r);
            }).join('\n');
            put(from, to, out, from, from + out.length);
        }
        var bullet = /^\s{0,3}[-*\u2022]\s+/, number = /^\s{0,3}\d{1,3}[.)]\s+/;
        var actions = {
            bold: function () { wrap('**', 'bold text'); },
            italic: function () { wrap('*', 'italic text'); },
            bullets: function () { lines(function () { return '- '; }, function (r) { return bullet.test(r); }, function (r) { return r.replace(bullet, '').replace(number, ''); }); },
            numbers: function () {
                var n = 0;
                lines(function () { n += 1; return n + '. '; }, function (r) { return number.test(r); }, function (r) { return r.replace(number, '').replace(bullet, ''); });
            },
            link: function () {
                var a = box.selectionStart, b = box.selectionEnd, sel = box.value.slice(a, b) || 'link text';
                var text = '[' + sel + '](https://)';
                var urlStart = a + sel.length + 3;
                put(a, b, text, urlStart, urlStart + 8);
            }
        };
        bar.addEventListener('click', function (e) {
            var btn = e.target.closest ? e.target.closest('button[data-em]') : null;
            if (btn && actions[btn.getAttribute('data-em')]) actions[btn.getAttribute('data-em')]();
        });
        bar.hidden = false;
    })();

    // ---- 2. "Other" document name ------------------------------------------------------------------------
    // Without JavaScript the field simply stays visible.
    (function () {
        var sel = document.getElementById('em-doc'), wrap = document.getElementById('em-other-wrap');
        if (!sel || !wrap) return;
        function sync() { wrap.hidden = sel.value !== 'other'; }
        sel.addEventListener('change', sync);
        sync();
    })();

    // ---- 3. Live preview ---------------------------------------------------------------------------------
    (function () {
        var form = document.getElementById('em-form'), live = document.getElementById('em-live');
        if (!form || !live || typeof fetch !== 'function' || typeof AbortController === 'undefined') return;

        var url = form.getAttribute('data-preview-url');
        var delay = parseInt(form.getAttribute('data-preview-delay') || '400', 10);
        var subject = document.getElementById('em-subject'), message = document.getElementById('em-message');
        var docType = document.getElementById('em-doc'), docOther = document.getElementById('em-other');
        var file = document.getElementById('em-file');
        var csrf = form.querySelector('input[name="csrf_token"]'), member = form.querySelector('input[name="member_id"]');
        var frame = document.getElementById('em-live-frame'), errBox = document.getElementById('em-live-error');
        var subjectRow = document.getElementById('em-live-subject-row'), subjectOut = document.getElementById('em-live-subject');
        var fileRow = document.getElementById('em-live-file-row'), fileOut = document.getElementById('em-live-file');
        if (!url || !message || !csrf || !member || !frame) return;

        var timer = null, controller = null, seq = 0, stopped = false;

        function cancel() {
            if (timer) { clearTimeout(timer); timer = null; }
            if (controller) { controller.abort(); controller = null; }
        }
        function showError(text) {
            errBox.textContent = text;
            errBox.hidden = false;
        }
        function clearError() { errBox.textContent = ''; errBox.hidden = true; }
        function hideAll() {
            live.hidden = true;
            frame.removeAttribute('srcdoc');
            clearError();
        }
        function render(body) {
            clearError();
            live.hidden = false;
            frame.srcdoc = body.html;
            subjectOut.textContent = body.subject || '';
            subjectRow.hidden = !body.subject;
            fileOut.textContent = body.file || '';
            fileRow.hidden = !body.file;
        }

        function run() {
            timer = null;
            if (stopped) return;
            if (message.value.trim() === '') { cancel(); hideAll(); return; }   // nothing to show yet

            if (controller) controller.abort();   // only the newest request counts
            controller = new AbortController();
            var mine = ++seq;

            var fd = new FormData();
            fd.append('csrf_token', csrf.value);
            fd.append('member_id', member.value);
            fd.append('subject', subject ? subject.value : '');
            fd.append('message', message.value);
            fd.append('doc_type', docType ? docType.value : '');
            fd.append('doc_other', docOther ? docOther.value : '');
            if (file && file.files && file.files.length) fd.append('has_file', '1');   // the file itself is not sent

            fetch(url, {
                method: 'POST', body: fd, credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }, signal: controller.signal
            }).then(function (res) {
                return res.json().then(function (body) { return { status: res.status, body: body }; });
            }).then(function (r) {
                if (mine !== seq) return;   // a newer request has started since
                if (r.body && r.body.ok) { render(r.body); return; }
                live.hidden = false;
                if (r.status === 401 || r.status === 403) {
                    stopped = true;   // signed out or token gone: more requests cannot work
                    showError((r.body && r.body.error) || 'Your session expired. Reload the page.');
                } else {
                    showError((r.body && r.body.error) || 'The preview could not be made. Use the Preview button below.');
                    if (r.status === 429) {   // rate limited: try again once the server allows it
                        if (timer) clearTimeout(timer);
                        timer = setTimeout(run, (r.body.retry_after || 5) * 1000);
                    }
                }
            }).catch(function (err) {
                if (err && err.name === 'AbortError') return;   // replaced by a newer request
                if (mine !== seq) return;
                live.hidden = false;
                showError('The preview could not be loaded. Use the Preview button below.');
            });
        }

        function schedule() {
            if (stopped) return;
            if (timer) clearTimeout(timer);
            timer = setTimeout(run, delay);
        }

        [subject, message, docType, docOther, file].forEach(function (el) {
            if (!el) return;
            el.addEventListener('input', schedule);
            el.addEventListener('change', schedule);
        });
        if (message.value.trim() !== '') schedule();   // text kept after a failed send: show it again
    })();
})();
