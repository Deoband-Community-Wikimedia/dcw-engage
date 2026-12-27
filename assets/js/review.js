/*
 * The jury queue (includes/contest_review.php): save a decision without reloading, open the next pending entry,
 * undo (organisers), and search, filter and sort. Without this script every decision is an ordinary form post.
 */
(function () {
    'use strict';
    var list = document.querySelector('.jlist');
    if (!list) return;

    var tools = document.querySelector('.jtools'), none = document.querySelector('[data-j-none]');
    var toast = document.querySelector('.jtoast'), undoButton = toast.querySelector('button');
    var cards = Array.prototype.slice.call(list.querySelectorAll('.jcard'));   // the server's order: participant, title
    var groups = Array.prototype.slice.call(list.querySelectorAll('.jgroup'));   // one per submitter
    var search = tools.querySelector('[data-j-search]'), user = tools.querySelector('[data-j-user]');
    var type = tools.querySelector('[data-j-type]'), sort = tools.querySelector('[data-j-sort]');
    var controls = { q: search, user: user, type: type, sort: sort };
    var key = 'jury:' + location.pathname + ':' + new URLSearchParams(location.search).get('c');
    var undo = null, timer = 0;

    function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }

    function total(group, field) {
        return Array.prototype.reduce.call(group.querySelectorAll('.jcard'), function (n, c) { return n + Number(c.dataset[field]); }, 0);
    }

    function apply() {
        var q = search.value.trim().toLowerCase(), shown = 0;
        var by = sort.value;
        // Groups go by their totals, and the entries inside each by their own figure.
        groups.slice().sort(function (a, b) { return by ? total(b, by) - total(a, by) : 0; })
            .forEach(function (g) { list.appendChild(g); });
        cards.slice().sort(function (a, b) {
            return by ? Number(b.dataset[by]) - Number(a.dataset[by]) : 0;
        }).forEach(function (c) {
            c.parentNode.appendChild(c);
            c.hidden = (q !== '' && (c.dataset.title + ' ' + c.dataset.user).toLowerCase().indexOf(q) < 0)
                || (user.value !== '' && c.dataset.user !== user.value)
                || (type.value !== '' && c.dataset.type !== type.value);
            if (!c.hidden) shown++;
        });
        groups.forEach(function (g) {
            g.hidden = !g.querySelector('.jcard:not([hidden])');
            if (!g.hidden && (q !== '' || user.value !== '')) g.open = true;   // show what was asked for
        });
        none.textContent = 'No entries match.';
        none.hidden = shown > 0;
    }

    // What each submitter still has waiting (or, on the other tabs, has in this tab).
    function tally(group) {
        var tab = list.dataset.tab, label = group.querySelector('.jleft');
        var n = group.querySelectorAll('.jcard[data-status="' + tab + '"]').length;
        label.textContent = n ? n + ' ' + tab : (tab === 'pending' ? 'Done' : '0 ' + tab);
        label.className = 'jleft is-' + (n ? tab : 'done');
    }

    // Kept for this browser tab, so switching between Pending and Accepted does not lose them.
    function remember() {
        var v = {};
        for (var k in controls) v[k] = controls[k].value;
        try { sessionStorage.setItem(key, JSON.stringify(v)); } catch (e) { /* storage is off */ }
    }
    try {
        var saved = JSON.parse(sessionStorage.getItem(key)) || {};
        for (var k in controls) {
            controls[k].value = saved[k] || '';
            if (controls[k].selectedIndex < 0) controls[k].value = '';   // that participant is not in this tab
        }
    } catch (e) { /* storage is off */ }
    tools.hidden = false;
    tools.addEventListener('input', function () { apply(); remember(); });
    tools.addEventListener('change', function () { apply(); remember(); });
    apply();

    function all(selector, fn) { Array.prototype.forEach.call(document.querySelectorAll(selector), fn); }

    function counts(n) {
        ['pending', 'accepted', 'rejected'].forEach(function (s) {
            all('[data-j-count="' + s + '"]', function (el) { el.textContent = n[s]; });
            all('[data-j-bar="' + s + '"]', function (el) { el.style.flex = n[s]; });
        });
        all('[data-j-done]', function (el) { el.textContent = n.accepted + n.rejected; });
        all('[data-j-badge]', function (el) {
            var left = n.pending - Number(el.dataset.jBadge || 0);   // a juror's own entries are not theirs to do
            el.textContent = left;
            el.hidden = left <= 0;
        });
    }

    function mark(card, status, comment) {
        card.dataset.status = status;
        card.classList.remove('is-pending', 'is-accepted', 'is-rejected');
        card.classList.add('is-' + status);
        card.querySelector('.jstatus').textContent = cap(status);
        tally(card.closest('.jgroup'));
        var form = card.querySelector('form'), box = form.querySelector('textarea');
        box.value = box.defaultValue = comment;
        form.querySelector('.jcomment').open = comment !== '';
        if (!list.hasAttribute('data-undo')) {   // a jury decision is final
            var note = document.createElement('p');
            note.className = 'jnote';
            note.textContent = comment ? 'Comment: ' + comment : cap(status) + '. Only organisers can change this.';
            form.replaceWith(note);
            return;
        }
        Array.prototype.forEach.call(form.querySelectorAll('button[name=decision]'), function (b) {
            var on = b.value === status;
            b.classList.toggle('cur', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
            b.textContent = on ? cap(b.value) : (b.value === 'accepted' ? 'Accept' : 'Reject');
            if (status !== 'pending' && !on) b.setAttribute('data-confirm', 'This entry is ' + status + '. Change it to ' + b.value + '?');
            else b.removeAttribute('data-confirm');
        });
    }

    function show(card) {
        card.closest('.jgroup').open = true;
        card.open = true;
        card.querySelector('summary').focus();
        if (card.scrollIntoView) card.scrollIntoView({ block: 'center' });
    }

    function openNext(card) {
        var order = Array.prototype.slice.call(list.querySelectorAll('.jcard'));
        var i = order.indexOf(card);
        var next = order.slice(i + 1).concat(order.slice(0, i)).filter(function (c) {
            return !c.hidden && c.dataset.status === 'pending' && !c.hasAttribute('data-own');
        })[0];
        if (next) {
            var group = card.closest('.jgroup');
            // Finished with this submitter: fold them away before opening the next.
            if (next.closest('.jgroup') !== group && !group.querySelector('.jcard[data-status="pending"]:not([data-own])')) group.open = false;
            return show(next);
        }
        card.querySelector('summary').focus();
        if (list.dataset.tab === 'pending') {
            none.textContent = search.value || user.value || type.value ? 'No more pending entries match.' : 'All caught up. No entries are waiting.';
            none.hidden = false;
        }
    }

    function send(card, decision, comment, isUndo) {
        var form = card.querySelector('form'), error = form.querySelector('.jerror');
        var buttons = form.querySelectorAll('button');
        var before = { card: card, status: card.dataset.status, comment: form.querySelector('textarea').defaultValue };
        var body = new FormData(form);
        body.set('decision', decision);
        body.set('comment', comment);
        function busy(on) { Array.prototype.forEach.call(buttons, function (b) { b.disabled = on; }); }
        busy(true);
        error.hidden = true;
        fetch(location.href.split('#')[0], { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
            .then(function (r) { return r.json().catch(function () { return {}; }); })
            .then(function (r) {
                if (!r.ok) throw new Error(r.error || 'Could not save. Reload the page and try again.');
                busy(false);
                mark(card, decision, comment.trim());
                counts(r.counts);
                if (isUndo) {
                    toast.hidden = true;
                    none.hidden = true;
                    show(card);
                    return;
                }
                card.open = false;
                if (list.hasAttribute('data-undo')) {
                    undo = before;
                    toast.querySelector('span').textContent = cap(decision) + ': ' + card.dataset.title;
                    toast.hidden = false;
                    clearTimeout(timer);
                    timer = setTimeout(function () { toast.hidden = true; }, 10000);
                }
                openNext(card);
            })
            .catch(function (e) {
                busy(false);
                // The row stays as it was, with the typed comment, so nothing is lost.
                error.textContent = e instanceof TypeError ? 'Could not save. Check your connection and try again.' : e.message;
                error.hidden = false;
                card.open = true;
            });
    }

    list.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.hasAttribute('data-review') || e.defaultPrevented || !e.submitter) return;
        e.preventDefault();
        send(form.closest('.jcard'), e.submitter.value, form.querySelector('textarea').value, false);
    });

    undoButton.addEventListener('click', function () {
        if (!undo) return;
        toast.hidden = true;
        send(undo.card, undo.status, undo.comment, true);
        undo = null;
    });

    var target = location.hash && document.getElementById(location.hash.slice(1));
    if (target && target.classList.contains('jcard')) show(target);
})();
