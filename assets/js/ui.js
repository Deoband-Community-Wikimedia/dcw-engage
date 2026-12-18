/*
 * Shared page behaviour that used to live in inline onclick / onchange / onsubmit attributes.
 * Views opt in with data attributes, so no inline handler is needed and a Content-Security-Policy
 * without 'unsafe-inline' scripts will not break them. One delegated listener per event type.
 *
 *   data-confirm="Question?"     button, input or link: ask before acting; Cancel stops the click.
 *                                form: ask before submitting; Cancel stops the submit.
 *   data-autosubmit              select or input: submit its form when the value changes.
 *   data-prevent                 link or button: do nothing (theme preview samples). On a form: block submit.
 *   data-select-all=".sel"       checkbox: tick or untick every ".sel" box in the same form.
 *   data-copy-from="elementId"   button: copy that input's value, show "Copied" for a moment.
 *   data-click="fn"              call window.fn(element, event) on click; a false return cancels the click.
 *   data-change="fn"             same, on change.
 *   data-submit="fn"             same, on form submit; a false return blocks the submit.
 */
(function () {
    'use strict';

    function call(name, el, e) {
        var fn = window[name];
        return typeof fn === 'function' ? fn.call(el, el, e) : undefined;
    }

    document.addEventListener('click', function (e) {
        var t = e.target;
        if (!t || !t.closest) return;

        var c = t.closest('button[data-confirm], input[data-confirm], a[data-confirm]');
        if (c && !window.confirm(c.getAttribute('data-confirm'))) {
            e.preventDefault();
            return;
        }

        var p = t.closest('[data-prevent]');
        if (p && p.tagName !== 'FORM') {
            e.preventDefault();
            return;
        }

        var all = t.closest('[data-select-all]');
        if (all && all.form) {
            var boxes = all.form.querySelectorAll(all.getAttribute('data-select-all'));
            for (var i = 0; i < boxes.length; i++) boxes[i].checked = all.checked;
            return;
        }

        var cp = t.closest('[data-copy-from]');
        if (cp) {
            var input = document.getElementById(cp.getAttribute('data-copy-from'));
            if (!input) return;
            input.select();
            var done = function () {
                var label = cp.textContent;
                cp.textContent = 'Copied';
                setTimeout(function () { cp.textContent = label; }, 1800);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
            } else {
                document.execCommand('copy');
                done();
            }
            return;
        }

        var k = t.closest('[data-click]');
        if (k && call(k.getAttribute('data-click'), k, e) === false) e.preventDefault();
    });

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (!t || !t.closest) return;

        var a = t.closest('[data-autosubmit]');
        if (a && a.form) {
            a.form.submit();
            return;
        }
        var k = t.closest('[data-change]');
        if (k && call(k.getAttribute('data-change'), k, e) === false) e.preventDefault();
    });

    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || !f.getAttribute) return;

        if (f.hasAttribute('data-confirm') && !window.confirm(f.getAttribute('data-confirm'))) {
            e.preventDefault();
            return;
        }
        if (f.hasAttribute('data-prevent')) {
            e.preventDefault();
            return;
        }
        var s = f.getAttribute('data-submit');
        if (s && call(s, f, e) === false) e.preventDefault();
    });
})();
