/**
 * QuickBill POS — products, categories and inventory pages.
 * File: assets/js/products.js
 * Needs: assets/js/script.js (QB); barcode-scanner.js on the product form
 *
 * Everything here is convenience only (previews, dialogs, live read-outs).
 * The PHP pages validate and save the data.
 */
(function () {
    'use strict';

    var QB = window.QB;
    if (!QB) { return; }
    var $ = function (id) { return document.getElementById(id); };

    /* ======================================================================
     * Categories: add / edit dialog
     * ====================================================================== */

    var categoryModal = $('categoryModal');
    if (categoryModal) {
        var openCategory = function (id, name, description) {
            $('categoryId').value = id || '';
            $('categoryName').value = name || '';
            $('categoryDescription').value = description || '';
            $('categoryModalTitle').textContent = id ? 'Edit category' : 'Add category';
            QB.openModal(categoryModal);
            $('categoryName').focus();
        };

        document.addEventListener('click', function (event) {
            if (event.target.closest('[data-category-new]')) {
                openCategory('', '', '');
                return;
            }
            var edit = event.target.closest('[data-category-edit]');
            if (edit) {
                openCategory(edit.getAttribute('data-id'), edit.getAttribute('data-name'), edit.getAttribute('data-description'));
            }
        });
    }

    /* ======================================================================
     * Product form
     * ====================================================================== */

    var productForm = $('productForm');
    if (productForm) {
        // ---- image preview ----
        var imageInput = $('image');
        var imagePreview = $('imagePreview');
        var imageName = $('imageName');
        var originalPreview = imagePreview ? imagePreview.innerHTML : '';
        var previewUrl = null;

        if (imageInput && imagePreview) {
            imageInput.addEventListener('change', function () {
                var file = imageInput.files && imageInput.files[0];
                if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }

                if (!file) {
                    imagePreview.innerHTML = originalPreview;
                    imageName.textContent = 'No file chosen';
                    QB.icons();
                    return;
                }
                var allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
                if (allowed.indexOf(file.type) === -1) {
                    imageInput.value = '';
                    imagePreview.innerHTML = originalPreview;
                    imageName.textContent = 'No file chosen';
                    QB.icons();
                    QB.toast('Choose a JPG, PNG, WEBP or GIF image.', 'warning');
                    return;
                }
                if (file.size > 2 * 1024 * 1024) {
                    imageInput.value = '';
                    imagePreview.innerHTML = originalPreview;
                    imageName.textContent = 'No file chosen';
                    QB.icons();
                    QB.toast('That image is larger than 2 MB. Choose a smaller one.', 'warning');
                    return;
                }
                previewUrl = URL.createObjectURL(file);
                var img = document.createElement('img');
                img.src = previewUrl;
                img.alt = 'Selected image preview';
                imagePreview.innerHTML = '';
                imagePreview.appendChild(img);
                imageName.textContent = file.name + ' · ' + Math.max(1, Math.round(file.size / 1024)) + ' KB';

                var remove = productForm.querySelector('input[name="remove_image"]');
                if (remove) { remove.checked = false; }
            });
        }

        // ---- margin read-out ----
        var cost = $('purchase_price');
        var price = $('selling_price');
        var margin = $('marginReadout');

        var showMargin = function () {
            if (!margin) { return; }
            var c = parseFloat(cost.value);
            var p = parseFloat(price.value);
            margin.classList.remove('is-negative', 'is-positive');
            if (!(p > 0) || isNaN(c)) {
                margin.textContent = '—';
                return;
            }
            var profit = p - c;
            margin.textContent = QB.money(profit.toFixed(2)) + ' (' + (profit / p * 100).toFixed(1) + '% of price)';
            margin.classList.add(profit < 0 ? 'is-negative' : 'is-positive');
        };
        if (cost && price) {
            cost.addEventListener('input', showMargin);
            price.addEventListener('input', showMargin);
            showMargin();
        }

        // ---- scan a barcode straight into the form ----
        var scanButton = $('scanBarcodeBtn');
        var barcodeInput = $('barcode');
        if (scanButton && barcodeInput) {
            scanButton.addEventListener('click', function () {
                if (!window.QBScanner) {
                    QB.toast('The scanner could not be loaded. Type the barcode instead.', 'error');
                    return;
                }
                window.QBScanner.open({ mode: 'field', target: barcodeInput });
            });

            // A USB scanner ends the code with Enter — that must not submit the half-filled form.
            barcodeInput.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    var next = $('description') || price;
                    if (next) { next.focus(); }
                }
            });
        }
    }

    /* ======================================================================
     * Inventory: stock adjustment dialog
     * ====================================================================== */

    var adjustModal = $('adjustModal');
    if (adjustModal) {
        var product = $('adjustProduct');
        var qty = $('adjustQty');
        var type = $('adjustType');
        var reasons = QB.page.adjustReasons || {};
        var labels = { add: 'Quantity to add', remove: 'Quantity to remove', set: 'Counted quantity' };

        var currentMode = function () {
            var checked = adjustModal.querySelector('input[name="mode"]:checked');
            return checked ? checked.value : 'add';
        };

        var selectedStock = function () {
            var option = product.options[product.selectedIndex];
            if (!option || option.value === '') { return null; }
            return { stock: parseInt(option.getAttribute('data-stock'), 10) || 0, unit: option.getAttribute('data-unit') || '' };
        };

        var fillReasons = function () {
            var list = reasons[currentMode()] || {};
            var previous = type.value;
            type.innerHTML = '';
            Object.keys(list).forEach(function (key) {
                var option = document.createElement('option');
                option.value = key;
                option.textContent = list[key];
                type.appendChild(option);
            });
            if (previous && list[previous]) { type.value = previous; }
        };

        var refresh = function () {
            var mode = currentMode();
            var info = selectedStock();
            var amount = parseInt(qty.value, 10);
            var result = $('adjustResult');
            var submit = adjustModal.querySelector('button[type="submit"]');

            $('adjustQtyLabel').firstChild.textContent = labels[mode] + ' ';
            qty.min = mode === 'set' ? 0 : 1;
            $('adjustCurrent').textContent = info ? 'Current stock: ' + info.stock + ' ' + info.unit : 'Current stock: —';
            result.classList.remove('is-error');
            submit.disabled = false;

            if (!info || isNaN(amount)) {
                result.textContent = 'New stock: —';
                return;
            }
            var next = mode === 'add' ? info.stock + amount : mode === 'remove' ? info.stock - amount : amount;
            if (next < 0) {
                result.textContent = 'Only ' + info.stock + ' in stock — you cannot remove ' + amount + '.';
                result.classList.add('is-error');
                submit.disabled = true;
            } else if (mode === 'set' && next === info.stock) {
                result.textContent = 'Same as the current stock — nothing to change.';
            } else {
                var delta = next - info.stock;
                result.textContent = 'New stock: ' + next + ' ' + info.unit + ' (' + (delta > 0 ? '+' : '') + delta + ')';
            }
        };

        var openAdjust = function (productId) {
            if (productId) { product.value = String(productId); }
            fillReasons();
            refresh();
            QB.openModal(adjustModal);
            (product.value ? qty : product).focus();
        };

        document.addEventListener('click', function (event) {
            var opener = event.target.closest('[data-adjust-open]');
            if (opener) { openAdjust(opener.getAttribute('data-product-id')); }
        });
        adjustModal.querySelectorAll('input[name="mode"]').forEach(function (radio) {
            radio.addEventListener('change', function () { fillReasons(); refresh(); });
        });
        product.addEventListener('change', refresh);
        qty.addEventListener('input', refresh);

        fillReasons();
        if (QB.page.adjustProductId) { openAdjust(QB.page.adjustProductId); }
    }
})();
