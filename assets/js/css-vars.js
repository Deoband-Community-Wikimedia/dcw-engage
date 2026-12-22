/* Applies per-row values that PHP prints as data-css="--tone: red; width:40%" (colours, hues, progress widths).
   Set through the CSSOM, so the page needs no inline style attribute. */
(function () {
  document.querySelectorAll('[data-css]').forEach(function (el) {
    el.getAttribute('data-css').split(';').forEach(function (rule) {
      var i = rule.indexOf(':');
      if (i > 0) el.style.setProperty(rule.slice(0, i).trim(), rule.slice(i + 1).trim());
    });
  });
})();
