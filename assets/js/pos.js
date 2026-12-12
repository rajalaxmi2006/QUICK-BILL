/**
 * QuickBill POS — billing counter.
 * File: assets/js/pos.js
 * Needs: assets/js/script.js (QB) and assets/js/barcode-scanner.js (QBScanner)
 *
 * The browser never calculates money. Every cart change is sent to api/cart.php
 * and the bill is redrawn from the totals the server sends back.
 */
(function () {
    'use strict';

    var QB = window.QB;
    if (!QB || !document.getElementById('pos')) { return; }
    var esc = QB.escapeHtml;
    var $ = function (id) { return document.getElementById(id); };

    var grid = $('productGrid');
    var gridInfo = $('gridInfo');
    var search = $('posSearch');
    var chips = $('categoryChips');
    var cartPanel = $('cartPanel');
    var cartLines = $('cartLines');

    var view = {
        products: [],
        category: '',
        query: '',
        request: null,      // AbortController of the running product search
        cart: QB.page.cart || { items: [], totals: {}, issues: [], can_checkout: false },
        lastAddedId: null
    };

    /* ======================================================================
     * Product grid
     * ====================================================================== */

    function qtyInCart(productId) {
        var qty = 0;
        (view.cart.items || []).forEach(function (item) {
            if (Number(item.product_id) === Number(productId)) { qty = Number(item.quantity); }
        });
        return qty;
    }

    function tileHtml(p) {
        var inCart = qtyInCart(p.id);
        var stock = Number(p.stock_qty);
        var cls = 'tile' + (p.stock_status === 'out' ? ' is-out' : p.stock_status === 'low' ? ' is-low' : '') + (inCart ? ' in-cart' : '');
        var media = p.image_url
            ? '<img src="' + esc(p.image_url) + '" alt="" loading="lazy">'
            : '<span class="thumb-fallback" data-hue="' + esc(p.category_id || 0) + '">' + esc(String(p.name).trim().charAt(0).toUpperCase()) + '</span>';
        var stockText = stock <= 0 ? 'Out of stock' : (p.stock_status === 'low' ? 'Only ' + stock + ' left' : stock + ' in stock');

        return '<button type="button" class="' + cls + '" data-id="' + p.id + '"' + (stock <= 0 ? ' aria-disabled="true"' : '') +
                 ' title="' + esc(p.name) + '">' +
                 '<span class="tile-media">' + media + (inCart ? '<span class="tile-qty">' + inCart + '</span>' : '') + '</span>' +
                 '<span class="tile-name">' + esc(p.name) + '</span>' +
                 '<span class="tile-meta">' + esc(p.sku) + (p.brand ? ' · ' + esc(p.brand) : '') + '</span>' +
                 '<span class="tile-foot"><span class="tile-price">' + esc(QB.money(p.selling_price)) + '</span>' +
                 '<span class="tile-stock">' + esc(stockText) + '</span></span>' +
               '</button>';
    }

    function renderGrid(total) {
        if (!view.products.length) {
            var looksLikeCode = isCodeLike(view.query);
            grid.innerHTML =
                '<div class="empty">' +
                  '<i data-lucide="' + (view.query ? 'search-x' : 'package-open') + '"></i>' +
                  '<h3>' + (view.query ? 'No product matches “' + esc(view.query) + '”' : 'No products here yet') + '</h3>' +
                  '<p>' + (looksLikeCode
                      ? 'It looks like a barcode that is not in your list. Look it up online or save it as a new product.'
                      : (view.query ? 'Check the spelling, or scan the product\'s barcode to add it.' : 'Add products, or scan any barcode to create one on the spot.')) + '</p>' +
                  (looksLikeCode
                      ? '<button type="button" class="btn btn-scan" data-lookup="' + esc(view.query) + '"><i data-lucide="scan-search"></i>Look up ' + esc(view.query) + '</button>'
                      : '') +
                '</div>';
            gridInfo.textContent = '';
        } else {
            grid.innerHTML = view.products.map(tileHtml).join('');
            gridInfo.textContent = total > view.products.length
                ? 'Showing ' + view.products.length + ' of ' + total + ' products — type to narrow the list.'
                : view.products.length + (view.products.length === 1 ? ' product' : ' products');
        }
        QB.icons();
        QB.hues(grid);
    }

    function loadProducts() {
        if (view.request) { view.request.abort(); }
        var controller = window.AbortController ? new AbortController() : null;
        view.request = controller;
        var params = { q: view.query, limit: 60 };
        if (view.category) { params.category_id = view.category; }

        return QB.api('api/product_search.php', { params: params, signal: controller ? controller.signal : undefined })
            .then(function (data) {
                view.products = data.products || [];
                renderGrid(Number(data.total) || 0);
                return view.products;
            })
            .catch(function (error) {
                if (controller && controller.signal.aborted) { return null; }   // replaced by a newer search
                grid.innerHTML = '<div class="empty"><i data-lucide="wifi-off"></i><h3>Products could not be loaded</h3><p>' +
                    esc(error.message) + '</p><button type="button" class="btn btn-secondary" data-reload><i data-lucide="rotate-cw"></i>Try again</button></div>';
                gridInfo.textContent = '';
                QB.icons();
                return null;
            });
    }

    /** "8901234567890" or "QB-LED-9W": one word, 6+ characters, with a digit. */
    function isCodeLike(text) {
        return typeof text === 'string' && text.length >= 6 && !/\s/.test(text) && /\d/.test(text);
    }

    function findProduct(id) {
        for (var i = 0; i < view.products.length; i++) {
            if (Number(view.products[i].id) === Number(id)) { return view.products[i]; }
        }
        return null;
    }

    grid.addEventListener('click', function (event) {
        var lookup = event.target.closest('[data-lookup]');
        if (lookup) {
            window.QBScanner.lookup(lookup.getAttribute('data-lookup'), '');
            return;
        }
        if (event.target.closest('[data-reload]')) { loadProducts(); return; }

        var tile = event.target.closest('.tile[data-id]');
        if (!tile) { return; }
        var product = findProduct(tile.getAttribute('data-id'));
        if (product && Number(product.stock_qty) <= 0) {
            QB.toast('“' + product.name + '” is out of stock. Add stock in Inventory first.', 'warning');
            return;
        }
        addToCart(tile.getAttribute('data-id'), 1);
    });

    chips.addEventListener('click', function (event) {
        var chip = event.target.closest('.chip-btn');
        if (!chip) { return; }
        chips.querySelectorAll('.chip-btn').forEach(function (button) {
            button.classList.toggle('is-active', button === chip);
            button.setAttribute('aria-selected', button === chip ? 'true' : 'false');
        });
        view.category = chip.getAttribute('data-category') || '';
        loadProducts();
    });

    var searchDebounced = QB.debounce(function () {
        var text = search.value.trim();
        if (text === view.query) { return; }   // already loaded (e.g. Enter was pressed)
        view.query = text;
        loadProducts();
    }, 220);
    search.addEventListener('input', searchDebounced);

    /**
     * Enter in the search box behaves like a scan: an exact barcode / SKU match
     * (or the only result) goes on the bill; an unknown code opens the lookup.
     */
    search.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter') { return; }
        event.preventDefault();
        var text = search.value.trim();
        if (text === '') { return; }
        view.query = text;

        loadProducts().then(function (products) {
            if (products === null) { return; }
            var lower = text.toLowerCase();
            var exact = products.filter(function (p) {
                return (p.barcode && p.barcode.toLowerCase() === lower) || (p.sku && p.sku.toLowerCase() === lower);
            });
            var pick = exact.length === 1 ? exact[0] : (products.length === 1 ? products[0] : null);

            if (pick) {
                if (Number(pick.stock_qty) <= 0) {
                    QB.toast('“' + pick.name + '” is out of stock.', 'warning');
                    return;
                }
                addToCart(pick.id, 1).then(function () {
                    search.value = '';
                    view.query = '';
                    loadProducts();
                });
            } else if (isCodeLike(text) && (products.length === 0 || /^\d{6,}$/.test(text))) {
                // Could be a UPC/EAN stored in its other spelling, or a brand-new barcode:
                // the lookup API resolves both.
                search.value = '';
                view.query = '';
                loadProducts();
                window.QBScanner.lookup(text, '');
            }
        });
    });

    /* ======================================================================
     * Cart
     * ====================================================================== */

    function lineHtml(item) {
        var issue = item.exceeds_stock;
        var meta = issue
            ? (Number(item.stock_qty) > 0 ? 'Only ' + item.stock_qty + ' in stock' : 'Out of stock')
            : esc(QB.money(item.unit_price)) + ' × ' + item.quantity + (Number(item.gst_percent) > 0 ? ' · GST ' + Number(item.gst_percent) + '%' : '');
        return '<div class="cart-line' + (issue ? ' has-issue' : '') + (Number(item.product_id) === Number(view.lastAddedId) ? ' is-new' : '') +
                 '" data-id="' + item.product_id + '">' +
                 '<div><span class="cart-line-name">' + esc(item.name) + '</span><span class="cart-line-meta">' + meta + '</span></div>' +
                 '<button type="button" class="icon-btn danger cart-line-remove" data-remove aria-label="Remove ' + esc(item.name) + '"><i data-lucide="x"></i></button>' +
                 '<div class="stepper">' +
                   '<button type="button" data-step="-1" aria-label="Decrease quantity"><i data-lucide="minus"></i></button>' +
                   '<input type="number" value="' + item.quantity + '" min="0" max="9999" step="1" inputmode="numeric" aria-label="Quantity of ' + esc(item.name) + '">' +
                   '<button type="button" data-step="1" aria-label="Increase quantity"><i data-lucide="plus"></i></button>' +
                 '</div>' +
                 '<span class="cart-line-total">' + esc(QB.money(item.line_subtotal)) + '</span>' +
               '</div>';
    }

    function renderCart() {
        var cart = view.cart;
        var items = cart.items || [];
        var totals = cart.totals || {};
        var hasItems = items.length > 0;
        var qty = Number(totals.total_qty) || 0;
        var countText = hasItems ? items.length + (items.length === 1 ? ' line' : ' lines') + ' · ' + qty + (qty === 1 ? ' item' : ' items') : 'No items';

        cartLines.innerHTML = hasItems
            ? items.slice().reverse().map(lineHtml).join('')
            : '<div class="cart-empty"><i data-lucide="shopping-basket"></i><strong>The bill is empty</strong>' +
              '<p>Scan a barcode, search, or tap a product to start.</p></div>';

        $('cartCount').textContent = countText;
        $('fabCount').textContent = qty + (qty === 1 ? ' item' : ' items');
        $('fabTotal').textContent = hasItems ? QB.money(totals.total) : '—';

        var issues = cart.issues || [];
        var issueBox = $('cartIssues');
        issueBox.hidden = issues.length === 0;
        issueBox.innerHTML = issues.length
            ? '<strong><i data-lucide="triangle-alert"></i>Fix before charging</strong><ul>' +
              issues.map(function (text) { return '<li>' + esc(text) + '</li>'; }).join('') + '</ul>'
            : '';

        $('sumSubtotal').textContent = hasItems ? QB.money(totals.subtotal) : '—';
        $('sumDiscount').textContent = Number(totals.discount_amount) > 0 ? '− ' + QB.money(totals.discount_amount) : '—';
        $('sumGstLabel').textContent = cart.prices_include_gst ? 'GST (included)' : 'GST';
        $('sumGst').textContent = hasItems ? QB.money(totals.gst_amount) : '—';
        $('sumTotal').textContent = hasItems ? QB.money(totals.total) : '—';

        // Discount inputs mirror the server unless the cashier is typing in them.
        var typeSelect = $('discountType');
        var valueInput = $('discountValue');
        if (document.activeElement !== valueInput && document.activeElement !== typeSelect) {
            var type = totals.discount_input_type || 'none';
            typeSelect.value = type;
            valueInput.disabled = type === 'none';
            valueInput.value = type === 'none' || !(Number(totals.discount_input_value) > 0) ? '' : Number(totals.discount_input_value);
        }

        var customer = $('customerName');
        if (document.activeElement !== customer) { customer.value = cart.customer_name || ''; }

        var charge = $('chargeBtn');
        var ready = hasItems && cart.can_checkout;
        charge.classList.toggle('is-disabled', !ready);
        charge.setAttribute('aria-disabled', ready ? 'false' : 'true');
        charge.tabIndex = ready ? 0 : -1;
        $('chargeTotal').textContent = hasItems ? QB.money(totals.total) : '';
        $('holdBill').disabled = !hasItems;
        $('clearCart').disabled = !hasItems;

        QB.icons();
        view.lastAddedId = null;

        // Keep the "in bill" badges on the tiles in step with the cart.
        grid.querySelectorAll('.tile[data-id]').forEach(function (tile) {
            var inCart = qtyInCart(tile.getAttribute('data-id'));
            var badge = tile.querySelector('.tile-qty');
            tile.classList.toggle('in-cart', inCart > 0);
            if (inCart > 0) {
                if (!badge) {
                    badge = document.createElement('span');
                    badge.className = 'tile-qty';
                    tile.querySelector('.tile-media').appendChild(badge);
                }
                badge.textContent = inCart;
            } else if (badge) {
                badge.remove();
            }
        });
    }

    function setHeldCount(count) {
        var pill = $('heldCount');
        count = Number(count) || 0;
        pill.textContent = count;
        pill.hidden = count === 0;
    }

    function applyCart(cart, heldCount) {
        if (cart) { view.cart = cart; }
        if (heldCount !== undefined) { setHeldCount(heldCount); }
        renderCart();
    }

    function bumpFab() {
        var fab = $('openCart');
        fab.classList.remove('is-bump');
        void fab.offsetWidth;
        fab.classList.add('is-bump');
    }

    /** Send one cart change; the reply (success or failure) always carries the real cart. */
    function cartAction(body, options) {
        options = options || {};
        return QB.api('api/cart.php', { method: 'POST', body: body }).then(function (data) {
            applyCart(data.cart, data.held_count);
            if (options.toast) { QB.toast(data.message, 'success', 2200); }
            return data;
        }).catch(function (error) {
            if (error.data && error.data.cart) { applyCart(error.data.cart, error.data.held_count); }
            QB.toast(error.message, 'warning', 4500);
            return null;
        });
    }

    function addToCart(productId, quantity) {
        view.lastAddedId = productId;
        return cartAction({ action: 'add', product_id: productId, quantity: quantity || 1 }).then(function (data) {
            if (data) { bumpFab(); }
            return data;
        });
    }

    cartLines.addEventListener('click', function (event) {
        var line = event.target.closest('.cart-line');
        if (!line) { return; }
        var id = line.getAttribute('data-id');

        if (event.target.closest('[data-remove]')) {
            cartAction({ action: 'remove', product_id: id });
            return;
        }
        var step = event.target.closest('[data-step]');
        if (step) {
            var input = line.querySelector('input');
            var next = Math.max(0, (parseInt(input.value, 10) || 0) + Number(step.getAttribute('data-step')));
            cartAction({ action: 'update', product_id: id, quantity: next });
        }
    });

    cartLines.addEventListener('change', function (event) {
        if (event.target.tagName !== 'INPUT') { return; }
        var line = event.target.closest('.cart-line');
        var quantity = parseInt(event.target.value, 10);
        if (isNaN(quantity) || quantity < 0) {
            renderCart();
            return;
        }
        cartAction({ action: 'update', product_id: line.getAttribute('data-id'), quantity: quantity });
    });

    cartLines.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target.tagName === 'INPUT') { event.target.blur(); }
    });

    /* ---------- discount ---------- */
    var discountType = $('discountType');
    var discountValue = $('discountValue');

    function sendDiscount() {
        var type = discountType.value;
        var value = discountValue.value.trim();
        if (type === 'none' || value === '' || !(Number(value) > 0)) {
            return cartAction({ action: 'discount', type: 'none', value: 0 });
        }
        return cartAction({ action: 'discount', type: type, value: value });
    }

    discountType.addEventListener('change', function () {
        discountValue.disabled = discountType.value === 'none';
        if (discountType.value === 'none') {
            discountValue.value = '';
        } else {
            discountValue.max = discountType.value === 'percent' ? 100 : '';
            discountValue.focus();
        }
        sendDiscount();
    });
    discountValue.addEventListener('input', QB.debounce(sendDiscount, 350));
    discountValue.addEventListener('blur', function () { setTimeout(renderCart, 400); });

    /* ---------- customer ---------- */
    $('customerName').addEventListener('change', function () {
        QB.api('api/cart.php', { method: 'POST', body: { action: 'customer', name: this.value } })
            .then(function (data) { view.cart = data.cart; })
            .catch(function (error) { QB.toast(error.message, 'warning'); });
    });

    /* ---------- clear ---------- */
    $('clearCart').addEventListener('click', function () {
        if (!(view.cart.items || []).length) { return; }
        QB.confirm({
            title: 'Clear this bill?',
            message: 'All ' + view.cart.items.length + ' line(s) will be removed from the current bill. Stock is not affected.',
            confirmLabel: 'Clear bill',
            danger: true
        }).then(function (yes) {
            if (yes) { cartAction({ action: 'clear' }, { toast: true }); }
        });
    });

    /* ---------- charge ---------- */
    $('chargeBtn').addEventListener('click', function (event) {
        if (this.classList.contains('is-disabled')) {
            event.preventDefault();
            QB.toast((view.cart.items || []).length ? 'Fix the stock problems in the bill before charging.' : 'Add at least one product to the bill.', 'warning');
        }
    });

    /* ---------- mobile cart drawer ---------- */
    $('openCart').addEventListener('click', function () {
        cartPanel.classList.add('is-open');
        document.body.classList.add('cart-open');
    });
    $('closeCart').addEventListener('click', function () {
        cartPanel.classList.remove('is-open');
        document.body.classList.remove('cart-open');
    });

    /* ======================================================================
     * Hold / retrieve bills
     * ====================================================================== */

    var holdModal = $('holdModal');
    var heldModal = $('heldModal');
    var heldList = $('heldList');

    $('holdBill').addEventListener('click', function () {
        if (!(view.cart.items || []).length) {
            QB.toast('The bill is empty — there is nothing to hold.', 'warning');
            return;
        }
        $('holdNote').value = '';
        QB.openModal(holdModal);
    });

    $('holdForm').addEventListener('submit', function (event) {
        event.preventDefault();
        var button = this.querySelector('button[type="submit"]');
        button.disabled = true;
        QB.api('api/held_bills.php', { method: 'POST', body: { action: 'hold', note: $('holdNote').value } })
            .then(function (data) {
                QB.closeModal(holdModal);
                applyCart(data.cart, data.held_count);
                QB.toast(data.message, 'success');
            })
            .catch(function (error) {
                if (error.data && error.data.cart) { applyCart(error.data.cart); }
                QB.toast(error.message, 'error', 5000);
            })
            .then(function () { button.disabled = false; });
    });

    function renderHeld(bills) {
        if (!bills || !bills.length) {
            heldList.innerHTML = '<div class="empty"><i data-lucide="pause-circle"></i><h3>No held bills</h3>' +
                '<p>Use <strong>Hold</strong> to park the current bill and serve the next customer.</p></div>';
        } else {
            heldList.innerHTML = '<div class="held-list">' + bills.map(function (bill) {
                var lines = Number(bill.line_count);
                var details = [bill.created_at, bill.held_by ? 'by ' + bill.held_by : '', lines + (lines === 1 ? ' line' : ' lines') + ', ' + bill.total_qty + ' item(s)']
                    .filter(Boolean).map(esc).join(' · ');
                return '<div class="held-item" data-id="' + bill.id + '">' +
                         '<div><h3>' + esc(bill.reference) + (bill.customer_name ? ' <span class="chip">' + esc(bill.customer_name) + '</span>' : '') + '</h3>' +
                         '<p>' + details + '</p>' +
                         (bill.preview ? '<p>' + esc(bill.preview) + '</p>' : '') +
                         (bill.note ? '<p><em>“' + esc(bill.note) + '”</em></p>' : '') + '</div>' +
                         '<div class="held-total">' + esc(QB.money(bill.total)) + '</div>' +
                         '<div class="held-actions">' +
                           '<button type="button" class="btn btn-danger-ghost btn-sm" data-held-delete><i data-lucide="trash-2"></i>Discard</button>' +
                           '<button type="button" class="btn btn-primary btn-sm" data-held-retrieve><i data-lucide="play"></i>Retrieve</button>' +
                         '</div>' +
                       '</div>';
            }).join('') + '</div>';
        }
        QB.icons();
    }

    function loadHeld() {
        heldList.innerHTML = '<div class="scan-loading"><div class="spinner"></div><p>Loading held bills…</p></div>';
        QB.api('api/held_bills.php').then(function (data) {
            renderHeld(data.bills);
            setHeldCount((data.bills || []).length);
        }).catch(function (error) {
            heldList.innerHTML = '<div class="empty"><i data-lucide="wifi-off"></i><h3>Held bills could not be loaded</h3><p>' + esc(error.message) + '</p></div>';
            QB.icons();
        });
    }

    $('openHeld').addEventListener('click', function () {
        QB.openModal(heldModal);
        loadHeld();
    });

    function retrieveHeld(id, replace) {
        QB.api('api/held_bills.php', { method: 'POST', body: { action: 'retrieve', id: id, replace: !!replace } })
            .then(function (data) {
                QB.closeModal(heldModal);
                applyCart(data.cart, data.held_count);
                QB.toast(data.message, (data.cart.issues || []).length ? 'warning' : 'success', 4500);
                if (window.matchMedia('(max-width: 1023px)').matches) {
                    cartPanel.classList.add('is-open');
                    document.body.classList.add('cart-open');
                }
            })
            .catch(function (error) {
                if (error.status === 409 && error.data && error.data.needs_confirm) {
                    QB.confirm({
                        title: 'Replace the current bill?',
                        message: error.message,
                        confirmLabel: 'Replace bill',
                        danger: true
                    }).then(function (yes) { if (yes) { retrieveHeld(id, true); } });
                    return;
                }
                if (error.data && error.data.bills) { renderHeld(error.data.bills); }
                QB.toast(error.message, 'error', 5000);
            });
    }

    heldList.addEventListener('click', function (event) {
        var item = event.target.closest('.held-item');
        if (!item) { return; }
        var id = item.getAttribute('data-id');

        if (event.target.closest('[data-held-retrieve]')) {
            retrieveHeld(id, false);
        } else if (event.target.closest('[data-held-delete]')) {
            QB.confirm({
                title: 'Discard this held bill?',
                message: 'The held bill will be deleted. Stock is not affected because held bills are not sales.',
                confirmLabel: 'Discard',
                danger: true
            }).then(function (yes) {
                if (!yes) { return; }
                QB.api('api/held_bills.php', { method: 'POST', body: { action: 'delete', id: id } })
                    .then(function (data) {
                        renderHeld(data.bills);
                        setHeldCount(data.held_count);
                        QB.toast(data.message, 'success');
                    })
                    .catch(function (error) {
                        if (error.data && error.data.bills) { renderHeld(error.data.bills); }
                        QB.toast(error.message, 'error');
                    });
            });
        }
    });

    /* ======================================================================
     * Scanner integration
     * ====================================================================== */

    $('openScanner').addEventListener('click', function () {
        window.QBScanner.open({ mode: 'pos' });
    });

    // The scanner changed the bill (scan added a product, quantity edited ...).
    document.addEventListener('qb:cart', function (event) {
        if (!event.detail) { return; }
        var before = Number((view.cart.totals || {}).total_qty) || 0;
        view.cart = event.detail;
        renderCart();
        if ((Number((view.cart.totals || {}).total_qty) || 0) > before) { bumpFab(); }
    });

    // A product was created from a scanned barcode: show it in the grid.
    document.addEventListener('qb:product-created', function () { loadProducts(); });

    /**
     * USB / Bluetooth barcode scanners "type" the code very fast and press Enter.
     * When no input has the focus, collect those keystrokes and treat them as a scan.
     */
    var wedge = { buffer: '', last: 0 };
    document.addEventListener('keydown', function (event) {
        if (event.ctrlKey || event.altKey || event.metaKey) { return; }

        if (event.key === 'F2') { event.preventDefault(); if (!QB.isModalOpen()) { search.focus(); search.select(); } return; }
        if (event.key === 'F4') { event.preventDefault(); if (!QB.isModalOpen()) { window.QBScanner.open({ mode: 'pos' }); } return; }
        if (event.key === 'F9') {
            event.preventDefault();
            if (!QB.isModalOpen()) { $('chargeBtn').click(); }
            return;
        }

        var target = event.target;
        var typing = target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT' || target.isContentEditable);
        if (typing) { wedge.buffer = ''; return; }

        var now = Date.now();
        if (now - wedge.last > 80) { wedge.buffer = ''; }
        wedge.last = now;

        if (event.key === 'Enter') {
            var code = wedge.buffer;
            wedge.buffer = '';
            if (code.length >= 4) {
                event.preventDefault();
                if (window.QBScanner.isOpen()) {
                    window.QBScanner.lookup(code, '');
                } else if (!QB.isModalOpen()) {
                    scanWithoutDialog(code);
                }
            }
        } else if (event.key.length === 1) {
            wedge.buffer += event.key;
        }
    });

    /**
     * Hardware-scanner path: known products go on the bill without opening any
     * dialog (fast checkout); unknown codes open the scanner's review form.
     */
    function scanWithoutDialog(code) {
        QB.api('api/barcode_lookup.php', { params: { code: code } }).then(function (data) {
            if (data.status === 'local') {
                if (Number(data.product.stock_qty) <= 0) {
                    QB.toast('“' + data.product.name + '” is out of stock.', 'warning');
                    return;
                }
                addToCart(data.product.id, 1).then(function (result) {
                    if (result) { QB.toast(data.product.name + ' added', 'success', 1600); }
                });
            } else {
                window.QBScanner.lookup(code, '');
            }
        }).catch(function (error) {
            QB.toast(error.message, 'warning', 4500);
        });
    }

    /* ======================================================================
     * Start
     * ====================================================================== */

    setHeldCount(QB.page.heldCount);
    renderCart();
    loadProducts();

    // The bill may have changed in another tab or after "back" from checkout.
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) { return; }
        QB.api('api/cart.php').then(function (data) { applyCart(data.cart, data.held_count); }).catch(function () { /* keep what we have */ });
        loadProducts();
    });
})();
