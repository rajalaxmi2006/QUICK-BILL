<?php
/**
 * QuickBill POS — dashboard.
 * File: dashboard.php
 * Every figure on this page is read live from MySQL.
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$today = date('Y-m-d');
$todayStart = $today . ' 00:00:00';
$tomorrowStart = date('Y-m-d', strtotime('+1 day')) . ' 00:00:00';

// ---- Headline numbers --------------------------------------------------------
$totalProducts = (int) $pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
$totalCategories = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();

$allSales = $pdo->query('SELECT COUNT(*) AS bills, COALESCE(SUM(total_amount), 0) AS revenue FROM sales')->fetch();

$stmt = $pdo->prepare(
    'SELECT COUNT(*) AS bills, COALESCE(SUM(total_amount), 0) AS revenue,
            COALESCE(SUM(gst_amount), 0) AS gst, COALESCE(SUM(discount_amount), 0) AS discount,
            COALESCE(SUM(item_count), 0) AS units
     FROM sales WHERE created_at >= ? AND created_at < ?'
);
$stmt->execute([$todayStart, $tomorrowStart]);
$todaySales = $stmt->fetch();

$yesterdayStart = date('Y-m-d', strtotime('-1 day')) . ' 00:00:00';
$stmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0) FROM sales WHERE created_at >= ? AND created_at < ?');
$stmt->execute([$yesterdayStart, $todayStart]);
$yesterdayRevenue = (float) $stmt->fetchColumn();

// ---- Inventory overview ------------------------------------------------------
$inventory = $pdo->query(
    'SELECT COALESCE(SUM(stock_qty), 0) AS units,
            COALESCE(SUM(stock_qty * purchase_price), 0) AS cost_value,
            COALESCE(SUM(stock_qty * selling_price), 0) AS retail_value,
            COALESCE(SUM(stock_qty <= 0), 0) AS out_count,
            COALESCE(SUM(stock_qty > 0 AND stock_qty <= low_stock_threshold), 0) AS low_count,
            COALESCE(SUM(stock_qty > low_stock_threshold), 0) AS ok_count
     FROM products'
)->fetch();
$lowStockTotal = (int) $inventory['out_count'] + (int) $inventory['low_count'];

$lowStock = $pdo->query(
    'SELECT p.id, p.name, p.sku, p.stock_qty, p.low_stock_threshold, p.unit, c.name AS category_name
     FROM products p LEFT JOIN categories c ON c.id = p.category_id
     WHERE p.stock_qty <= p.low_stock_threshold
     ORDER BY p.stock_qty ASC, p.name ASC LIMIT 7'
)->fetchAll();

// ---- Sales summary: last 7 days --------------------------------------------
$weekStart = date('Y-m-d', strtotime('-6 days')) . ' 00:00:00';
$stmt = $pdo->prepare(
    'SELECT DATE(created_at) AS day, COUNT(*) AS bills, SUM(total_amount) AS revenue
     FROM sales WHERE created_at >= ? GROUP BY DATE(created_at)'
);
$stmt->execute([$weekStart]);
$byDay = [];
foreach ($stmt->fetchAll() as $row) {
    $byDay[$row['day']] = $row;
}
$week = [];
$weekMax = 0.0;
$weekRevenue = 0.0;
$weekBills = 0;
for ($i = 6; $i >= 0; $i--) {
    $day = date('Y-m-d', strtotime("-$i days"));
    $revenue = (float) ($byDay[$day]['revenue'] ?? 0);
    $bills = (int) ($byDay[$day]['bills'] ?? 0);
    $week[] = ['day' => $day, 'label' => date('D', strtotime($day)), 'revenue' => $revenue, 'bills' => $bills];
    $weekMax = max($weekMax, $revenue);
    $weekRevenue += $revenue;
    $weekBills += $bills;
}

// ---- Today's payment mix ------------------------------------------------------
$stmt = $pdo->prepare(
    'SELECT pm.method, COALESCE(SUM(pm.amount), 0) AS amount
     FROM payments pm JOIN sales s ON s.id = pm.sale_id
     WHERE s.created_at >= ? AND s.created_at < ? GROUP BY pm.method'
);
$stmt->execute([$todayStart, $tomorrowStart]);
$mix = ['cash' => 0.0, 'upi' => 0.0, 'card' => 0.0];
foreach ($stmt->fetchAll() as $row) {
    $mix[$row['method']] = (float) $row['amount'];
}
$mixTotal = array_sum($mix);

// ---- Recent sales & best sellers ---------------------------------------------
$recentSales = $pdo->query(
    'SELECT s.id, s.invoice_no, s.customer_name, s.item_count, s.total_amount, s.created_at,
            (SELECT GROUP_CONCAT(DISTINCT pm.method ORDER BY pm.method SEPARATOR ",") FROM payments pm WHERE pm.sale_id = s.id) AS methods
     FROM sales s ORDER BY s.id DESC LIMIT 7'
)->fetchAll();

$stmt = $pdo->prepare(
    'SELECT si.product_name, SUM(si.quantity) AS qty, SUM(si.line_total) AS revenue
     FROM sale_items si JOIN sales s ON s.id = si.sale_id
     WHERE s.created_at >= ?
     GROUP BY si.product_name ORDER BY qty DESC, revenue DESC LIMIT 5'
);
$stmt->execute([date('Y-m-d', strtotime('-29 days')) . ' 00:00:00']);
$topProducts = $stmt->fetchAll();
$topMax = $topProducts ? (int) $topProducts[0]['qty'] : 0;

$todayRevenue = (float) $todaySales['revenue'];
if ($yesterdayRevenue > 0) {
    $trend = ($todayRevenue - $yesterdayRevenue) / $yesterdayRevenue * 100;
    $trendText = ($trend >= 0 ? '+' : '') . number_format($trend, 0) . '% vs yesterday';
    $trendClass = $trend >= 0 ? 'up' : 'down';
} else {
    $trendText = (int) $todaySales['bills'] . ' bill' . ((int) $todaySales['bills'] === 1 ? '' : 's') . ' today';
    $trendClass = 'flat';
}

$pageTitle = 'Dashboard';
$pageSubtitle = 'Live overview of ' . SHOP_NAME;
$activeNav = 'dashboard';
require __DIR__ . '/includes/header.php';
?>

<section class="stat-grid">
    <article class="stat-card stat-featured">
        <div class="stat-icon"><i data-lucide="indian-rupee"></i></div>
        <div class="stat-body">
            <p class="stat-label">Today's revenue</p>
            <p class="stat-value"><?= e(money($todayRevenue)) ?></p>
            <p class="stat-meta trend-<?= e($trendClass) ?>"><?= e($trendText) ?></p>
        </div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-cyan"><i data-lucide="receipt-text"></i></div>
        <div class="stat-body">
            <p class="stat-label">Total sales</p>
            <p class="stat-value"><?= number_format((int) $allSales['bills']) ?></p>
            <p class="stat-meta"><?= e(money($allSales['revenue'])) ?> all time</p>
        </div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-purple"><i data-lucide="package"></i></div>
        <div class="stat-body">
            <p class="stat-label">Total products</p>
            <p class="stat-value"><?= number_format($totalProducts) ?></p>
            <p class="stat-meta"><?= number_format((int) $inventory['units']) ?> units in stock</p>
        </div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-lavender"><i data-lucide="tags"></i></div>
        <div class="stat-body">
            <p class="stat-label">Categories</p>
            <p class="stat-value"><?= number_format($totalCategories) ?></p>
            <p class="stat-meta"><a href="categories.php">Manage categories</a></p>
        </div>
    </article>
    <article class="stat-card">
        <div class="stat-icon <?= $lowStockTotal > 0 ? 'tone-amber' : 'tone-emerald' ?>"><i data-lucide="triangle-alert"></i></div>
        <div class="stat-body">
            <p class="stat-label">Low-stock products</p>
            <p class="stat-value"><?= number_format($lowStockTotal) ?></p>
            <p class="stat-meta"><?= (int) $inventory['out_count'] ?> out of stock</p>
        </div>
    </article>
</section>

<section class="dash-grid">
    <article class="card dash-chart">
        <div class="card-head">
            <div>
                <h2>Sales summary</h2>
                <p>Last 7 days · <?= e(money($weekRevenue)) ?> from <?= $weekBills ?> bill<?= $weekBills === 1 ? '' : 's' ?></p>
            </div>
            <a href="sales.php" class="btn btn-ghost btn-sm">View sales<i data-lucide="arrow-right"></i></a>
        </div>
        <div class="card-body">
            <div class="bar-chart" role="img" aria-label="Revenue for the last seven days">
                <?php foreach ($week as $bar): ?>
                    <?php $height = $weekMax > 0 ? max(2, round($bar['revenue'] / $weekMax * 100)) : 2; ?>
                    <div class="bar-col<?= $bar['day'] === $today ? ' is-today' : '' ?>">
                        <span class="bar-value"><?= $bar['revenue'] > 0 ? e(CURRENCY_SYMBOL . number_format($bar['revenue'], 0)) : '' ?></span>
                        <div class="bar-track">
                            <div class="bar-fill<?= $bar['revenue'] <= 0 ? ' is-empty' : '' ?>" style="height: <?= (int) $height ?>%"
                                 title="<?= e(date('d M', strtotime($bar['day'])) . ': ' . money($bar['revenue']) . ' · ' . $bar['bills'] . ' bills') ?>"></div>
                        </div>
                        <span class="bar-label"><?= e($bar['label']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="summary-row">
                <div><span>Bills today</span><strong><?= (int) $todaySales['bills'] ?></strong></div>
                <div><span>Units sold today</span><strong><?= (int) $todaySales['units'] ?></strong></div>
                <div><span>GST collected today</span><strong><?= e(money($todaySales['gst'])) ?></strong></div>
                <div><span>Discounts today</span><strong><?= e(money($todaySales['discount'])) ?></strong></div>
            </div>
        </div>
    </article>

    <article class="card">
        <div class="card-head">
            <div>
                <h2>Inventory overview</h2>
                <p>Stock value and health</p>
            </div>
            <a href="inventory.php" class="btn btn-ghost btn-sm">Inventory<i data-lucide="arrow-right"></i></a>
        </div>
        <div class="card-body">
            <?php
            $healthTotal = max(1, $totalProducts);
            $okPct = (int) $inventory['ok_count'] / $healthTotal * 100;
            $lowPct = (int) $inventory['low_count'] / $healthTotal * 100;
            $outPct = (int) $inventory['out_count'] / $healthTotal * 100;
            ?>
            <div class="health-bar" role="img" aria-label="Stock health">
                <span class="seg seg-ok" style="width: <?= round($okPct, 2) ?>%"></span>
                <span class="seg seg-low" style="width: <?= round($lowPct, 2) ?>%"></span>
                <span class="seg seg-out" style="width: <?= round($outPct, 2) ?>%"></span>
            </div>
            <ul class="legend">
                <li><i class="dot dot-ok"></i>In stock<strong><?= (int) $inventory['ok_count'] ?></strong></li>
                <li><i class="dot dot-low"></i>Low stock<strong><?= (int) $inventory['low_count'] ?></strong></li>
                <li><i class="dot dot-out"></i>Out of stock<strong><?= (int) $inventory['out_count'] ?></strong></li>
            </ul>
            <dl class="kv">
                <div><dt>Units on hand</dt><dd><?= number_format((int) $inventory['units']) ?></dd></div>
                <div><dt>Stock value (cost)</dt><dd><?= e(money($inventory['cost_value'])) ?></dd></div>
                <div><dt>Stock value (retail)</dt><dd><?= e(money($inventory['retail_value'])) ?></dd></div>
            </dl>

            <h3 class="mini-title">Today's payment mix</h3>
            <?php if ($mixTotal > 0): ?>
                <div class="mix">
                    <?php foreach (['cash' => 'Cash', 'upi' => 'UPI', 'card' => 'Card'] as $method => $label): ?>
                        <div class="mix-row">
                            <span><?= e($label) ?></span>
                            <div class="mix-track"><div class="mix-fill mix-<?= e($method) ?>" style="width: <?= round($mix[$method] / $mixTotal * 100, 2) ?>%"></div></div>
                            <strong><?= e(money($mix[$method])) ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="muted small">No payments recorded today yet.</p>
            <?php endif; ?>
        </div>
    </article>

    <article class="card dash-wide">
        <div class="card-head">
            <div>
                <h2>Recent sales</h2>
                <p>Latest completed bills</p>
            </div>
            <a href="sales.php" class="btn btn-ghost btn-sm">All sales<i data-lucide="arrow-right"></i></a>
        </div>
        <?php if ($recentSales): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th class="num">Items</th>
                        <th>Paid by</th>
                        <th class="num">Total</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recentSales as $sale): ?>
                        <tr>
                            <td><a class="link-strong" href="sales.php?id=<?= (int) $sale['id'] ?>"><?= e($sale['invoice_no']) ?></a></td>
                            <td class="nowrap"><?= e(qb_date($sale['created_at'], 'd M, h:i A')) ?></td>
                            <td><?= $sale['customer_name'] ? e($sale['customer_name']) : '<span class="muted">Walk-in</span>' ?></td>
                            <td class="num"><?= (int) $sale['item_count'] ?></td>
                            <td>
                                <?php foreach (array_filter(explode(',', (string) $sale['methods'])) as $method): ?>
                                    <span class="chip chip-<?= e($method) ?>"><?= e(strtoupper($method)) ?></span>
                                <?php endforeach; ?>
                            </td>
                            <td class="num strong"><?= e(money($sale['total_amount'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div class="empty">
                <i data-lucide="receipt-text"></i>
                <h3>No sales yet</h3>
                <p>Completed bills will appear here as soon as you make the first sale.</p>
                <a href="pos.php" class="btn btn-primary btn-sm"><i data-lucide="scan-barcode"></i>Open POS</a>
            </div>
        <?php endif; ?>
    </article>

    <article class="card">
        <div class="card-head">
            <div>
                <h2>Low-stock alerts</h2>
                <p>At or below the reorder level</p>
            </div>
            <a href="inventory.php?filter=alerts" class="btn btn-ghost btn-sm">View all<i data-lucide="arrow-right"></i></a>
        </div>
        <?php if ($lowStock): ?>
            <ul class="alert-list">
                <?php foreach ($lowStock as $item): ?>
                    <li>
                        <div>
                            <a class="link-strong" href="inventory.php?product_id=<?= (int) $item['id'] ?>"><?= e($item['name']) ?></a>
                            <small><?= e($item['category_name'] ?? 'Uncategorised') ?> · reorder at <?= (int) $item['low_stock_threshold'] ?></small>
                        </div>
                        <span class="badge <?= (int) $item['stock_qty'] <= 0 ? 'badge-danger' : 'badge-warning' ?>">
                            <?= (int) $item['stock_qty'] <= 0 ? 'Out' : (int) $item['stock_qty'] . ' ' . e($item['unit']) ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="empty empty-sm">
                <i data-lucide="circle-check"></i>
                <h3>Stock looks healthy</h3>
                <p>No product is at or below its reorder level.</p>
            </div>
        <?php endif; ?>
    </article>

    <article class="card dash-full">
        <div class="card-head">
            <div>
                <h2>Best sellers</h2>
                <p>Units sold in the last 30 days</p>
            </div>
        </div>
        <?php if ($topProducts): ?>
            <div class="card-body">
                <div class="rank-list">
                    <?php foreach ($topProducts as $index => $top): ?>
                        <div class="rank-row">
                            <span class="rank-no"><?= $index + 1 ?></span>
                            <span class="rank-name"><?= e($top['product_name']) ?></span>
                            <div class="rank-track"><div class="rank-fill" style="width: <?= $topMax > 0 ? round((int) $top['qty'] / $topMax * 100, 2) : 0 ?>%"></div></div>
                            <span class="rank-qty"><?= (int) $top['qty'] ?> sold</span>
                            <span class="rank-rev"><?= e(money($top['revenue'])) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php else: ?>
            <div class="empty empty-sm">
                <i data-lucide="trending-up"></i>
                <h3>No sales data yet</h3>
                <p>Your best-selling products will be ranked here.</p>
            </div>
        <?php endif; ?>
    </article>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
