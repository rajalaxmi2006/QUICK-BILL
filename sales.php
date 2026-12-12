
<?php
require_once __DIR__ . '/config/db.php';
auth();

$today = date('Y-m-d');
$firstDay = date('Y-m-01');

$from = $_GET['from'] ?? $firstDay;
$to = $_GET['to'] ?? $today;
$search = trim($_GET['search'] ?? '');
$method = $_GET['method'] ?? 'all';

$validDate = static function ($value) {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value;
};

if (!$validDate($from)) {
    $from = $firstDay;
}

if (!$validDate($to)) {
    $to = $today;
}

if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$allowedMethods = ['all', 'cash', 'upi', 'card'];

if (!in_array($method, $allowedMethods, true)) {
    $method = 'all';
}

$fromDate = $from . ' 00:00:00';
$toExclusive = (new DateTimeImmutable($to))
    ->modify('+1 day')
    ->format('Y-m-d 00:00:00');

$where = [
    's.created_at >= :from_date',
    's.created_at < :to_date'
];

$params = [
    ':from_date' => $fromDate,
    ':to_date' => $toExclusive
];

if ($search !== '') {
    $where[] = '(s.invoice_no LIKE :search_invoice OR u.name LIKE :search_cashier)';
    $params[':search_invoice'] = '%' . $search . '%';
    $params[':search_cashier'] = '%' . $search . '%';
}

if ($method !== 'all') {
    $where[] = 'EXISTS (
        SELECT 1 FROM payments fp
        WHERE fp.sale_id = s.id AND fp.method = :payment_method
    )';
    $params[':payment_method'] = $method;
}

$whereSQL = implode(' AND ', $where);

