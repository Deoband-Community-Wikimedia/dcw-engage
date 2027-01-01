/* Project application: totals follow the typing, and an expense type can take more than one item. */
(function () {
    'use strict';
    var budget = document.getElementById('budget');
    if (!budget) return;
    var next = budget.querySelectorAll('.bud-item').length;

    function number(input) {
        var n = parseFloat(String(input ? input.value : '').replace(/[,\s₹]/g, ''));
        return n > 0 ? n : 0;
    }
    function money(n, sign) {
        return n > 0 ? sign + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : '—';
    }
    function add() {
        var rate = number(document.getElementById('inr_per_usd')), costs = 0;
        var usd = function (rupees) { return money(rate ? rupees / rate : 0, '$'); };
        Array.prototype.forEach.call(budget.querySelectorAll('.bud-item'), function (line) {
            var price = number(line.querySelector('[data-price]')), total = price * number(line.querySelector('[data-units]'));
            line.querySelector('[data-unit-usd]').textContent = usd(price);
            line.querySelector('[data-total]').textContent = money(total, '₹');
            line.querySelector('[data-total-usd]').textContent = usd(total);
            costs += total;
            line.classList.toggle('is-empty', !price);
        });
        var ca = number(document.getElementById('ca_fee'));
        [['sum-costs', costs], ['sum-ca', ca], ['sum-all', costs + ca]].forEach(function (s) {
            document.getElementById(s[0]).textContent = money(s[1], '₹');
            document.getElementById(s[0] + '-usd').textContent = usd(s[1]);
        });
    }

    Array.prototype.forEach.call(budget.querySelectorAll('.bud-add'), function (button) {
        button.hidden = false;
        button.addEventListener('click', function () {
            var items = button.parentNode.querySelectorAll('.bud-item');
            var line = items[items.length - 1].cloneNode(true);
            var type = line.querySelector('.bud-type');
            if (type) type.textContent = '';
            Array.prototype.forEach.call(line.querySelectorAll('input'), function (input) {
                input.name = input.name.replace(/items\[\d+\]/, 'items[' + next + ']');
                if (input.type !== 'hidden') input.value = '';
            });
            next++;
            button.parentNode.insertBefore(line, button);
            add();
            line.querySelector('input[type=text]').focus();
        });
    });
    budget.closest('form').addEventListener('input', add);
})();
