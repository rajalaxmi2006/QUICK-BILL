<?php
/**
 * QuickBill POS — checkout and split payment.
 * File: checkout.php
 *
 * GET   shows the bill (recalculated from the database) and the payment form.
 * POST  validates the payment and, inside ONE database transaction:
 *         1. locks the product rows and re-checks stock
 *         2. recalculates every amount on the server
 *         3. saves the sale, its items and the payment rows
 *         4. reduces stock and writes stock history
 *       If any step fails, everything is rolled back.
 *
 * No payment gateway is connected. Cash is counted by the cashier; UPI and card
 * amounts are collected on the shop's own QR code / card machine and are only
 * RECORDED here (is_demo = 1). The page says so clearly.
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$error = null;
$input = ['cash' => '', 'upi' => '', 'card' => '', 'upi_ref' => '', 'card_ref' => ''];

if (is_post()) {
    csrf_verify();

    $input = [
        'cash'     => trim((string) ($_POST['cash'] ?? '')),
        'upi'      => trim((string) ($_POST['upi'] ?? '')),
        'card'     => trim((string) ($_POST['card'] ?? '')),
        'upi_ref'  => clean_text($_POST['upi_ref'] ?? '', 100),
        'card_ref' => clean_text($_POST['card_ref'] ?? '', 100),
    ];

    $amounts = [];
    foreach (['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card'] as $method => $label) {
        $parsed = $input[$method] === '' ? '0.00' : parse_money($input[$method]);
        if ($parsed === null) {
            $error = $label . ' amount is not a valid number.';
            break;
        }
        $amounts[$method] = to_paise($parsed);
    }

    if ($error === null) {
        $pdo->beginTransaction();
        try {
            // 1. Lock the products in the cart and rebuild the bill from DB prices.
            $bill = cart_snapshot($pdo, true);
            if (!$bill['items']) {
                throw new DomainException('The bill is empty. It may already have been completed.');
            }
            if ($bill['issues']) {
                throw new DomainException($bill['issues'][0] . ' Go back to the bill and fix the quantity.');
            }

            $total = to_paise($bill['totals']['total']);

            // The total the cashier saw must still be the total we charge.
            $expected = parse_money($_POST['expected_total'] ?? '');
            if ($expected === null || to_paise($expected) !== $total) {
                throw new DomainException('The bill changed while you were on this page (a price, GST rate or item was updated). Please review the new total.');
            }

            // 2. Payment rules.
            $nonCash = $amounts['upi'] + $amounts['card'];
            $paid = $amounts['cash'] + $nonCash;
            if ($nonCash > $total) {
                throw new DomainException('UPI and card amounts together cannot be more than the bill total. Only cash can be over-paid and returned as change.');
            }
            if ($paid < $total) {
                throw new DomainException('Payment is short by ' . money(($total - $paid) / 100) . '. Collect the full amount before completing the sale.');
            }
            $change = $paid - $total;                    // always comes out of the cash
            $cashApplied = $amounts['cash'] - $change;   // part of the cash that settles the bill

            // 3. Sale header. The invoice number is derived from the auto-increment
            //    id, which guarantees it is unique even with several counters.
            $t = $bill['totals'];
            $pdo->prepare(
                'INSERT INTO sales (invoice_no, user_id, customer_name, item_count, subtotal, discount_type, discount_value,
                                    discount_amount, taxable_amount, gst_amount, total_amount, amount_received, change_due, prices_include_gst)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                'TMP-' . bin2hex(random_bytes(8)),
                current_user_id(),
                $bill['customer_name'] !== '' ? $bill['customer_name'] : null,
                $t['total_qty'],
                $t['subtotal'],
                $t['discount_type'],
                $t['discount_type'] === 'none' ? '0.00' : $t['discount_value'],
                $t['discount_amount'],
                $t['taxable_amount'],
                $t['gst_amount'],
                $t['total'],
                from_paise($paid),
                from_paise($change),
                PRICES_INCLUDE_GST ? 1 : 0,
            ]);
            $saleId = (int) $pdo->lastInsertId();
            $invoiceNo = 'QB-' . date('Ymd') . '-' . str_pad((string) $saleId, 6, '0', STR_PAD_LEFT);
            $pdo->prepare('UPDATE sales SET invoice_no = ? WHERE id = ?')->execute([$invoiceNo, $saleId]);

            // 4. Items + stock (change_stock locks, checks and writes stock_history).
            $insertItem = $pdo->prepare(
                'INSERT INTO sale_items (sale_id, product_id, product_name, sku, barcode, quantity, unit_price, purchase_price,
                                         gst_percent, line_subtotal, discount_amount, taxable_amount, gst_amount, line_total)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($bill['items'] as $item) {
                $insertItem->execute([
                    $saleId, $item['product_id'], $item['name'], $item['sku'], $item['barcode'], $item['quantity'],
                    $item['unit_price'], $item['purchase_price'], $item['gst_percent'], $item['line_subtotal'],
                    $item['discount_amount'], $item['taxable_amount'], $item['gst_amount'], $item['line_total'],
                ]);
                change_stock($pdo, $item['product_id'], -$item['quantity'], 'sale', 'Sold on invoice ' . $invoiceNo, current_user_id(), $saleId);
            }

            // 5. Payments: one row per tender that was used.
            $insertPayment = $pdo->prepare(
                'INSERT INTO payments (sale_id, method, amount, amount_tendered, reference, is_demo) VALUES (?, ?, ?, ?, ?, ?)'
            );
            if ($amounts['cash'] > 0) {
                $insertPayment->execute([$saleId, 'cash', from_paise($cashApplied), from_paise($amounts['cash']), null, 0]);
            }
            if ($amounts['upi'] > 0) {
                $insertPayment->execute([$saleId, 'upi', from_paise($amounts['upi']), from_paise($amounts['upi']), $input['upi_ref'] !== '' ? $input['upi_ref'] : null, 1]);
            }
            if ($amounts['card'] > 0) {
                $insertPayment->execute([$saleId, 'card', from_paise($amounts['card']), from_paise($amounts['card']), $input['card_ref'] !== '' ? $input['card_ref'] : null, 1]);
            }
            if ($total === 0) {
                // A bill discounted to zero still gets a payment row for the books.
                $insertPayment->execute([$saleId, 'cash', '0.00', '0.00', '100% discount', 0]);
            }

            $pdo->commit();
            cart_reset();
            flash('success', 'Sale completed — invoice ' . $invoiceNo . '.');
            redirect('receipt.php?id=' . $saleId . '&new=1');
        } catch (DomainException $e) {
            $pdo->rollBack();
            $error = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

$bill = cart_snapshot($pdo);
if (!$bill['items']) {
    if ($error !== null) {
        flash('error', $error);
    } else {
        flash('info', 'Add at least one product before taking payment.');
    }
    redirect('pos.php');
}
$totals = $bill['totals'];

$pageTitle = 'Checkout';
$pageSubtitle = $totals['total_qty'] . ' item' . ($totals['total_qty'] === 1 ? '' : 's') . ' · ' . money($totals['total']);
$activeNav = 'pos';
require __DIR__ . '/includes/header.php';
?>

<a href="pos.php" class="back-link"><i data-lucide="arrow-left"></i>Back to bill</a>

<?php if ($error !== null): ?>
    <div class="alert alert-error" role="alert"><i data-lucide="circle-alert"></i><div><?= e($error) ?></div></div>
<?php endif; ?>

<?php if ($bill['issues']): ?>
    <div class="alert alert-error" role="alert">
        <i data-lucide="package-x"></i>
        <div>
            <strong>This bill cannot be completed yet.</strong>
            <ul class="plain-list">
                <?php foreach ($bill['issues'] as $issue): ?><li><?= e($issue) ?></li><?php endforeach; ?>
            </ul>
            <a href="pos.php">Go back and change the quantities.</a>
        </div>
    </div>
<?php endif; ?>

<div class="checkout">
    <!-- Bill summary -->
    <section class="card checkout-bill">
        <div class="card-head">
            <div>
                <h2>Bill summary</h2>
                <p><?= $bill['customer_name'] !== '' ? 'Customer: ' . e($bill['customer_name']) : 'Walk-in customer' ?></p>
            </div>
            <a href="pos.php" class="btn btn-ghost btn-sm"><i data-lucide="pencil"></i>Edit bill</a>
        </div>
        <div class="table-wrap">
            <table class="table table-compact table-bill">
                <thead>
                <tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th><th class="num">GST</th><th class="num">Amount</th></tr>
                </thead>
                <tbody>
                <?php foreach ($bill['items'] as $item): ?>
                    <tr<?= $item['exceeds_stock'] ? ' class="row-danger"' : '' ?>>
                        <td>
                            <strong><?= e($item['name']) ?></strong>
                            <small class="mono muted block"><?= e($item['sku']) ?></small>
                        </td>
                        <td class="num"><?= (int) $item['quantity'] ?></td>
                        <td class="num"><?= e(money($item['unit_price'])) ?></td>
                        <td class="num"><?= e($item['gst_percent']) ?>%</td>
                        <td class="num strong"><?= e(money($item['line_subtotal'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <dl class="totals">
            <div><dt>Subtotal</dt><dd><?= e(money($totals['subtotal'])) ?></dd></div>
            <?php if ((float) $totals['discount_amount'] > 0): ?>
                <div><dt>Discount<?= $totals['discount_type'] === 'percent' ? ' (' . e(pct($totals['discount_value'])) . '%)' : '' ?></dt>
                    <dd class="text-success">− <?= e(money($totals['discount_amount'])) ?></dd></div>
            <?php endif; ?>
            <?php if ($bill['prices_include_gst']): ?>
                <div><dt>Includes GST</dt><dd><?= e(money($totals['gst_amount'])) ?></dd></div>
            <?php else: ?>
                <div><dt>Taxable value</dt><dd><?= e(money($totals['taxable_amount'])) ?></dd></div>
                <div><dt>GST</dt><dd>+ <?= e(money($totals['gst_amount'])) ?></dd></div>
            <?php endif; ?>
            <div class="totals-grand"><dt>Total payable</dt><dd><?= e(money($totals['total'])) ?></dd></div>
        </dl>
    </section>

    <!-- Payment -->
    <section class="card checkout-pay">
        <div class="card-head">
            <div>
                <h2>Payment</h2>
                <p>Split across cash, UPI and card in any combination</p>
            </div>
        </div>

        <form method="post" action="checkout.php" id="checkoutForm" class="card-body form-stack" autocomplete="off" novalidate
              data-total="<?= e($totals['total']) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="expected_total" value="<?= e($totals['total']) ?>">

            <div class="pay-total">
                <span>Amount to collect</span>
                <strong><?= e(money($totals['total'])) ?></strong>
            </div>

            <div class="pay-method">
                <div class="pay-method-head">
                    <span class="pay-icon pay-cash"><i data-lucide="banknote"></i></span>
                    <label for="payCash">Cash</label>
                    <button type="button" class="link-btn" data-fill="cash">Pay balance in cash</button>
                </div>
                <div class="money-input">
                    <span><?= e(CURRENCY_SYMBOL) ?></span>
                    <input type="number" id="payCash" name="cash" value="<?= e($input['cash']) ?>" min="0" step="0.01" inputmode="decimal" placeholder="0.00">
                </div>
                <div class="quick-cash" id="quickCash" aria-label="Quick cash amounts"></div>
            </div>

            <div class="pay-method">
                <div class="pay-method-head">
                    <span class="pay-icon pay-upi"><i data-lucide="qr-code"></i></span>
                    <label for="payUpi">UPI <span class="demo-tag">Demo · recorded only</span></label>
                    <button type="button" class="link-btn" data-fill="upi">Pay balance by UPI</button>
                </div>
                <div class="pay-split">
                    <div class="money-input">
                        <span><?= e(CURRENCY_SYMBOL) ?></span>
                        <input type="number" id="payUpi" name="upi" value="<?= e($input['upi']) ?>" min="0" step="0.01" inputmode="decimal" placeholder="0.00">
                    </div>
                    <input type="text" name="upi_ref" value="<?= e($input['upi_ref']) ?>" maxlength="100" placeholder="UPI reference (optional)" aria-label="UPI reference">
                </div>
            </div>

            <div class="pay-method">
                <div class="pay-method-head">
                    <span class="pay-icon pay-card"><i data-lucide="credit-card"></i></span>
                    <label for="payCard">Card <span class="demo-tag">Demo · recorded only</span></label>
                    <button type="button" class="link-btn" data-fill="card">Pay balance by card</button>
                </div>
                <div class="pay-split">
                    <div class="money-input">
                        <span><?= e(CURRENCY_SYMBOL) ?></span>
                        <input type="number" id="payCard" name="card" value="<?= e($input['card']) ?>" min="0" step="0.01" inputmode="decimal" placeholder="0.00">
                    </div>
                    <input type="text" name="card_ref" value="<?= e($input['card_ref']) ?>" maxlength="100" placeholder="Slip no. / last 4 digits (optional)" aria-label="Card reference">
                </div>
            </div>

            <div class="alert alert-info demo-note">
                <i data-lucide="info"></i>
                <div>
                    <strong>Demo mode — no payment gateway is connected.</strong>
                    QuickBill does not charge UPI apps or cards. Collect those amounts on your own UPI QR code or card machine,
                    then enter them here so they are recorded on the invoice.
                </div>
            </div>

            <div class="pay-status" id="payStatus" aria-live="polite">
                <div><span>Received</span><strong id="payReceived"><?= e(money(0)) ?></strong></div>
                <div class="pay-balance" id="payBalanceRow"><span id="payBalanceLabel">Balance due</span><strong id="payBalance"><?= e(money($totals['total'])) ?></strong></div>
            </div>
            <p class="pay-warning" id="payWarning" hidden></p>

            <button type="submit" class="btn btn-success btn-lg btn-block" id="completeSale" <?= $bill['issues'] ? 'disabled data-blocked="1"' : 'disabled' ?>>
                <i data-lucide="circle-check"></i><span>Complete sale</span>
            </button>
        </form>
    </section>
</div>

<?php
$pageData = ['view' => 'checkout', 'total' => $totals['total']];
$pageScripts = ['assets/js/checkout.js'];
require __DIR__ . '/includes/footer.php';
