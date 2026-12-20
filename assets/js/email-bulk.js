/*
 * DCW Engage - /admin/email-bulk, the "Choose recipients" list.
 *
 * Adds a filter box, "Select all shown" / "Clear all shown" and a live "n of N selected" count. Without
 * JavaScript the list still works: every box is a plain checkbox and the tools stay hidden.
 * Only rows matching the filter are touched by the two buttons, so "filter, then clear" removes just those.
 * Nothing is sent from here; the ticked boxes are submitted with the form and checked again on the server.
 */
(function () {
    'use strict';
    var tools = document.getElementById('eb-tools'), count = document.getElementById('eb-count');
    var filter = document.getElementById('eb-filter');
    var list = document.querySelector('.eb-list');
    if (!tools || !filter || !list) return;

    var rows = Array.prototype.slice.call(list.querySelectorAll('tbody tr'));
    function boxes(onlyShown) {
        return rows.filter(function (r) { return !onlyShown || !r.hidden; })
                   .map(function (r) { return r.querySelector('input[type="checkbox"]'); })
                   .filter(Boolean);
    }
    function updateCount() {
        var all = boxes(false);
        var n = all.filter(function (b) { return b.checked; }).length;
        if (count) count.textContent = n + ' of ' + all.length + ' selected';
    }
    function applyFilter() {
        var q = filter.value.trim().toLowerCase();
        rows.forEach(function (r) { r.hidden = q !== '' && (r.getAttribute('data-search') || '').indexOf(q) === -1; });
    }
    function setShown(value) {
        boxes(true).forEach(function (b) { b.checked = value; });
        updateCount();
    }

    filter.addEventListener('input', applyFilter);
    // Enter in the filter box must not submit the whole form.
    filter.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    document.getElementById('eb-all').addEventListener('click', function () { setShown(true); });
    document.getElementById('eb-none').addEventListener('click', function () { setShown(false); });
    list.addEventListener('change', updateCount);
    tools.hidden = false;
    updateCount();
})();
