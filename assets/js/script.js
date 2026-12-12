/**
 * QuickBill POS — shared front-end helpers.
 * File: assets/js/script.js
 *
 * Exposes one global object, QB, used by every page script:
 *   QB.api(url, {method, body, params})  JSON request with the CSRF header
 *   QB.toast(message, type)              small notification
 *   QB.confirm({title, message, ...})    promise-based confirmation dialog
 *   QB.openModal(el) / QB.closeModal(el)
 *   QB.money(value), QB.escapeHtml(text), QB.debounce(fn, ms), QB.icons(root)
 */
(function () {
    'use strict';

    var meta = function (name) {
        var el = document.querySelector('meta[name="' + name + '"]');
        return el ? el.getAttribute('content') : '';
    };

    var QB = {
        csrf: meta('csrf-token'),
        sessionParam: meta('session-param'),   // only set in the embedded-preview fallback
        currency: meta('currency-symbol') || '₹',
        page: window.QB_PAGE || {}
    };

    /* ---- Formatting ------------------------------------------------------ */

    /** 1234.5 -> "₹1,234.50" (Indian digit grouping). */
    QB.money = function (value) {
        var number = Number(value);
        if (!isFinite(number)) { number = 0; }
        var formatted;
        try {
            formatted = Math.abs(number).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        } catch (e) {
            formatted = Math.abs(number).toFixed(2);
        }
        return (number < 0 ? '−' : '') + QB.currency + formatted;
    };

    /** Escape text before putting it into innerHTML. */
    QB.escapeHtml = function (text) {
        return String(text === null || text === undefined ? '' : text).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ch];
        });
    };

    QB.debounce = function (fn, wait) {
        var timer;
        return function () {
            var context = this, args = arguments;
            clearTimeout(timer);
            timer = setTimeout(function () { fn.apply(context, args); }, wait);
        };
    };

    /** Turn <i data-lucide="..."> placeholders into SVG icons. */
    QB.icons = function () {
        if (window.lucide && typeof window.lucide.createIcons === 'function') {
            window.lucide.createIcons();
        }
    };

    /** Soft colours for letter avatars: <span data-hue="3">. */
    QB.hues = function (root) {
        (root || document).querySelectorAll('[data-hue]').forEach(function (el) {
            var seed = parseInt(el.getAttribute('data-hue'), 10) || 0;
            el.style.setProperty('--h', String((262 + seed * 47) % 360));
        });
    };

    /* ---- JSON API -------------------------------------------------------- */

    /**
     * Resolves with the parsed JSON body. Rejects with an Error that carries
     * .status and .data (the JSON error body, when there is one).
     */
    QB.api = function (url, options) {
        options = options || {};
        var method = (options.method || 'GET').toUpperCase();
        if (options.params) {
            var query = new URLSearchParams();
            Object.keys(options.params).forEach(function (key) {
                var value = options.params[key];
                if (value !== undefined && value !== null && value !== '') { query.append(key, value); }
            });
            var qs = query.toString();
            if (qs) { url += (url.indexOf('?') === -1 ? '?' : '&') + qs; }
        }
        if (QB.sessionParam) { url += (url.indexOf('?') === -1 ? '?' : '&') + QB.sessionParam; }
        var init = {
            method: method,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        };
        if (method !== 'GET') {
            init.headers['Content-Type'] = 'application/json';
            init.headers['X-CSRF-Token'] = QB.csrf;
            init.body = JSON.stringify(options.body || {});
        }
        if (options.signal) { init.signal = options.signal; }

        return fetch(url, init).then(function (response) {
            return response.text().then(function (text) {
                var data = null;
                try { data = text ? JSON.parse(text) : null; } catch (e) { data = null; }

                if (response.status === 401) {
                    // Session expired: go back to the login page.
                    window.location.href = 'login.php';
                    var expired = new Error('Your session has expired. Please sign in again.');
                    expired.status = 401;
                    throw expired;
                }
                if (!response.ok || !data || data.ok === false) {
                    var error = new Error((data && data.message) || 'Something went wrong. Please try again.');
                    error.status = response.status;
                    error.data = data;
                    throw error;
                }
                return data;
            });
        }, function () {
            var offline = new Error('Could not reach the server. Check the connection and try again.');
            offline.status = 0;
            throw offline;
        });
    };

    /* ---- Toasts ---------------------------------------------------------- */

    var toastIcons = { success: 'circle-check', error: 'circle-alert', warning: 'triangle-alert', info: 'info' };

    QB.toast = function (message, type, duration) {
        var stack = document.getElementById('toastStack');
        if (!stack || !message) { return; }
        type = toastIcons[type] ? type : 'info';
        var toast = document.createElement('div');
        toast.className = 'toast toast-' + type;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        toast.innerHTML = '<i data-lucide="' + toastIcons[type] + '"></i><div>' + QB.escapeHtml(message) + '</div>';
        stack.appendChild(toast);
        QB.icons();
        while (stack.children.length > 4) { stack.removeChild(stack.firstChild); }
        setTimeout(function () {
            toast.classList.add('is-leaving');
            setTimeout(function () { toast.remove(); }, 220);
        }, duration || (type === 'error' ? 5200 : 3000));
    };

    /* ---- Modals ---------------------------------------------------------- */

    var openModals = [];

    QB.openModal = function (modal) {
        if (!modal || !modal.hidden) { return; }
        modal.hidden = false;
        openModals.push(modal);
        document.body.classList.add('modal-open');
        var focusTarget = modal.querySelector('[autofocus], [data-autofocus]') ||
            modal.querySelector('.modal-body input:not([type="hidden"]):not([disabled]), .modal-body select, .modal-body textarea');
        if (focusTarget && !modal.hasAttribute('data-no-autofocus')) {
            setTimeout(function () { try { focusTarget.focus({ preventScroll: true }); } catch (e) { focusTarget.focus(); } }, 60);
        }
        modal.dispatchEvent(new CustomEvent('qb:modal-open'));
    };

    QB.closeModal = function (modal) {
        if (!modal || modal.hidden) { return; }
        modal.hidden = true;
        openModals = openModals.filter(function (m) { return m !== modal; });
        if (!openModals.length) { document.body.classList.remove('modal-open'); }
        modal.dispatchEvent(new CustomEvent('qb:modal-close'));
    };

    QB.isModalOpen = function () { return openModals.length > 0; };

    document.addEventListener('click', function (event) {
        var closer = event.target.closest('[data-modal-close]');
        if (closer) {
            QB.closeModal(closer.closest('.modal'));
            return;
        }
        // Click on the dark backdrop closes the dialog (unless it asks not to).
        if (event.target.classList && event.target.classList.contains('modal') && !event.target.hasAttribute('data-static')) {
            QB.closeModal(event.target);
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && openModals.length) {
            var top = openModals[openModals.length - 1];
            if (!top.hasAttribute('data-static')) {
                event.preventDefault();
                QB.closeModal(top);
            }
        }
    });

    /* ---- Confirmation dialog (works inside embedded previews too) --------- */

    var confirmModal = null;
    var confirmResolve = null;

    function buildConfirm() {
        confirmModal = document.createElement('div');
        confirmModal.className = 'modal';
        confirmModal.id = 'confirmModal';
        confirmModal.hidden = true;
        confirmModal.setAttribute('data-no-autofocus', '');
        confirmModal.innerHTML =
            '<div class="modal-dialog modal-sm" role="alertdialog" aria-modal="true" aria-labelledby="confirmTitle">' +
            '<div class="modal-head"><h2 id="confirmTitle"></h2>' +
            '<button type="button" class="icon-btn" data-modal-close aria-label="Close"><i data-lucide="x"></i></button></div>' +
            '<div class="modal-body"><p class="confirm-text" id="confirmText"></p></div>' +
            '<div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close id="confirmCancel">Cancel</button>' +
            '<button type="button" class="btn" id="confirmOk"></button></div></div>';
        document.body.appendChild(confirmModal);
        QB.icons();

        confirmModal.querySelector('#confirmOk').addEventListener('click', function () {
            var resolve = confirmResolve;
            confirmResolve = null;
            QB.closeModal(confirmModal);
            if (resolve) { resolve(true); }
        });
        confirmModal.addEventListener('qb:modal-close', function () {
            if (confirmResolve) {
                var resolve = confirmResolve;
                confirmResolve = null;
                resolve(false);
            }
        });
    }

    /** QB.confirm({title, message, confirmLabel, danger}).then(function (yes) { ... }) */
    QB.confirm = function (options) {
        if (!confirmModal) { buildConfirm(); }
        options = options || {};
        confirmModal.querySelector('#confirmTitle').textContent = options.title || 'Are you sure?';
        confirmModal.querySelector('#confirmText').textContent = options.message || '';
        var ok = confirmModal.querySelector('#confirmOk');
        ok.textContent = options.confirmLabel || 'Confirm';
        ok.className = 'btn ' + (options.danger === false ? 'btn-primary' : 'btn-danger');
        confirmModal.querySelector('#confirmCancel').textContent = options.cancelLabel || 'Cancel';
        return new Promise(function (resolve) {
            confirmResolve = resolve;
            QB.openModal(confirmModal);
            setTimeout(function () { ok.focus(); }, 60);
        });
    };

    // <form data-confirm="Question?" data-confirm-label="Delete"> asks before it submits.
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm') || form.dataset.confirmed === '1') {
            return;
        }
        event.preventDefault();
        QB.confirm({
            title: form.getAttribute('data-confirm-title') || 'Please confirm',
            message: form.getAttribute('data-confirm'),
            confirmLabel: form.getAttribute('data-confirm-label') || 'Confirm'
        }).then(function (yes) {
            if (yes) {
                form.dataset.confirmed = '1';
                form.submit();
            }
        });
    });

    /* ---- Small page behaviours ------------------------------------------- */

    document.addEventListener('click', function (event) {
        var close = event.target.closest('.alert-close');
        if (close) {
            var alert = close.closest('.alert');
            if (alert) { alert.remove(); }
        }
    });

    document.addEventListener('change', function (event) {
        if (event.target.matches && event.target.matches('select[data-autosubmit]') && event.target.form) {
            event.target.form.submit();
        }
    });

    // Stop double submits of ordinary forms (double-click on "Save").
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || form.method.toLowerCase() !== 'post') { return; }
        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }
        form.dataset.submitting = '1';
        setTimeout(function () { delete form.dataset.submitting; }, 4000);
    });

    document.addEventListener('DOMContentLoaded', function () {
        QB.icons();
        QB.hues();

        // Success messages fade away on their own; errors stay until dismissed.
        document.querySelectorAll('.alert-success[data-dismissible]').forEach(function (alert) {
            setTimeout(function () {
                alert.style.transition = 'opacity .4s';
                alert.style.opacity = '0';
                setTimeout(function () { alert.remove(); }, 420);
            }, 6000);
        });
    });

    window.QB = QB;
})();
