<?php
/**
 * QuickBill POS — printable receipt (58 mm and 80 mm thermal layouts).
 * File: receipt.php
 *
 * receipt.php?id=12          receipt for sale #12
 * receipt.php?id=12&w=58     same, in the narrow 58 mm layout
 * receipt.php?id=12&print=1  open the print dialog straight away
 *
 * Everything on the receipt is read from the saved sale, sale_items and
 * payments rows — it shows what was actually recorded at checkout.
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$saleId = parse_int_range($_GET['id'] ?? '', 1, PHP_INT_MAX);
$sale = null;
if ($saleId) {
    $stmt = $pdo->prepare('SELECT s.*, u.name AS cashier FROM sales s LEFT JOIN users u ON u.id = s.user_id WHERE s.id = ?');
    $stmt->execute([$saleId]);
    $sale = $stmt->fetch() ?: null;
}
if (!$sale) {
    flash('error', 'That invoice could not be found.');
    redirect('sales.php');
}

$stmt = $pdo->prepare('SELECT * FROM sale_items WHERE sale_id = ? ORDER BY id');
$stmt->execute([$saleId]);
$items = $stmt->fetchAll();

$stmt = $pdo->prepare('SELECT * FROM payments WHERE sale_id = ? ORDER BY id');
$stmt->execute([$saleId]);
$payments = $stmt->fetchAll();

// GST grouped by rate, built from the saved line values.
$taxSummary = [];
foreach ($items as $item) {
    $rate = pct($item['gst_percent']);
    $taxSummary[$rate] ??= ['taxable' => 0, 'gst' => 0];
    $taxSummary[$rate]['taxable'] += to_paise($item['taxable_amount']);
    $taxSummary[$rate]['gst'] += to_paise($item['gst_amount']);
}
ksort($taxSummary, SORT_NUMERIC);

$width = ($_GET['w'] ?? '') === '58' ? '58' : '80';
$autoPrint = ($_GET['print'] ?? '') === '1';
$justSold = ($_GET['new'] ?? '') === '1';
$notices = take_flashes();
$inclusive = (int) $sale['prices_include_gst'] === 1;
$methodLabels = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card'];
$hasDemoPayment = (bool) array_filter($payments, static fn ($p) => (int) $p['is_demo'] === 1);
$r = static fn ($value) => e(number_format((float) $value, 2)); // amounts on the slip: no currency sign, saves width
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Receipt <?= e($sale['invoice_no']) ?> · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="<?= e(asset('assets/images/logo.png')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset('assets/css/style.css')) ?>">
    <style id="pageSize">@page { size: <?= $width ?>mm auto; margin: 0; }</style>
</head>
<body class="receipt-page">

<div class="receipt-toolbar no-print">
    <div class="receipt-toolbar-inner">
        <?php if ($justSold): ?>
            <div class="receipt-done">
                <span class="receipt-done-icon"><i data-lucide="check"></i></span>
                <div>
                    <strong>Sale completed</strong>
                    <span><?= e(money($sale['total_amount'])) ?><?= (float) $sale['change_due'] > 0 ? ' · give change ' . e(money($sale['change_due'])) : '' ?></span>
                </div>
            </div>
        <?php else: ?>
            <a href="sales.php?id=<?= (int) $sale['id'] ?>" class="btn btn-ghost-dark"><i data-lucide="arrow-left"></i>Sale details</a>
        <?php endif; ?>

        <div class="receipt-tools">
            <div class="segmented segmented-dark" role="radiogroup" aria-label="Paper width">
                <label><input type="radio" name="paper" value="58" <?= $width === '58' ? 'checked' : '' ?>><span>58 mm</span></label>
                <label><input type="radio" name="paper" value="80" <?= $width === '80' ? 'checked' : '' ?>><span>80 mm</span></label>
            </div>
            <button type="button" class="btn btn-scan" id="printReceipt"><i data-lucide="printer"></i>Print</button>
            <a href="pos.php" class="btn btn-primary"><i data-lucide="plus"></i>New sale</a>
        </div>
    </div>
</div>

<main class="receipt-stage">
    <article class="receipt receipt-<?= $width ?>" id="receipt">
        <header class="r-head">
            <h1><?= e(SHOP_NAME) ?></h1>
            <?php if (SHOP_ADDRESS !== ''): ?><p><?= nl2br(e(SHOP_ADDRESS)) ?></p><?php endif; ?>
            <?php if (SHOP_PHONE !== ''): ?><p>Ph: <?= e(SHOP_PHONE) ?></p><?php endif; ?>
            <?php if (SHOP_GSTIN !== ''): ?><p>GSTIN: <?= e(SHOP_GSTIN) ?></p><?php endif; ?>
        </header>

        <p class="r-title"><?= SHOP_GSTIN !== '' ? 'TAX INVOICE' : 'SALES RECEIPT' ?></p>

        <dl class="r-meta">
            <div><dt>Invoice</dt><dd><?= e($sale['invoice_no']) ?></dd></div>
            <div><dt>Date</dt><dd><?= e(qb_date($sale['created_at'], 'd-m-Y h:i A')) ?></dd></div>
            <div><dt>Cashier</dt><dd><?= e($sale['cashier'] ?? '—') ?></dd></div>
            <?php if ($sale['customer_name']): ?>
                <div><dt>Customer</dt><dd><?= e($sale['customer_name']) ?></dd></div>
            <?php endif; ?>
        </dl>

        <table class="r-items">
            <thead>
            <tr><th>Item</th><th class="r-num">Qty</th><th class="r-num">Rate</th><th class="r-num">Amount</th></tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <tr class="r-item-name"><td colspan="4"><?= e($item['product_name']) ?></td></tr>
                <tr class="r-item-line">
                    <td class="r-sub">GST <?= e(pct($item['gst_percent'])) ?>%</td>
                    <td class="r-num"><?= (int) $item['quantity'] ?></td>
                    <td class="r-num"><?= $r($item['unit_price']) ?></td>
                    <td class="r-num"><?= $r($item['line_subtotal']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <dl class="r-totals">
            <div><dt>Subtotal (<?= (int) $sale['item_count'] ?> item<?= (int) $sale['item_count'] === 1 ? '' : 's' ?>)</dt><dd><?= $r($sale['subtotal']) ?></dd></div>
            <?php if ((float) $sale['discount_amount'] > 0): ?>
                <div><dt>Discount<?= $sale['discount_type'] === 'percent' ? ' (' . e(pct($sale['discount_value'])) . '%)' : '' ?></dt><dd>-<?= $r($sale['discount_amount']) ?></dd></div>
            <?php endif; ?>
            <?php if (!$inclusive): ?>
                <div><dt>Taxable value</dt><dd><?= $r($sale['taxable_amount']) ?></dd></div>
                <div><dt>GST</dt><dd><?= $r($sale['gst_amount']) ?></dd></div>
            <?php endif; ?>
            <div class="r-grand"><dt>TOTAL</dt><dd><?= e(CURRENCY_SYMBOL) ?><?= $r($sale['total_amount']) ?></dd></div>
            <?php if ($inclusive): ?>
                <div><dt>Includes GST</dt><dd><?= $r($sale['gst_amount']) ?></dd></div>
            <?php endif; ?>
        </dl>

        <?php if ((float) $sale['gst_amount'] > 0): ?>
            <table class="r-tax">
                <thead><tr><th>GST rate</th><th class="r-num">Taxable</th><th class="r-num">GST</th></tr></thead>
                <tbody>
                <?php foreach ($taxSummary as $rate => $row): ?>
                    <tr><td><?= e($rate) ?>%</td><td class="r-num"><?= $r($row['taxable'] / 100) ?></td><td class="r-num"><?= $r($row['gst'] / 100) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <dl class="r-totals r-pay">
            <?php foreach ($payments as $payment): ?>
                <div>
                    <dt>Paid by <?= e($methodLabels[$payment['method']] ?? ucfirst($payment['method'])) ?><?= (int) $payment['is_demo'] === 1 ? '*' : '' ?>
                        <?php if ($payment['reference'] && (int) $payment['is_demo'] === 1): ?><small>Ref: <?= e($payment['reference']) ?></small><?php endif; ?></dt>
                    <dd><?= $r($payment['method'] === 'cash' ? $payment['amount_tendered'] : $payment['amount']) ?></dd>
                </div>
            <?php endforeach; ?>
            <div><dt>Amount received</dt><dd><?= $r($sale['amount_received']) ?></dd></div>
            <div class="r-strong"><dt>Change due</dt><dd><?= $r($sale['change_due']) ?></dd></div>
        </dl>

        <?php if ($hasDemoPayment): ?>
            <p class="r-note">* UPI / card amount recorded by the cashier. Not processed through QuickBill (demo mode, no payment gateway).</p>
        <?php endif; ?>

        <footer class="r-foot">
            <?php if (RECEIPT_FOOTER !== ''): ?><p><?= nl2br(e(RECEIPT_FOOTER)) ?></p><?php endif; ?>
            <p class="r-code"><?= e($sale['invoice_no']) ?></p>
        </footer>
    </article>

    <?php foreach ($notices as $notice): ?>
        <?php if ($notice['type'] !== 'success'): ?>
            <p class="receipt-hint no-print"><?= e($notice['message']) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="receipt-hint no-print">
        Tip: in the print dialog choose your thermal printer, set margins to “None” and turn off headers and footers.
    </p>
</main>

<script src="<?= e(asset('assets/vendor/lucide.min.js')) ?>"></script>
<script>
(function () {
    'use strict';
    if (window.lucide) { lucide.createIcons(); }

    var receipt = document.getElementById('receipt');
    var pageSize = document.getElementById('pageSize');
    var radios = document.querySelectorAll('input[name="paper"]');
    var hasWidthInUrl = /[?&]w=(58|80)\b/.test(location.search);

    function setWidth(width, remember) {
        width = width === '58' ? '58' : '80';
        receipt.classList.remove('receipt-58', 'receipt-80');
        receipt.classList.add('receipt-' + width);
        pageSize.textContent = '@page { size: ' + width + 'mm auto; margin: 0; }';
        radios.forEach(function (radio) { radio.checked = radio.value === width; });
        if (remember) {
            try { localStorage.setItem('qb_receipt_width', width); } catch (e) { /* private mode */ }
        }
    }

    // Remember the paper size used on this counter.
    if (!hasWidthInUrl) {
        try {
            var saved = localStorage.getItem('qb_receipt_width');
            if (saved === '58' || saved === '80') { setWidth(saved, false); }
        } catch (e) { /* private mode */ }
    }

    radios.forEach(function (radio) {
        radio.addEventListener('change', function () { setWidth(radio.value, true); });
    });
    document.getElementById('printReceipt').addEventListener('click', function () { window.print(); });

    <?php if ($autoPrint): ?>
    window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 350); });
    <?php endif; ?>
})();
</script>
</body>
</html>
