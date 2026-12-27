/*
 * Project ledger: a receipt status saves as soon as it is chosen, then shows as text with a "Change" link.
 * Without this script each status is an ordinary form with a Save button.
 */
(function () {
    'use strict';
    Array.prototype.forEach.call(document.querySelectorAll('.rcpt'), function (box) {
        var form = box.querySelector('form[data-receipt]'), select = form.querySelector('select');
        var error = box.querySelector('.rerror'), details = box.querySelector('details');
        var arrowing = false;   // arrow keys change a closed dropdown one step at a time: wait until they settle

        form.querySelector('button').hidden = true;

        function save() {
            arrowing = false;
            var wanted = select.value, was = box.getAttribute('data-status');
            if (wanted === was) return;
            var body = new FormData(form);
            select.disabled = true;
            error.hidden = true;
            fetch(location.href.split('#')[0], { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                .then(function (r) { return r.json().catch(function () { return {}; }); })
                .then(function (r) {
                    if (!r.ok) throw new Error(r.error || 'Could not save. Reload the page and try again.');
                    select.disabled = false;
                    box.setAttribute('data-status', wanted);
                    box.querySelector('.rbadge').textContent = wanted;
                    details.open = wanted === 'Pending';
                    if (!details.open) details.querySelector('summary').focus();
                })
                .catch(function (e) {
                    select.disabled = false;
                    select.value = was;
                    error.textContent = e instanceof TypeError ? 'Could not save. Check your connection.' : e.message;
                    error.hidden = false;
                });
        }

        select.addEventListener('keydown', function (e) {
            if (e.key.indexOf('Arrow') === 0) arrowing = true;
            if (e.key === 'Enter') { e.preventDefault(); save(); }
        });
        select.addEventListener('mousedown', function () { arrowing = false; });
        select.addEventListener('change', function () { if (!arrowing) save(); });
        select.addEventListener('blur', save);
        form.addEventListener('submit', function (e) { e.preventDefault(); save(); });
    });
})();
