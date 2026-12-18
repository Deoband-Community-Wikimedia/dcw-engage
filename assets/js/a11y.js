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
    field.querySelectorAll('.hint, .field-error, .err').forEach(function (note) {
      if (note.style.display === 'none') return;
      if (!note.id) note.id = uid('h');
      if (ids.indexOf(note.id) === -1) ids.push(note.id);
    });
    if (ids.length) control.setAttribute('aria-describedby', ids.join(' '));
    if (field.querySelector('.field-error, .err')) control.setAttribute('aria-invalid', 'true');
  });

  // 3. Messages are announced: errors at once, confirmations politely.
  document.querySelectorAll('.alert.error, .alert.bad, .msg.bad').forEach(function (a) {
    if (!a.hasAttribute('role')) a.setAttribute('role', 'alert');
  });
  document.querySelectorAll('.alert.ok, .msg.ok').forEach(function (a) {
    if (!a.hasAttribute('role')) a.setAttribute('role', 'status');
  });

  // 4. After a failed submit, keyboard and screen-reader users land on the message.
  var first = document.querySelector('.alert.error, .alert.bad');
  if (first && first.offsetParent !== null && !document.querySelector(':focus-visible')) {
    first.setAttribute('tabindex', '-1');
    first.focus({ preventScroll: false });
  }
})();
