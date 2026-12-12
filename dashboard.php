<?php

require_once __DIR__ . '/includes/header.php';

// Total products
$totalProducts = (int)$db->query("
    SELECT COUNT(*) FROM products
")->fetchColumn();

// Total inventory units
$totalStock = (int)$db->query("
    SELECT COALESCE(SUM(stock), 0) FROM products
")->fetchColumn();

// Low stock products (5 or fewer)
$lowStock = (int)$db->query("
    SELECT COUNT(*) FROM products
    WHERE stock <= 5
")->fetchColumn();

// Today's sales
$todaySales = one("
    SELECT
        COUNT(*) AS bills,
        COALESCE(SUM(total), 0) AS revenue
    FROM sales
    WHERE DATE(created_at) = CURDATE()
");

// Overall revenue
$totalRevenue = (float)$db->query("
    SELECT COALESCE(SUM(total), 0)
    FROM sales
")->fetchColumn();

// Recent sales
$recentSales = all("
    SELECT
        s.id,
        s.invoice_no,
        s.total,
        s.created_at,
        u.name AS cashier
    FROM sales s
    LEFT JOIN users u ON u.id = s.user_id
    ORDER BY s.id DESC
    LIMIT 6
");

// Top-selling products
$topProducts = all("
    SELECT
        si.name,
        SUM(si.qty) AS sold_qty,
        SUM(si.total) AS revenue
    FROM sale_items si
    GROUP BY si.product_id, si.name
    ORDER BY sold_qty DESC
    LIMIT 5
");

?>

<div class="dashboard">

    <div class="dash-welcome">

        <div>
            <span class="dash-eyebrow">STORE OVERVIEW</span>

            <h1 style="color:aqua;">
                Welcome back,
                <?= e($_SESSION['user']['name'] ?? 'Admin') ?>!
            </h1>

            <p style="color: white;">
                Here's what's happening with your store today.
            </p>
        </div>

        <a href="pos.php" class="dash-primary-btn">
            <i data-lucide="scan-barcode"></i>
            Open POS
        </a>

    </div>

    <!-- Statistics -->

    <div class="stats-grid">

        <div class="stat-card">
            <div class="stat-icon purple">
                <i data-lucide="package"></i>
            </div>

            <div>
                <span>Total Products</span>
                <h2><?= number_format($totalProducts) ?></h2>
                <small>Products in catalogue</small>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon blue">
                <i data-lucide="boxes"></i>
            </div>

            <div>
                <span>Stock Units</span>
                <h2><?= number_format($totalStock) ?></h2>
                <small>Total available inventory</small>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon orange">
                <i data-lucide="alert-triangle"></i>
            </div>

            <div>
                <span>Low Stock</span>
                <h2><?= number_format($lowStock) ?></h2>
                <small>Products with 5 or fewer units</small>
            </div>
        </div>

        <div class="stat-card">
            <div class="stat-icon green">
                <i data-lucide="indian-rupee"></i>
            </div>

            <div>
                <span>Today's Revenue</span>
                <h2><?= money($todaySales['revenue'] ?? 0) ?></h2>
                <small>
                    <?= number_format((int)($todaySales['bills'] ?? 0)) ?>
                    bills today
                </small>
            </div>
        </div>

    </div>

    <!-- Revenue summary -->

    <div class="dashboard-revenue-card">

        <div>
            <span>Lifetime Sales Revenue</span>
            <h2><?= money($totalRevenue) ?></h2>
            <p>Total recorded sales across all transactions</p>
        </div>

        <div class="revenue-icon">
            <i data-lucide="trending-up"></i>
        </div>

    </div>

    <!-- Dashboard panels -->

    <div class="dashboard-panels">

        <!-- Recent transactions -->

        <section class="dashboard-panel">

            <div class="panel-heading">

                <div>
                    <h2>Recent Transactions</h2>
                    <p>Latest completed sales</p>
                </div>

                <a href="sales.php">View all</a>

            </div>

            <div class="dashboard-table-wrap">

                <table class="dashboard-table">

                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Cashier</th>
                            <th>Amount</th>
                            <th>Date</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php if (empty($recentSales)): ?>

                            <tr>
                                <td colspan="4" class="empty-state">
                                    No sales recorded yet.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($recentSales as $sale): ?>

                                <tr>
                                    <td>
                                        <strong>
                                            <?= e($sale['invoice_no']) ?>
                                        </strong>
                                    </td>

                                    <td><?= e($sale['cashier'] ?? 'Unknown') ?></td>

                                    <td>
                                        <strong><?= money($sale['total']) ?></strong>
                                    </td>

                                    <td>
                                        <?= date('d M, h:i A', strtotime($sale['created_at'])) ?>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

        <!-- Top products -->

        <section class="dashboard-panel">

            <div class="panel-heading">

                <div>
                    <h2>Top Selling Products</h2>
                    <p>Products ranked by quantity sold</p>
                </div>

                <i data-lucide="trophy"></i>

            </div>

            <div class="top-products-list">

                <?php if (empty($topProducts)): ?>

                    <div class="empty-state">
                        No product sales available yet.
                    </div>

                <?php else: ?>

                    <?php foreach ($topProducts as $index => $product): ?>

                        <div class="top-product-item">

                            <div class="top-product-rank">
                                <?= $index + 1 ?>
                            </div>

                            <div class="top-product-info">
                                <strong><?= e($product['name']) ?></strong>
                                <span>
                                    <?= number_format($product['sold_qty']) ?>
                                    units sold
                                </span>
                            </div>

                            <strong class="top-product-revenue">
                                <?= money($product['revenue']) ?>
                            </strong>

                        </div>

                    <?php endforeach; ?>

                <?php endif; ?>

            </div>

        </section>

    </div>

    <!-- Quick actions -->

    <section class="dashboard-quick-actions">

        <h2>Quick Actions</h2>

        <div class="quick-action-grid">

            <a href="pos.php">
                <i data-lucide="scan-barcode"></i>
                <span>New Sale</span>
            </a>

            <a href="products.php">
                <i data-lucide="package-plus"></i>
                <span>Add Product</span>
            </a>

            <a href="inventory.php">
                <i data-lucide="warehouse"></i>
                <span>Manage Stock</span>
            </a>

            <a href="sales.php">
                <i data-lucide="receipt"></i>
                <span>Sales History</span>
            </a>

        </div>

    </section>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>