/* Multi-step application forms. A form marked data-multistep shows one titled section per step.
 * It stays one <form> with one submit: nothing is disabled or removed, so drafts, uploads and server
 * validation work as on a single page. Without this script every section shows on one page.
 * Load it after conditional-sections.js: a section hidden by an earlier answer is not counted as a step. */
(function () {
    var form = document.querySelector('form[data-multistep]');
    if (!form) return;
    var submit = form.querySelector('button[name="intent"][value="submit"]');
    if (!submit) return;

    // Each titled section starts a step; an untitled one stays with the step before it.
    var steps = [];
    form.querySelectorAll('.step-part').forEach(function (part) {
        var title = part.getAttribute('data-step-title') || '';
        if (title || !steps.length) steps.push({title: title, parts: []});
        steps[steps.length - 1].parts.push(part);
    });
    if (steps.length < 2) return;

    function el(tag, className, text) {
        var node = document.createElement(tag);
        node.className = className;
        if (text) node.textContent = text;
        return node;
    }
    var head = el('div', 'steps-head');
    var label = el('p', 'steps-label');
    label.tabIndex = -1;
    label.setAttribute('aria-live', 'polite');
    var bar = el('progress', 'steps-bar');
    bar.setAttribute('aria-hidden', 'true');   // the text above says the same
    head.appendChild(label);
    head.appendChild(bar);

    var nav = el('div', 'steps-nav');
    var back = el('button', 'btn-outline steps-back', 'Back');
    var next = el('button', 'steps-next', 'Next');
    back.type = next.type = 'button';
    nav.appendChild(back);
    nav.appendChild(next);

    var lead = form.querySelectorAll('[data-step-lead]');   // the email box: first step only
    var first = lead[0] || steps[0].parts[0];
    first.parentNode.insertBefore(head, first);
    var actions = submit.closest('.btnrow, .btn-row') || submit;
    actions.parentNode.insertBefore(nav, actions);

    var current = 0;

    // A step is skipped while every section in it is hidden by a "show only when" rule.
    function available(step) {
        return step.parts.some(function (part) {
            var cond = part.querySelector('.cond-section');
            return !(cond && cond.hidden);
        });
    }
    function open() {
        return steps.map(function (s, i) { return i; }).filter(function (i) { return available(steps[i]); });
    }

    function render() {
        var list = open();
        if (list.indexOf(current) === -1) {
            var before = list.filter(function (i) { return i < current; });
            current = before.length ? before[before.length - 1] : (list[0] || 0);
        }
        var at = list.indexOf(current);
        steps.forEach(function (step, i) {
            step.parts.forEach(function (part) { part.hidden = i !== current; });
        });
        lead.forEach(function (node) { node.hidden = at > 0; });
        var title = steps[current].title;
        label.textContent = 'Step ' + (at + 1) + ' of ' + list.length + (title ? ': ' + title : '');
        bar.max = list.length;
        bar.value = at + 1;
        head.hidden = list.length < 2;
        back.hidden = at <= 0;
        next.hidden = at >= list.length - 1;
        submit.hidden = !next.hidden;
    }

    function go(index) {
        current = index;
        form.querySelectorAll('.error-summary[data-a11y]').forEach(function (n) { n.remove(); });
        render();
        label.focus();
    }

    function stepOf(node) {
        for (var i = 0; i < steps.length; i++) {
            if (steps[i].parts.some(function (part) { return part.contains(node); })) return i;
        }
        return lead.length && Array.prototype.some.call(lead, function (n) { return n.contains(node); }) ? 0 : -1;
    }

    // "Next" checks this step only. checkValidity() raises the same "invalid" events as a submit, so
    // a11y.js prints the messages and the summary.
    function forward() {
        var ok = true;
        Array.prototype.forEach.call(form.elements, function (control) {
            if (control.willValidate && stepOf(control) === current && !control.checkValidity()) ok = false;
        });
        if (!ok) return;
        var list = open();
        var at = list.indexOf(current);
        if (at < list.length - 1) go(list[at + 1]);
    }

    next.addEventListener('click', forward);
    back.addEventListener('click', function () {
        var list = open();
        var at = list.indexOf(current);
        if (at > 0) go(list[at - 1]);
    });

    // Enter in a text box would press the first submit button (Save as draft); before the last step, go on.
    form.addEventListener('keydown', function (e) {
        var t = e.target;
        if (e.key !== 'Enter' || next.hidden || t.tagName !== 'INPUT' || /^(submit|button|file)$/.test(t.type)) return;
        e.preventDefault();
        forward();
    });

    // A submit that fails the browser's check opens the earliest step with a problem.
    var pending = null;
    form.addEventListener('invalid', function (e) {
        var i = stepOf(e.target);
        if (i < 0) return;
        if (pending === null) {
            setTimeout(function () {
                if (pending !== current) { current = pending; render(); }
                pending = null;
            }, 0);
            pending = i;
        }
        pending = Math.min(pending, i);
    }, true);

    // Links in an error summary open the field's step first, so the field can take focus.
    form.addEventListener('click', function (e) {
        var link = e.target.closest && e.target.closest('.error-summary a[href^="#"]');
        var target = link && document.getElementById(link.getAttribute('href').slice(1));
        if (!target) return;
        var i = stepOf(target);
        if (i >= 0 && i !== current) { current = i; render(); }
    }, true);

    // An answer can show or hide a later section, which changes the number of steps.
    form.addEventListener('change', render);
    form.addEventListener('input', render);

    // After a failed save or submit, start on the step with the first server-side error.
    var bad = form.querySelector('.step-part .field-error, .step-part [aria-invalid="true"]');
    if (bad) current = Math.max(stepOf(bad), 0);
    render();
})();
