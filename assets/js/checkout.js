/**
 * QuickBill POS — split-payment helper for the checkout page.
 * File: assets/js/checkout.js
 * Needs: assets/js/script.js (QB)
 *
 * This script only guides the cashier (balance, change, warnings). The rules
 * are enforced again by checkout.php, which recalculates the bill from the
 * database before anything is saved.
 *
 *   UPI + Card may not exceed the bill   (only cash can be over-tendered)
 *   Cash + UPI + Card must cover the bill
 *   Change = total received − bill       (returned in cash)
 */
(function () {
    'use strict';

    var QB = window.QB;
    var form = document.getElementById('checkoutForm');
    if (!QB || !form) { return; }

    /** Money is compared in paise (integers) so 0.1 + 0.2 never causes trouble. */
    function toPaise(value) {
        var text = String(value === null || value === undefined ? '' : value).replace(/,/g, '').trim();
        if (text === '') { return 0; }
        var number = Number(text);
        return isFinite(number) ? Math.round(number * 100) : NaN;
    }
    function fromPaise(paise) { return (paise / 100).toFixed(2); }

    var total = toPaise(form.getAttribute('data-total'));
    var inputs = {
        cash: document.getElementById('payCash'),
        upi: document.getElementById('payUpi'),
        card: document.getElementById('payCard')
    };
    var quickCash = document.getElementById('quickCash');
    var received = document.getElementById('payReceived');
    var balanceRow = document.getElementById('payBalanceRow');
    var balanceLabel = document.getElementById('payBalanceLabel');
    var balance = document.getElementById('payBalance');
    var warning = document.getElementById('payWarning');
    var submit = document.getElementById('completeSale');
    var blocked = submit.getAttribute('data-blocked') === '1';

    function amounts() {
        return { cash: toPaise(inputs.cash.value), upi: toPaise(inputs.upi.value), card: toPaise(inputs.card.value) };
    }

    function refresh() {
        var a = amounts();
        var invalid = ['cash', 'upi', 'card'].filter(function (key) { return isNaN(a[key]) || a[key] < 0; });
        var message = '';

        ['cash', 'upi', 'card'].forEach(function (key) {
            var block = inputs[key].closest('.pay-method');
            if (block) { block.classList.toggle('is-used', a[key] > 0); }
        });

        var paid = invalid.length ? 0 : a.cash + a.upi + a.card;
        var cashless = invalid.length ? 0 : a.upi + a.card;
        var due = total - paid;

        received.textContent = QB.money(fromPaise(paid));
        balanceRow.classList.remove('is-paid', 'is-change');

        if (invalid.length) {
            message = 'Enter amounts as numbers of 0 or more.';
            balanceLabel.textContent = 'Balance due';
            balance.textContent = QB.money(fromPaise(total));
        } else if (cashless > total) {
            message = 'UPI and card together are more than the bill. Only cash can be more than the amount due — reduce the UPI or card amount.';
            balanceLabel.textContent = 'Over by';
            balance.textContent = QB.money(fromPaise(cashless - total));
        } else if (due > 0) {
            balanceLabel.textContent = 'Balance due';
            balance.textContent = QB.money(fromPaise(due));
            if (paid > 0) { message = 'Still ' + QB.money(fromPaise(due)) + ' short. The sale can be completed once the full amount is covered.'; }
        } else if (due === 0) {
            balanceLabel.textContent = 'Paid in full';
            balance.textContent = QB.money(0);
            balanceRow.classList.add('is-paid');
        } else {
            balanceLabel.textContent = 'Change to return';
            balance.textContent = QB.money(fromPaise(-due));
            balanceRow.classList.add('is-change');
        }

        warning.hidden = message === '';
        warning.textContent = message;

        var valid = !invalid.length && cashless <= total && due <= 0;
        submit.disabled = blocked || !valid;
        return valid;
    }

    /** "Pay balance by …" puts the amount still missing into that method. */
    function fill(method) {
        var a = amounts();
        var others = ['cash', 'upi', 'card'].reduce(function (sum, key) {
            return key === method || isNaN(a[key]) ? sum : sum + Math.max(0, a[key]);
        }, 0);
        var remaining = Math.max(0, total - others);
        inputs[method].value = remaining > 0 ? fromPaise(remaining) : '';
        refresh();
        inputs[method].focus();
        inputs[method].select();
    }

    /** Suggested cash amounts: the exact balance, then the next round notes. */
    function renderQuickCash() {
        var a = amounts();
        var cashless = (isNaN(a.upi) ? 0 : Math.max(0, a.upi)) + (isNaN(a.card) ? 0 : Math.max(0, a.card));
        var need = total - cashless;
        if (need <= 0) {
            quickCash.innerHTML = '';
            return;
        }
        var options = [need];
        [1000, 5000, 10000, 20000, 50000, 200000].forEach(function (note) {       // ₹10 … ₹2000 in paise
            var rounded = Math.ceil(need / note) * note;
            if (rounded > need && options.indexOf(rounded) === -1) { options.push(rounded); }
        });
        options.sort(function (x, y) { return x - y; });

        quickCash.innerHTML = options.slice(0, 5).map(function (amount, index) {
            return '<button type="button" data-cash="' + fromPaise(amount) + '">' +
                (index === 0 ? 'Exact ' : '') + QB.escapeHtml(QB.money(fromPaise(amount))) + '</button>';
        }).join('');
    }

    form.addEventListener('click', function (event) {
        var fillButton = event.target.closest('[data-fill]');
        if (fillButton) {
            fill(fillButton.getAttribute('data-fill'));
            renderQuickCash();
            return;
        }
        var cashButton = event.target.closest('[data-cash]');
        if (cashButton) {
            inputs.cash.value = cashButton.getAttribute('data-cash');
            refresh();
        }
    });

    ['cash', 'upi', 'card'].forEach(function (key) {
        inputs[key].addEventListener('input', function () {
            refresh();
            if (key !== 'cash') { renderQuickCash(); }
        });
    });

    form.addEventListener('submit', function (event) {
        if (blocked || !refresh()) {
            event.preventDefault();
            event.stopImmediatePropagation();
            QB.toast(blocked ? 'Fix the stock problems in the bill before completing the sale.'
                             : (warning.textContent || 'Enter the payment received to complete the sale.'), 'warning', 4500);
        }
    }, true);

    renderQuickCash();
    refresh();
})();
