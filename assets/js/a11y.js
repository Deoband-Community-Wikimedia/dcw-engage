/* Accessibility helpers for every page on the shared frame.
 * Server-side markup should be right in the first place; this catches what is not yet, so labels, hints
 * and error messages reach screen readers everywhere. */
(function () {
  var n = 0;
  function uid(prefix) { n += 1; return prefix + '-a11y-' + n; }
  var CONTROL = 'input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=checkbox]):not([type=radio]), select, textarea';

  // 1. A label with no "for" gets tied to the field that follows it.
  document.querySelectorAll('label:not([for])').forEach(function (label) {
    if (label.querySelector('input, select, textarea')) return;           // already wraps its control
    var scope = label.closest('.field') || label.parentElement;
    if (!scope) return;
    var control = null;
    scope.querySelectorAll(CONTROL).forEach(function (c) {
      if (!control && (label.compareDocumentPosition(c) & Node.DOCUMENT_POSITION_FOLLOWING)) control = c;
    });
    if (!control || document.querySelector('label[for="' + control.id + '"]')) return;
    if (!control.id) control.id = uid('f');
    label.setAttribute('for', control.id);
  });

  // 2. Hints and field errors are read out with their field.
  document.querySelectorAll('.field').forEach(function (field) {
    var control = field.querySelector(CONTROL);
    if (!control) return;
    var ids = (control.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
    field.querySelectorAll('.hint, .field-error, .error-text, .err').forEach(function (note) {
      if (note.style.display === 'none') return;
      if (!note.id) note.id = uid('h');
      if (ids.indexOf(note.id) === -1) ids.push(note.id);
    });
    if (ids.length) control.setAttribute('aria-describedby', ids.join(' '));
    if (field.querySelector('.field-error, .error-text, .err')) control.setAttribute('aria-invalid', 'true');
  });

  // 3. Messages are announced: errors at once, confirmations politely.
  document.querySelectorAll('.alert.error, .alert.bad, .msg.bad').forEach(function (a) {
    if (!a.hasAttribute('role')) a.setAttribute('role', 'alert');
  });
  document.querySelectorAll('.alert.ok, .msg.ok').forEach(function (a) {
    if (!a.hasAttribute('role')) a.setAttribute('role', 'status');
  });

  // 4. After a failed submit, keyboard and screen-reader users land on the message.
  var first = document.querySelector('.alert.error, .alert.bad, .error-summary');
  if (first && first.offsetParent !== null && !document.querySelector(':focus-visible')) {
    first.setAttribute('tabindex', '-1');
    first.focus({ preventScroll: false });
  }
  // 5. Browser validation failures: one message under each bad field and a summary at the top of the form.
  // The browser's single pop-up bubble is replaced, because it names one field at a time and is not always
  // read out. Messages under fields are added and removed by this script only (data-a11y), never the server's.
  function plainLabel(el) {
    var text = '';
    var id = el.id;
    var type = el.type;
    var group = (type === 'radio' || type === 'checkbox') ? el.closest('[role=group], [role=radiogroup]') : null;
    if (group && group.getAttribute('aria-labelledby')) {
      var named = document.getElementById(group.getAttribute('aria-labelledby'));
      if (named) text = named.textContent;
    }
    if (!text && (type === 'radio' || type === 'checkbox')) {
      var cap = el.closest('.field, .fields > div') && el.closest('.field, .fields > div').querySelector('.lbl, .lab, label');
      if (cap) text = cap.textContent;
    }
    if (!text && id) {
      var lab = document.querySelector('label[for="' + CSS.escape(id) + '"]');
      if (lab) text = lab.textContent;
    }
    if (!text) text = el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.name || 'This field';
    text = text.replace(/\*/g, '').replace(/\s+/g, ' ').trim();
    return text.length > 80 ? text.slice(0, 77).replace(/\s+\S*$/, '') + '…' : text;
  }

  function release(control) {
    var noteId = control.getAttribute('data-a11y-note');
    if (noteId) {
      var note = document.getElementById(noteId);
      if (note) note.remove();
      var ids = (control.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (x) { return x && x !== noteId; });
      if (ids.length) control.setAttribute('aria-describedby', ids.join(' '));
      else control.removeAttribute('aria-describedby');
    }
    control.removeAttribute('data-a11y-note');
    control.removeAttribute('data-a11y-bad');
    // aria-invalid stays when the server printed an error for this field.
    var field = control.closest('.field');
    if (!(field && field.querySelector('.field-error:not([data-a11y]), .error-text, .err'))) control.removeAttribute('aria-invalid');
  }

  function showProblems(form, bad) {
    Array.prototype.forEach.call(form.elements, function (el) { if (el.hasAttribute('data-a11y-bad')) release(el); });
    document.querySelectorAll('.error-summary[data-a11y]').forEach(function (n) {
      if (n.getAttribute('data-a11y-form') === form.getAttribute('data-a11y-id')) n.remove();
    });
    // The browser's summary replaces the one the server printed for the last attempt.
    form.querySelectorAll('.error-summary[data-server]').forEach(function (n) { n.remove(); });
    var items = [];
    var seenRadio = {};
    bad = bad.filter(function (c) {
      // Every radio in an unanswered group reports the same problem: list the group once.
      if (c.type !== 'radio') return true;
      if (seenRadio[c.name]) return false;
      seenRadio[c.name] = true;
      return true;
    });
    bad.forEach(function (c) {
      if (!c.id) c.id = uid('f');
      var msg = c.validationMessage || 'Check this field.';
      var note = document.createElement('span');
      note.className = 'field-error';
      note.id = c.id + '-error';
      note.setAttribute('data-a11y', '');
      note.textContent = msg;
      var host = c.closest('.field') || c.parentElement;
      var isGroup = c.type === 'radio' || c.type === 'checkbox';
      if (isGroup && host) host.appendChild(note); else c.insertAdjacentElement('afterend', note);
      var ids = (c.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
      ids.push(note.id);
      c.setAttribute('aria-describedby', ids.join(' '));
      c.setAttribute('aria-invalid', 'true');
      c.setAttribute('data-a11y-bad', '');
      c.setAttribute('data-a11y-note', note.id);
      items.push({ id: c.id, text: plainLabel(c) + ': ' + msg });
    });
    if (!items.length) return;
    if (!form.getAttribute('data-a11y-id')) form.setAttribute('data-a11y-id', uid('form'));
    var summary = document.createElement('div');
    summary.className = 'error-summary';
    summary.tabIndex = -1;
    summary.setAttribute('data-a11y', '');
    summary.setAttribute('data-a11y-form', form.getAttribute('data-a11y-id'));
    var title = document.createElement('p');
    title.className = 'error-summary-title';
    title.id = uid('es');
    title.textContent = items.length === 1 ? 'There is 1 problem with this form' : 'There are ' + items.length + ' problems with this form';
    summary.setAttribute('role', 'group');
    summary.setAttribute('aria-labelledby', title.id);
    var list = document.createElement('ul');
    items.forEach(function (it) {
      var li = document.createElement('li');
      var a = document.createElement('a');
      a.href = '#' + it.id;
      a.textContent = it.text;
      a.addEventListener('click', function (ev) {
        var target = document.getElementById(it.id);
        if (!target) return;
        ev.preventDefault();
        target.focus();
      });
      li.appendChild(a);
      list.appendChild(li);
    });
    summary.appendChild(title);
    summary.appendChild(list);
    var first = bad[0];
    if (form.contains(first)) form.insertBefore(summary, form.firstChild);
    else first.closest('.field, div').insertAdjacentElement('beforebegin', summary);
    summary.focus();
  }

  var queue = new Map();
  document.addEventListener('invalid', function (e) {
    var c = e.target;
    var form = c && c.form;
    if (!form) return;
    e.preventDefault();
    if (!queue.has(form)) {
      queue.set(form, []);
      setTimeout(function () {
        var bad = queue.get(form) || [];
        queue.delete(form);
        showProblems(form, bad);
      }, 0);
    }
    queue.get(form).push(c);
  }, true);

  // A field that is fixed loses its message at once; the summary shrinks and goes when it is empty.
  function recheck(e) {
    var c = e.target;
    if (!c || !c.hasAttribute || !c.hasAttribute('data-a11y-bad')) return;
    if (!c.checkValidity()) return;
    var id = c.id;
    release(c);
    if (c.type === 'radio' && c.form) {
      Array.prototype.forEach.call(c.form.elements, function (r) {
        if (r.type === 'radio' && r.name === c.name && r.hasAttribute('data-a11y-bad')) release(r);
      });
    }
    document.querySelectorAll('.error-summary[data-a11y] a[href="#' + id + '"]').forEach(function (a) {
      var li = a.parentElement, ul = li.parentElement, box = ul.parentElement;
      li.remove();
      if (!ul.children.length) box.remove();
    });
  }
  document.addEventListener('input', recheck, true);
  document.addEventListener('change', recheck, true);
})();
