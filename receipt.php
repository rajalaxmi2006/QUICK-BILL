<?php

require_once __DIR__ . '/config/db.php';
auth();

// Get sale ID
$saleId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$saleId || $saleId <= 0) {
    http_response_code(400);
    exit('Invalid receipt ID.');
}

// Fetch sale details
$stmt = $db->prepare("
    SELECT
        s.*,
        u.name AS cashier_name,
        u.username
    FROM sales s
    LEFT JOIN users u ON u.id = s.user_id
    WHERE s.id = ?
");

$stmt->execute([$saleId]);
$sale = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$sale) {
    http_response_code(404);
    exit('Receipt not found.');
}

// Fetch sale items
$stmt = $db->prepare("
    SELECT
        si.*,
        p.sku,
        p.barcode
    FROM sale_items si
    LEFT JOIN products p ON p.id = si.product_id
    WHERE si.sale_id = ?
    ORDER BY si.id ASC
");

$stmt->execute([$saleId]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch payments
$stmt = $db->prepare("
    SELECT method, amount
    FROM payments
    WHERE sale_id = ?
    ORDER BY id ASC
");

$stmt->execute([$saleId]);
$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate payment totals
$totalPaid = 0;

foreach ($payments as $payment) {
    $totalPaid += (float) $payment['amount'];
}

// Invoice number fallback
$invoiceNo = $sale['invoice_no'] ?: 'QB-' . str_pad(
    (string) $sale['id'],
    6,
    '0',
    STR_PAD_LEFT
);

// Format payment method
$paymentLabels = [
    'cash' => 'Cash',
    'upi' => 'UPI',
    'card' => 'Card'
];

// Receipt date
$receiptDate = date(
    'd M Y, h:i A',
    strtotime($sale['created_at'])
);

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Receipt <?= e($invoiceNo) ?> | QuickBill POS</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            background: #f3f4f8;
            color: #25253a;
            padding: 30px 15px;
        }

        .receipt-actions {
            max-width: 420px;
            margin: 0 auto 18px;
            display: flex;
            gap: 10px;
        }

        .receipt-actions button,
        .receipt-actions a {
            flex: 1;
            min-height: 42px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 10px;
            border: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }

        .print-btn {
            background: #635bdb;
            color: #fff;
        }

        .back-btn {
            background: #fff;
            color: #333;
            border: 1px solid #ddd !important;
        }

        .receipt {
            width: 100%;
            max-width: 420px;
            margin: auto;
            padding: 25px;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.07);
        }

        .receipt-header {
            text-align: center;
            padding-bottom: 18px;
            border-bottom: 1px dashed #bbb;
        }

        .receipt-logo {
            width: 45px;
            height: 45px;
            margin: 0 auto 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #635bdb;
            color: #fff;
            border-radius: 12px;
            font-size: 21px;
            font-weight: 800;
        }

        .receipt-header h1 {
            font-size: 23px;
            letter-spacing: -0.8px;
        }

        .receipt-header p {
            margin-top: 5px;
            color: #777;
            font-size: 12px;
        }

        .receipt-tagline {
            margin-top: 10px !important;
            font-weight: 600;
            color: #635bdb !important;
        }

        .invoice-details {
            padding: 16px 0;
            border-bottom: 1px dashed #bbb;
        }

        .detail-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 9px;
            font-size: 12px;
        }

        .detail-row:last-child {
            margin-bottom: 0;
        }

        .detail-row span:first-child {
            color: #777;
        }

        .detail-row strong {
            text-align: right;
            overflow-wrap: anywhere;
        }

        .items-section {
            padding: 16px 0;
            border-bottom: 1px dashed #bbb;
        }

        .items-section h3 {
            margin-bottom: 12px;
            font-size: 13px;
        }

        .item {
            margin-bottom: 13px;
        }

        .item:last-child {
            margin-bottom: 0;
        }

        .item-name {
            font-size: 12px;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .item-meta {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin-top: 5px;
            color: #777;
            font-size: 11px;
        }

        .item-total {
            color: #25253a;
            font-weight: 700;
            white-space: nowrap;
        }

        .totals {
            padding: 16px 0;
            border-bottom: 1px dashed #bbb;
        }

        .total-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 9px;
            font-size: 12px;
        }

        .total-row span:first-child {
            color: #777;
        }

        .total-row strong {
            text-align: right;
        }

        .grand-total {
            margin-top: 13px;
            padding-top: 13px;
            border-top: 1px solid #eee;
            font-size: 17px;
            font-weight: 800;
        }

        .grand-total span:first-child {
            color: #25253a;
        }

        .payments {
            padding: 16px 0;
            border-bottom: 1px dashed #bbb;
        }

        .payments h3 {
            margin-bottom: 12px;
            font-size: 13px;
        }

        .payment-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 8px;
            font-size: 12px;
        }

        .payment-row span:first-child {
            color: #777;
        }

        .receipt-footer {
            padding-top: 18px;
            text-align: center;
        }

        .thank-you {
            font-size: 15px;
            font-weight: 800;
        }

        .receipt-footer p {
            margin-top: 7px;
            color: #777;
            font-size: 11px;
            line-height: 1.6;
        }

        .receipt-footer .invoice-id {
            margin-top: 14px;
            color: #aaa;
            font-size: 10px;
        }

        @media (max-width: 480px) {

            body {
                padding: 15px 8px;
            }

            .receipt {
                padding: 20px 16px;
            }

        }

        @media print {

            @page {
                size: 80mm auto;
                margin: 4mm;
            }

            body {
                padding: 0;
                background: #fff;
                color: #000;
            }

            .receipt-actions {
                display: none !important;
            }

            .receipt {
                width: 100%;
                max-width: none;
                margin: 0;
                padding: 0;
                border-radius: 0;
                box-shadow: none;
            }

            .receipt-header,
            .invoice-details,
            .items-section,
            .totals,
            .payments {
                border-color: #777;
            }

            .receipt-logo {
                background: #fff;
                color: #000;
                border: 1px solid #000;
            }

            .receipt-tagline {
                color: #000 !important;
            }

            * {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

        }
    </style>

</head>

<body>

    <div class="receipt-actions">

        <a href="sales.php" class="back-btn">
            Back to Sales
        </a>

        <button type="button" class="print-btn" onclick="window.print()">
            Print Receipt
        </button>

    </div>

    <div class="receipt">

        <!-- RECEIPT HEADER -->

        <div class="receipt-header">

            <div class="receipt-logo">Q</div>

            <h1>QuickBill POS</h1>

            <p>Retail Point of Sale</p>

            <p class="receipt-tagline">
                Scan. Bill. Pay. Done.
            </p>

        </div>

        <!-- INVOICE DETAILS -->

        <div class="invoice-details">

            <div class="detail-row">
                <span>Invoice Number</span>
                <strong><?= e($invoiceNo) ?></strong>
            </div>

            <div class="detail-row">
                <span>Date & Time</span>
                <strong><?= e($receiptDate) ?></strong>
            </div>

            <div class="detail-row">
                <span>Cashier</span>
                <strong><?= e($sale['cashier_name'] ?? 'Staff') ?></strong>
            </div>

        </div>

        <!-- PURCHASED ITEMS -->

        <div class="items-section">

            <h3>Purchased Items</h3>

            <?php foreach ($items as $item): ?>

                <div class="item">

                    <div class="item-name">
                        <?= e($item['name']) ?>
                    </div>

                    <div class="item-meta">

                        <span>
                            <?= (int) $item['qty'] ?>
                            ×
                            ₹<?= number_format((float) $item['price'], 2) ?>
                        </span>

                        <span class="item-total">
                            ₹<?= number_format((float) $item['total'], 2) ?>
                        </span>

                    </div>

                    <?php if ((float) $item['discount'] > 0): ?>

                        <div class="item-meta">
                            <span>Item Discount</span>
                            <span>
                                -₹<?= number_format((float) $item['discount'], 2) ?>
                            </span>
                        </div>

                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

            <?php if (!$items): ?>

                <p>No items found for this receipt.</p>

            <?php endif; ?>

        </div>

        <!-- BILL TOTALS -->

        <div class="totals">

            <div class="total-row">
                <span>Subtotal</span>
                <strong>
                    ₹<?= number_format((float) $sale['subtotal'], 2) ?>
                </strong>
            </div>

            <div class="total-row">
                <span>Discount</span>
                <strong>
                    -₹<?= number_format((float) $sale['discount'], 2) ?>
                </strong>
            </div>

            <div class="total-row">
                <span>GST</span>
                <strong>
                    ₹<?= number_format((float) $sale['gst'], 2) ?>
                </strong>
            </div>

            <div class="total-row grand-total">
                <span>Grand Total</span>
                <strong>
                    ₹<?= number_format((float) $sale['total'], 2) ?>
                </strong>
            </div>

            <div class="total-row">
                <span>Change</span>
                <strong>
                    ₹<?= number_format((float) $sale['change_due'], 2) ?>
                </strong>
            </div>

        </div>

        <!-- PAYMENT DETAILS -->

        <div class="payments">

            <h3>Payment Details</h3>

            <?php if ($payments): ?>

                <?php foreach ($payments as $payment): ?>

                    <div class="payment-row">

                        <span>
                            <?= e(
                                $paymentLabels[$payment['method']] ??
                                    ucfirst($payment['method'])
                            ) ?>
                        </span>

                        <strong>
                            ₹<?= number_format((float) $payment['amount'], 2) ?>
                        </strong>

                    </div>

                <?php endforeach; ?>

            <?php else: ?>

                <p>No payment records found.</p>

            <?php endif; ?>

            <div class="payment-row">
                <strong>Total Paid</strong>
                <strong>
                    ₹<?= number_format($totalPaid, 2) ?>
                </strong>
            </div>

        </div>

        <!-- FOOTER -->

        <div class="receipt-footer">

            <div class="thank-you">
                Thank You!
            </div>

            <p>
                Thank you for shopping with us.<br>
                Please visit again.
            </p>

            <p class="invoice-id">
                <?= e($invoiceNo) ?><br>
                Powered by QuickBill POS
            </p>

        </div>

    </div>

</body>

</html>