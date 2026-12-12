<?php
/**
 * QuickBill POS — sidebar navigation.
 * File: includes/sidebar.php  (included by includes/header.php)
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$navLowStock = (int) db()->query('SELECT COUNT(*) FROM products WHERE stock_qty <= low_stock_threshold')->fetchColumn();
$navHeldBills = held_bill_count(db());

$navGroups = [
    'Overview' => [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'href' => 'dashboard.php'],
    ],
    'Sell' => [
        ['key' => 'pos', 'label' => 'POS Billing', 'icon' => 'scan-barcode', 'href' => 'pos.php', 'badge' => $navHeldBills, 'badge_class' => 'badge-cyan', 'badge_title' => 'Held bills'],
        ['key' => 'sales', 'label' => 'Sales', 'icon' => 'receipt-text', 'href' => 'sales.php'],
    ],
    'Catalog' => [
        ['key' => 'products', 'label' => 'Products', 'icon' => 'package', 'href' => 'products.php'],
        ['key' => 'categories', 'label' => 'Categories', 'icon' => 'tags', 'href' => 'categories.php'],
        ['key' => 'inventory', 'label' => 'Inventory', 'icon' => 'warehouse', 'href' => 'inventory.php', 'badge' => $navLowStock, 'badge_class' => 'badge-amber', 'badge_title' => 'Low-stock products'],
    ],
];
?>
<aside class="sidebar" id="sidebar" aria-label="Main navigation">
    <a class="sidebar-brand" href="dashboard.php">
        <img src="<?= e(asset('assets/images/logo.png')) ?>" alt="" width="40" height="40">
        <span>
            <strong>QuickBill</strong>
            <small>Point of Sale</small>
        </span>
    </a>

    <nav class="sidebar-nav">
        <?php foreach ($navGroups as $groupLabel => $navItems): ?>
            <p class="sidebar-group"><?= e($groupLabel) ?></p>
            <?php foreach ($navItems as $navItem): ?>
                <a href="<?= e($navItem['href']) ?>"
                   class="sidebar-link<?= $activeNav === $navItem['key'] ? ' is-active' : '' ?>"
                   <?= $activeNav === $navItem['key'] ? 'aria-current="page"' : '' ?>>
                    <i data-lucide="<?= e($navItem['icon']) ?>"></i>
                    <span><?= e($navItem['label']) ?></span>
                    <?php if (!empty($navItem['badge'])): ?>
                        <em class="nav-badge <?= e($navItem['badge_class']) ?>" title="<?= e($navItem['badge_title']) ?>"><?= (int) $navItem['badge'] ?></em>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-foot">
        <div class="sidebar-shop">
            <i data-lucide="store"></i>
            <span>
                <strong><?= e(SHOP_NAME) ?></strong>
                <small>v<?= e(APP_VERSION) ?></small>
            </span>
        </div>
    </div>
</aside>
<div class="sidebar-backdrop" id="sidebarBackdrop" hidden></div>