$summaryStmt = $db->prepare("
    SELECT
        COUNT(*) AS bill_count,
        COALESCE(SUM(s.total), 0) AS total_revenue,
        COALESCE(AVG(s.total), 0) AS average_bill
    FROM sales s
    INNER JOIN users u ON u.id = s.user_id
    WHERE $whereSQL
");
$summaryStmt->execute($params);
$summary = $summaryStmt->fetch();

$todayRevenue = (float) $db->query("
    SELECT COALESCE(SUM(total), 0)
    FROM sales
    WHERE created_at >= CURDATE()
      AND created_at < CURDATE() + INTERVAL 1 DAY
")->fetchColumn();

$salesStmt = $db->prepare("
    SELECT
        s.id,
        s.invoice_no,
        s.subtotal,
        s.discount,
        s.gst,
        s.total,
        s.change_due,
        s.created_at,
        u.name AS cashier,
        (
            SELECT GROUP_CONCAT(
                DISTINCT p.method
                ORDER BY p.method
                SEPARATOR ', '
            )
            FROM payments p
            WHERE p.sale_id = s.id
        ) AS payment_methods
    FROM sales s
    INNER JOIN users u ON u.id = s.user_id
    WHERE $whereSQL
    ORDER BY s.id DESC
    LIMIT 200
");
$salesStmt->execute($params);
$sales = $salesStmt->fetchAll();

$paymentStmt = $db->prepare("
    SELECT
        p.method,
        COALESCE(SUM(p.amount), 0) AS amount,
        COUNT(DISTINCT p.sale_id) AS bill_count
    FROM payments p
    INNER JOIN sales s ON s.id = p.sale_id
    INNER JOIN users u ON u.id = s.user_id
    WHERE $whereSQL
    GROUP BY p.method
    ORDER BY p.method
");
$paymentStmt->execute($params);
$paymentRows = $paymentStmt->fetchAll();

$paymentBreakdown = [
    'cash' => ['amount' => 0, 'count' => 0],
    'upi' => ['amount' => 0, 'count' => 0],
    'card' => ['amount' => 0, 'count' => 0]
];

foreach ($paymentRows as $row) {
    $paymentBreakdown[$row['method']] = [
        'amount' => (float) $row['amount'],
        'count' => (int) $row['bill_count']
    ];
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="sales-page">

    <div class="sales-heading">
        <div>
            <h1 style="color:aqua;">Sales History</h1>
            <p style="color: white;">Review transactions, revenue and payment details.</p>
        </div>
    </div>

    <div class="sales-stats">

        <div class="sales-stat-card">
            <span>Total Revenue</span>
            <h2><?= money($summary['total_revenue']) ?></h2>
        </div>

        <div class="sales-stat-card">
            <span>Total Bills</span>
            <h2><?= number_format((int) $summary['bill_count']) ?></h2>
        </div>

        <div class="sales-stat-card">
            <span>Average Bill</span>
            <h2><?= money($summary['average_bill']) ?></h2>
        </div>

        <div class="sales-stat-card">
            <span>Today's Revenue</span>
            <h2><?= money($todayRevenue) ?></h2>
        </div>

    </div>

    <section class="sales-filters">
        <form method="GET" action="sales.php">

            <div class="form-group">
                <label for="from">From Date</label>
                <input
                    type="date"
                    id="from"
                    name="from"
                    value="<?= e($from) ?>"
                >
            </div>

            <div class="form-group">
                <label for="to">To Date</label>
                <input
                    type="date"
                    id="to"
                    name="to"
                    value="<?= e($to) ?>"
                >
            </div>

            <div class="form-group">
                <label for="search">Invoice / Cashier</label>
                <input
                    type="search"
                    id="search"
                    name="search"
                    placeholder="Search sales..."
                    value="<?= e($search) ?>"
                >
            </div>

            <div class="form-group">
                <label for="method">Payment Method</label>
                <select id="method" name="method">
                    <option value="all" <?= $method === 'all' ? 'selected' : '' ?>>All Methods</option>
                    <option value="cash" <?= $method === 'cash' ? 'selected' : '' ?>>Cash</option>
                    <option value="upi" <?= $method === 'upi' ? 'selected' : '' ?>>UPI</option>
                    <option value="card" <?= $method === 'card' ? 'selected' : '' ?>>Card</option>
                </select>
            </div>

            <button type="submit">Apply Filters</button>

        </form>
    </section>

    <section class="sales-content">

        <h2>Payment Overview</h2>

        <div class="payment-overview">

            <div class="payment-overview-card">
                <span>Cash Payments</span>
                <strong><?= money($paymentBreakdown['cash']['amount']) ?></strong>
                <small><?= $paymentBreakdown['cash']['count'] ?> bills</small>
            </div>

            <div class="payment-overview-card">
                <span>UPI Payments</span>
                <strong><?= money($paymentBreakdown['upi']['amount']) ?></strong>
                <small><?= $paymentBreakdown['upi']['count'] ?> bills</small>
            </div>

            <div class="payment-overview-card">
                <span>Card Payments</span>
                <strong><?= money($paymentBreakdown['card']['amount']) ?></strong>
                <small><?= $paymentBreakdown['card']['count'] ?> bills</small>
            </div>

        </div>

    </section>

    <section class="sales-content">

        <h2>Transaction History</h2>

        <div class="sales-table-wrap">
            <table class="sales-table">

                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Date & Time</th>
                        <th>Cashier</th>
                        <th>Subtotal</th>
                        <th>Discount</th>
                        <th>GST</th>
                        <th>Total</th>
                        <th>Payment</th>
                        <th>Receipt</th>
                    </tr>
                </thead>

                <tbody>
                    <?php if (!$sales): ?>
                        <tr>
                            <td colspan="9" class="empty-state">
                                No sales found for the selected filters.
                            </td>
                        </tr>
                    <?php else: ?>

                        <?php foreach ($sales as $sale): ?>
                            <tr>
                                <td>
                                    <strong><?= e($sale['invoice_no'] ?: ('SALE-' . $sale['id'])) ?></strong>
                                </td>

                                <td>
                                    <?= e(date('d M Y, h:i A', strtotime($sale['created_at']))) ?>
                                </td>

                                <td><?= e($sale['cashier']) ?></td>

                                <td><?= money($sale['subtotal']) ?></td>

                                <td><?= money($sale['discount']) ?></td>

                                <td><?= money($sale['gst']) ?></td>

                                <td>
                                    <strong><?= money($sale['total']) ?></strong>
                                </td>

                                <td><?= e(strtoupper($sale['payment_methods'] ?: 'N/A')) ?></td>

                                <td>
                                    <a
                                        class="receipt-link"
                                        href="receipt.php?id=<?= (int) $sale['id'] ?>"
                                        target="_blank"
                                        rel="noopener"
                                    >
                                        View Receipt
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>

                    <?php endif; ?>
                </tbody>

            </table>
        </div>

        <p style="margin-top:12px;color:#64748b;font-size:11px;">
            Showing up to 200 matching transactions.
        </p>

    </section>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
