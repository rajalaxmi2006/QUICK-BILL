<?php
/**
 * QuickBill POS — sales list, daily summary and sale details.
 * File: sales.php
 *
 * sales.php                      list (invoice search + date filter + totals)
 * sales.php?tab=daily            day-by-day summary for the chosen period
 * sales.php?id=12                details of one sale with its payment breakdown
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$activeNav = 'sales';
$methodLabels = ['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card'];

/* ==========================================================================
 * VIEW: one sale
 * ========================================================================== */
if (isset($_GET['id'])) {
    $saleId = parse_int_range($_GET['id'], 1, PHP_INT_MAX);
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

    $inclusive = (int) $sale['prices_include_gst'] === 1;
    $profit = 0;
    foreach ($items as $item) {
        $profit += to_paise($item['taxable_amount']) - to_paise($item['purchase_price']) * (int) $item['quantity'];
    }

    $pageTitle = 'Invoice ' . $sale['invoice_no'];
    $pageSubtitle = qb_date($sale['created_at'], 'd M Y, h:i A');
    require __DIR__ . '/includes/header.php';
    ?>
    <div class="toolbar">
        <a href="sales.php" class="back-link"><i data-lucide="arrow-left"></i>All sales</a>
        <div class="toolbar-actions">
            <a href="receipt.php?id=<?= (int) $sale['id'] ?>&w=58" class="btn btn-secondary"><i data-lucide="receipt"></i>58 mm receipt</a>
            <a href="receipt.php?id=<?= (int) $sale['id'] ?>&w=80" class="btn btn-primary"><i data-lucide="printer"></i>80 mm receipt</a>
        </div>
    </div>

    <div class="sale-grid">
        <section class="card sale-items">
            <div class="card-head">
                <div>
                    <h2>Items sold</h2>
                    <p><?= (int) $sale['item_count'] ?> unit<?= (int) $sale['item_count'] === 1 ? '' : 's' ?> in <?= count($items) ?> line<?= count($items) === 1 ? '' : 's' ?></p>
                </div>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Product</th>
                        <th class="num">Qty</th>
                        <th class="num">Price</th>
                        <th class="num">Discount</th>
                        <th class="num">GST</th>
                        <th class="num">Line total</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td>
                                <?php if ($item['product_id']): ?>
                                    <a class="link-strong" href="products.php?action=view&id=<?= (int) $item['product_id'] ?>"><?= e($item['product_name']) ?></a>
                                <?php else: ?>
                                    <strong><?= e($item['product_name']) ?></strong> <span class="chip">Deleted product</span>
                                <?php endif; ?>
                                <small class="mono muted block"><?= e($item['sku']) ?><?= $item['barcode'] ? ' · ' . e($item['barcode']) : '' ?></small>
                            </td>
                            <td class="num"><?= (int) $item['quantity'] ?></td>
                            <td class="num"><?= e(money($item['unit_price'])) ?></td>
                            <td class="num"><?= (float) $item['discount_amount'] > 0 ? '− ' . e(money($item['discount_amount'])) : '<span class="muted">—</span>' ?></td>
                            <td class="num"><?= e(money($item['gst_amount'])) ?> <small class="muted">(<?= e(pct($item['gst_percent'])) ?>%)</small></td>
                            <td class="num strong"><?= e(money($item['line_total'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <dl class="totals">
                <div><dt>Subtotal</dt><dd><?= e(money($sale['subtotal'])) ?></dd></div>
                <?php if ((float) $sale['discount_amount'] > 0): ?>
                    <div><dt>Discount<?= $sale['discount_type'] === 'percent' ? ' (' . e(pct($sale['discount_value'])) . '%)' : '' ?></dt>
                        <dd class="text-success">− <?= e(money($sale['discount_amount'])) ?></dd></div>
                <?php endif; ?>
                <?php if ($inclusive): ?>
                    <div><dt>Includes GST</dt><dd><?= e(money($sale['gst_amount'])) ?></dd></div>
                <?php else: ?>
                    <div><dt>Taxable value</dt><dd><?= e(money($sale['taxable_amount'])) ?></dd></div>
                    <div><dt>GST</dt><dd>+ <?= e(money($sale['gst_amount'])) ?></dd></div>
                <?php endif; ?>
                <div class="totals-grand"><dt>Total</dt><dd><?= e(money($sale['total_amount'])) ?></dd></div>
            </dl>
        </section>

        <div class="sale-side">
            <section class="card">
                <div class="card-head"><div><h2>Payment breakdown</h2></div></div>
                <div class="card-body">
                    <ul class="pay-list">
                        <?php foreach ($payments as $payment): ?>
                            <li>
                                <span class="chip chip-<?= e($payment['method']) ?>"><?= e(strtoupper($payment['method'])) ?></span>
                                <div>
                                    <?php if ($payment['method'] === 'cash'): ?>
                                        <small>Tendered <?= e(money($payment['amount_tendered'])) ?></small>
                                    <?php elseif ((int) $payment['is_demo'] === 1): ?>
                                        <small>Recorded by cashier · demo, no gateway<?= $payment['reference'] ? ' · Ref ' . e($payment['reference']) : '' ?></small>
                                    <?php endif; ?>
                                </div>
                                <strong><?= e(money($payment['amount'])) ?></strong>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <dl class="kv">
                        <div><dt>Amount received</dt><dd><?= e(money($sale['amount_received'])) ?></dd></div>
                        <div><dt>Change returned</dt><dd><?= e(money($sale['change_due'])) ?></dd></div>
                    </dl>
                </div>
            </section>

            <section class="card">
                <div class="card-head"><div><h2>Sale information</h2></div></div>
                <dl class="kv card-body">
                    <div><dt>Invoice no.</dt><dd class="mono"><?= e($sale['invoice_no']) ?></dd></div>
                    <div><dt>Date &amp; time</dt><dd><?= e(qb_date($sale['created_at'], 'd M Y, h:i A')) ?></dd></div>
                    <div><dt>Cashier</dt><dd><?= e($sale['cashier'] ?? '—') ?></dd></div>
                    <div><dt>Customer</dt><dd><?= $sale['customer_name'] ? e($sale['customer_name']) : 'Walk-in' ?></dd></div>
                    <div><dt>Pricing</dt><dd><?= $inclusive ? 'Prices include GST' : 'GST added to prices' ?></dd></div>
                    <div><dt>Gross profit</dt><dd><?= e(money($profit / 100)) ?></dd></div>
                </dl>
            </section>
        </div>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

/* ==========================================================================
 * VIEW: list / daily summary
 * ========================================================================== */
$tab = ($_GET['tab'] ?? '') === 'daily' ? 'daily' : 'list';
$search = clean_text($_GET['q'] ?? '', 60);

/** A valid Y-m-d date from the query string, or '' . */
$dateParam = static function (string $key): string {
    $value = is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return ($date && $date->format('Y-m-d') === $value) ? $value : '';
};
$from = $dateParam('from');
$to = $dateParam('to');
if ($from !== '' && $to !== '' && $from > $to) {
    [$from, $to] = [$to, $from];
}

// Quick ranges
$today = date('Y-m-d');
$ranges = [
    'today' => ['Today', $today, $today],
    'week'  => ['Last 7 days', date('Y-m-d', strtotime('-6 days')), $today],
    'month' => ['This month', date('Y-m-01'), $today],
];

$where = [];
$params = [];
if ($search !== '') {
    $like = '%' . addcslashes($search, '\\%_') . '%';
    $where[] = '(s.invoice_no LIKE ? OR s.customer_name LIKE ?)';
    array_push($params, $like, $like);
}
if ($from !== '') {
    $where[] = 's.created_at >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[] = 's.created_at < ?';
    $params[] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$queryBase = array_filter(['q' => $search, 'from' => $from, 'to' => $to], 'strlen');

// Totals for everything that matches the filters (not just the visible page).
$stmt = $pdo->prepare(
    "SELECT COUNT(*) AS bills, COALESCE(SUM(s.total_amount), 0) AS revenue, COALESCE(SUM(s.gst_amount), 0) AS gst,
            COALESCE(SUM(s.discount_amount), 0) AS discount, COALESCE(SUM(s.item_count), 0) AS units
     FROM sales s $whereSql"
);
$stmt->execute($params);
$totals = $stmt->fetch();
$totalBills = (int) $totals['bills'];
$average = $totalBills > 0 ? (float) $totals['revenue'] / $totalBills : 0;

$stmt = $pdo->prepare(
    "SELECT p.method, COALESCE(SUM(p.amount), 0) AS amount
     FROM payments p JOIN sales s ON s.id = p.sale_id $whereSql GROUP BY p.method"
);
$stmt->execute($params);
$byMethod = ['cash' => 0.0, 'upi' => 0.0, 'card' => 0.0];
foreach ($stmt->fetchAll() as $row) {
    $byMethod[$row['method']] = (float) $row['amount'];
}

$filtered = (bool) $where;
$pageTitle = 'Sales';
$pageSubtitle = number_format($totalBills) . ' bill' . ($totalBills === 1 ? '' : 's') . ($filtered ? ' match your filters' : ' recorded');
require __DIR__ . '/includes/header.php';
?>

<section class="stat-grid stat-grid-4">
    <article class="stat-card stat-featured">
        <div class="stat-icon"><i data-lucide="indian-rupee"></i></div>
        <div class="stat-body"><p class="stat-label"><?= $filtered ? 'Revenue (filtered)' : 'Total revenue' ?></p>
            <p class="stat-value"><?= e(money($totals['revenue'])) ?></p>
            <p class="stat-meta"><?= number_format($totalBills) ?> bill<?= $totalBills === 1 ? '' : 's' ?> · <?= number_format((int) $totals['units']) ?> units</p></div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-cyan"><i data-lucide="calculator"></i></div>
        <div class="stat-body"><p class="stat-label">Average bill</p><p class="stat-value"><?= e(money($average)) ?></p>
            <p class="stat-meta">per invoice</p></div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-purple"><i data-lucide="landmark"></i></div>
        <div class="stat-body"><p class="stat-label">GST collected</p><p class="stat-value"><?= e(money($totals['gst'])) ?></p>
            <p class="stat-meta">Discounts given <?= e(money($totals['discount'])) ?></p></div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-emerald"><i data-lucide="wallet-cards"></i></div>
        <div class="stat-body"><p class="stat-label">Payment split</p>
            <p class="stat-split">
                <span><em>Cash</em><?= e(money($byMethod['cash'])) ?></span>
                <span><em>UPI</em><?= e(money($byMethod['upi'])) ?></span>
                <span><em>Card</em><?= e(money($byMethod['card'])) ?></span>
            </p></div>
    </article>
</section>

<div class="toolbar">
    <div class="tabs" role="tablist">
        <a href="sales.php?<?= e(http_build_query($queryBase)) ?>" class="tab<?= $tab === 'list' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $tab === 'list' ? 'true' : 'false' ?>">
            <i data-lucide="receipt-text"></i>Invoices</a>
        <a href="sales.php?<?= e(http_build_query(['tab' => 'daily'] + $queryBase)) ?>" class="tab<?= $tab === 'daily' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $tab === 'daily' ? 'true' : 'false' ?>">
            <i data-lucide="calendar-days"></i>Daily summary</a>
    </div>
    <div class="quick-ranges">
        <?php foreach ($ranges as $range): ?>
            <a class="chip-btn<?= $from === $range[1] && $to === $range[2] ? ' is-active' : '' ?>"
               href="sales.php?<?= e(http_build_query(array_filter(['tab' => $tab === 'daily' ? 'daily' : '', 'q' => $search, 'from' => $range[1], 'to' => $range[2]], 'strlen'))) ?>"><?= e($range[0]) ?></a>
        <?php endforeach; ?>
    </div>
</div>

<form method="get" action="sales.php" class="filters filters-bar" role="search">
    <?php if ($tab === 'daily'): ?><input type="hidden" name="tab" value="daily"><?php endif; ?>
    <div class="input-icon filter-search">
        <i data-lucide="search"></i>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search invoice number or customer" aria-label="Search invoices" maxlength="60">
    </div>
    <label class="date-field"><span>From</span><input type="date" name="from" value="<?= e($from) ?>" max="<?= e($today) ?>"></label>
    <label class="date-field"><span>To</span><input type="date" name="to" value="<?= e($to) ?>" max="<?= e($today) ?>"></label>
    <button type="submit" class="btn btn-secondary"><i data-lucide="filter"></i>Apply</button>
    <?php if ($queryBase): ?>
        <a href="sales.php<?= $tab === 'daily' ? '?tab=daily' : '' ?>" class="btn btn-ghost">Clear</a>
    <?php endif; ?>
</form>

<?php if ($tab === 'daily'): ?>
    <?php
    $stmt = $pdo->prepare(
        "SELECT DATE(s.created_at) AS day, COUNT(*) AS bills, SUM(s.item_count) AS units, SUM(s.subtotal) AS subtotal,
                SUM(s.discount_amount) AS discount, SUM(s.gst_amount) AS gst, SUM(s.total_amount) AS revenue
         FROM sales s $whereSql
         GROUP BY DATE(s.created_at) ORDER BY day DESC LIMIT 366"
    );
    $stmt->execute($params);
    $days = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT DATE(s.created_at) AS day, p.method, SUM(p.amount) AS amount
         FROM payments p JOIN sales s ON s.id = p.sale_id $whereSql
         GROUP BY DATE(s.created_at), p.method"
    );
    $stmt->execute($params);
    $dayMethods = [];
    foreach ($stmt->fetchAll() as $row) {
        $dayMethods[$row['day']][$row['method']] = (float) $row['amount'];
    }
    ?>
    <div class="card">
        <?php if ($days): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th class="num">Bills</th>
                        <th class="num">Units</th>
                        <th class="num">Discounts</th>
                        <th class="num">GST</th>
                        <th class="num">Cash</th>
                        <th class="num">UPI</th>
                        <th class="num">Card</th>
                        <th class="num">Revenue</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($days as $day): ?>
                        <tr>
                            <td class="nowrap">
                                <a class="link-strong" href="sales.php?<?= e(http_build_query(['from' => $day['day'], 'to' => $day['day']])) ?>"><?= e(date('D, d M Y', strtotime($day['day']))) ?></a>
                                <?php if ($day['day'] === $today): ?><span class="chip chip-info">Today</span><?php endif; ?>
                            </td>
                            <td class="num"><?= (int) $day['bills'] ?></td>
                            <td class="num"><?= (int) $day['units'] ?></td>
                            <td class="num"><?= e(money($day['discount'])) ?></td>
                            <td class="num"><?= e(money($day['gst'])) ?></td>
                            <td class="num"><?= e(money($dayMethods[$day['day']]['cash'] ?? 0)) ?></td>
                            <td class="num"><?= e(money($dayMethods[$day['day']]['upi'] ?? 0)) ?></td>
                            <td class="num"><?= e(money($dayMethods[$day['day']]['card'] ?? 0)) ?></td>
                            <td class="num strong"><?= e(money($day['revenue'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                    <tr>
                        <th>Total</th>
                        <th class="num"><?= number_format($totalBills) ?></th>
                        <th class="num"><?= number_format((int) $totals['units']) ?></th>
                        <th class="num"><?= e(money($totals['discount'])) ?></th>
                        <th class="num"><?= e(money($totals['gst'])) ?></th>
                        <th class="num"><?= e(money($byMethod['cash'])) ?></th>
                        <th class="num"><?= e(money($byMethod['upi'])) ?></th>
                        <th class="num"><?= e(money($byMethod['card'])) ?></th>
                        <th class="num"><?= e(money($totals['revenue'])) ?></th>
                    </tr>
                    </tfoot>
                </table>
            </div>
        <?php else: ?>
            <div class="empty">
                <i data-lucide="calendar-days"></i>
                <h3>No sales in this period</h3>
                <p>Choose a different date range, or make a sale in the POS.</p>
            </div>
        <?php endif; ?>
    </div>

<?php else: ?>
    <?php
    $page = parse_int_range($_GET['page'] ?? '1', 1, 100000) ?? 1;
    $perPage = 15;
    $pages = max(1, (int) ceil($totalBills / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT s.id, s.invoice_no, s.created_at, s.customer_name, s.item_count, s.discount_amount, s.gst_amount, s.total_amount,
                u.name AS cashier,
                (SELECT GROUP_CONCAT(DISTINCT p.method ORDER BY p.method SEPARATOR ',') FROM payments p WHERE p.sale_id = s.id) AS methods
         FROM sales s LEFT JOIN users u ON u.id = s.user_id
         $whereSql ORDER BY s.id DESC LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute($params);
    $sales = $stmt->fetchAll();
    ?>
    <div class="card">
        <?php if ($sales): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Date &amp; time</th>
                        <th>Customer</th>
                        <th class="num">Items</th>
                        <th>Paid by</th>
                        <th class="num">Discount</th>
                        <th class="num">GST</th>
                        <th class="num">Total</th>
                        <th class="actions-col">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sales as $sale): ?>
                        <tr>
                            <td><a class="link-strong mono" href="sales.php?id=<?= (int) $sale['id'] ?>"><?= e($sale['invoice_no']) ?></a>
                                <small class="muted block"><?= e($sale['cashier'] ?? '—') ?></small></td>
                            <td class="nowrap"><?= e(qb_date($sale['created_at'], 'd M Y, h:i A')) ?></td>
                            <td><?= $sale['customer_name'] ? e($sale['customer_name']) : '<span class="muted">Walk-in</span>' ?></td>
                            <td class="num"><?= (int) $sale['item_count'] ?></td>
                            <td>
                                <?php foreach (array_filter(explode(',', (string) $sale['methods'])) as $method): ?>
                                    <span class="chip chip-<?= e($method) ?>"><?= e(strtoupper($method)) ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td class="num"><?= (float) $sale['discount_amount'] > 0 ? e(money($sale['discount_amount'])) : '<span class="muted">—</span>' ?></td>
                            <td class="num"><?= e(money($sale['gst_amount'])) ?></td>
                            <td class="num strong"><?= e(money($sale['total_amount'])) ?></td>
                            <td class="actions-col">
                                <a class="icon-btn" href="sales.php?id=<?= (int) $sale['id'] ?>" title="Sale details"><i data-lucide="eye"></i></a>
                                <a class="icon-btn" href="receipt.php?id=<?= (int) $sale['id'] ?>" title="Receipt"><i data-lucide="printer"></i></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($pages > 1): ?>
                <nav class="pagination" aria-label="Pages">
                    <span class="muted">Showing <?= $offset + 1 ?>–<?= min($offset + $perPage, $totalBills) ?> of <?= $totalBills ?></span>
                    <div class="pagination-links">
                        <?php if ($page > 1): ?>
                            <a class="btn btn-ghost btn-sm" href="sales.php?<?= e(http_build_query($queryBase + ['page' => $page - 1])) ?>"><i data-lucide="chevron-left"></i>Prev</a>
                        <?php endif; ?>
                        <span class="page-now">Page <?= $page ?> of <?= $pages ?></span>
                        <?php if ($page < $pages): ?>
                            <a class="btn btn-ghost btn-sm" href="sales.php?<?= e(http_build_query($queryBase + ['page' => $page + 1])) ?>">Next<i data-lucide="chevron-right"></i></a>
                        <?php endif; ?>
                    </div>
                </nav>
            <?php endif; ?>
        <?php else: ?>
            <div class="empty">
                <i data-lucide="receipt-text"></i>
                <h3><?= $filtered ? 'No invoices match your filters' : 'No sales yet' ?></h3>
                <p><?= $filtered ? 'Try another invoice number or date range.' : 'Completed bills are listed here with their payments.' ?></p>
                <a href="<?= $filtered ? 'sales.php' : 'pos.php' ?>" class="btn btn-primary btn-sm"><?= $filtered ? 'Clear filters' : 'Open POS' ?></a>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
