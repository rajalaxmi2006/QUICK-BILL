<?php
/**
 * QuickBill POS — billing counter.
 * File: pos.php
 *
 * The page is rendered by PHP; the product grid, cart and scanner are driven by
 * assets/js/pos.js and assets/js/barcode-scanner.js through the JSON APIs in
 * /api. All prices and totals shown here come from the server.
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$categories = $pdo->query(
    'SELECT c.id, c.name, COUNT(p.id) AS product_count
     FROM categories c LEFT JOIN products p ON p.category_id = c.id
     GROUP BY c.id, c.name ORDER BY c.name'
)->fetchAll();

$pageTitle = 'POS Billing';
$pageSubtitle = 'Scan, search or tap products to build the bill';
$activeNav = 'pos';
$bodyClass = 'page-pos';
require __DIR__ . '/includes/header.php';
?>

<div class="pos" id="pos">
    <!-- ================= Catalog ================= -->
    <section class="pos-catalog" aria-label="Products">
        <div class="pos-searchbar">
            <div class="input-icon pos-search">
                <i data-lucide="search"></i>
                <input type="search" id="posSearch" placeholder="Search name, SKU or barcode · Enter adds an exact match"
                       autocomplete="off" spellcheck="false" maxlength="128" aria-label="Search products">
                <kbd class="kbd-hint">F2</kbd>
            </div>
            <button type="button" class="btn btn-scan" id="openScanner">
                <i data-lucide="scan-barcode"></i><span>Scan barcode</span>
            </button>
        </div>

        <div class="chip-row" id="categoryChips" role="tablist" aria-label="Categories">
            <button type="button" class="chip-btn is-active" data-category="" role="tab" aria-selected="true">All products</button>
            <?php foreach ($categories as $category): ?>
                <?php if ((int) $category['product_count'] > 0): ?>
                    <button type="button" class="chip-btn" data-category="<?= (int) $category['id'] ?>" role="tab" aria-selected="false">
                        <?= e($category['name']) ?>
                    </button>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <div class="pos-grid" id="productGrid" aria-live="polite">
            <?php for ($i = 0; $i < 8; $i++): ?>
                <div class="tile tile-skeleton" aria-hidden="true"></div>
            <?php endfor; ?>
        </div>
        <p class="pos-grid-info muted small" id="gridInfo"></p>
    </section>

    <!-- ================= Cart ================= -->
    <aside class="pos-cart" id="cartPanel" aria-label="Current bill">
        <div class="cart-head">
            <div>
                <h2>Current bill</h2>
                <p class="muted small" id="cartCount">No items</p>
            </div>
            <div class="cart-head-actions">
                <button type="button" class="btn btn-ghost btn-sm" id="openHeld" title="Held bills">
                    <i data-lucide="pause-circle"></i><span>Held</span><em class="count-pill" id="heldCount" hidden>0</em>
                </button>
                <button type="button" class="icon-btn danger" id="clearCart" title="Clear bill" aria-label="Clear bill">
                    <i data-lucide="trash-2"></i>
                </button>
                <button type="button" class="icon-btn cart-close" id="closeCart" aria-label="Back to products">
                    <i data-lucide="x"></i>
                </button>
            </div>
        </div>

        <div class="cart-customer input-icon">
            <i data-lucide="user-round"></i>
            <input type="text" id="customerName" maxlength="120" placeholder="Customer name (optional)" autocomplete="off" aria-label="Customer name">
        </div>

        <div class="cart-lines" id="cartLines"></div>

        <div class="cart-issues" id="cartIssues" hidden></div>

        <div class="cart-summary">
            <div class="sum-row"><span>Subtotal</span><strong id="sumSubtotal">—</strong></div>

            <div class="sum-row sum-discount">
                <span>Discount</span>
                <div class="discount-control">
                    <select id="discountType" aria-label="Discount type">
                        <option value="none">None</option>
                        <option value="percent">%</option>
                        <option value="flat"><?= e(CURRENCY_SYMBOL) ?></option>
                    </select>
                    <input type="number" id="discountValue" min="0" step="0.01" inputmode="decimal" placeholder="0" aria-label="Discount value" disabled>
                    <strong id="sumDiscount">—</strong>
                </div>
            </div>

            <div class="sum-row"><span id="sumGstLabel">GST</span><strong id="sumGst">—</strong></div>
            <div class="sum-row sum-total"><span>Total payable</span><strong id="sumTotal">—</strong></div>
        </div>

        <div class="cart-actions">
            <button type="button" class="btn btn-secondary" id="holdBill"><i data-lucide="pause"></i>Hold</button>
            <a href="checkout.php" class="btn btn-primary btn-lg is-disabled" id="chargeBtn" aria-disabled="true">
                <i data-lucide="credit-card"></i><span>Charge</span><strong id="chargeTotal"></strong>
            </a>
        </div>
    </aside>

    <!-- Mobile: sticky bar that opens the bill -->
    <button type="button" class="pos-fab" id="openCart">
        <span><i data-lucide="shopping-cart"></i><span id="fabCount">0 items</span></span>
        <strong id="fabTotal">—</strong>
    </button>
</div>

<!-- Hold bill dialog -->
<div class="modal" id="holdModal" hidden>
    <div class="modal-dialog modal-sm" role="dialog" aria-modal="true" aria-labelledby="holdModalTitle">
        <form id="holdForm">
            <div class="modal-head">
                <h2 id="holdModalTitle">Hold this bill</h2>
                <button type="button" class="icon-btn" data-modal-close aria-label="Close"><i data-lucide="x"></i></button>
            </div>
            <div class="modal-body form-stack">
                <p class="muted">The bill is saved and the counter is cleared for the next customer. Retrieve it any time from <strong>Held</strong>.</p>
                <div class="field">
                    <label for="holdNote">Note</label>
                    <input type="text" id="holdNote" maxlength="255" placeholder="Optional — e.g. customer went to get wallet">
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-ghost" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i data-lucide="pause"></i>Hold bill</button>
            </div>
        </form>
    </div>
</div>

<!-- Held bills dialog -->
<div class="modal" id="heldModal" hidden>
    <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="heldModalTitle">
        <div class="modal-head">
            <h2 id="heldModalTitle">Held bills</h2>
            <button type="button" class="icon-btn" data-modal-close aria-label="Close"><i data-lucide="x"></i></button>
        </div>
        <div class="modal-body" id="heldList"></div>
    </div>
</div>

<?php
$pageData = [
    'view'             => 'pos',
    'categories'       => array_map(static fn ($c) => ['id' => (int) $c['id'], 'name' => $c['name']], $categories),
    'cart'             => cart_snapshot($pdo),
    'heldCount'        => held_bill_count($pdo),
    'pricesIncludeGst' => PRICES_INCLUDE_GST,
    'defaultGst'       => DEFAULT_GST_PERCENT,
    'scannerMode'      => 'pos',
];
$pageScripts = ['assets/vendor/html5-qrcode.min.js', 'assets/js/barcode-scanner.js', 'assets/js/pos.js'];
require __DIR__ . '/includes/footer.php';
