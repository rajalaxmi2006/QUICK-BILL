<?php

require_once __DIR__ . '/../config/db.php';

auth();

/* Fetch multiple database rows */
function all($sql, $args = [])
{
    global $db;

    $stmt = $db->prepare($sql);
    $stmt->execute($args);

    return $stmt->fetchAll();
}

/* Fetch one database row */
function one($sql, $args = [])
{
    global $db;

    $stmt = $db->prepare($sql);
    $stmt->execute($args);

    return $stmt->fetch();
}

/* Format Indian currency */
function money($amount)
{
    return '₹' . number_format((float)$amount, 2);
}

$currentPage = basename($_SERVER['PHP_SELF']);

$navigation = [
    'dashboard.php' => [
        'label' => 'Dashboard',
        'icon' => 'layout-dashboard'
    ],
    'pos.php' => [
        'label' => 'POS Billing',
        'icon' => 'scan-barcode'
    ],
    'products.php' => [
        'label' => 'Products',
        'icon' => 'package'
    ],
    'inventory.php' => [
        'label' => 'Inventory',
        'icon' => 'warehouse'
    ],
    'sales.php' => [
        'label' => 'Sales History',
        'icon' => 'receipt'
    ]
];

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
        content="width=device-width, initial-scale=1.0">

    <title>QuickBill POS</title>

    <meta name="theme-color" content="#0f172a">

    <link rel="stylesheet"
        href="/quickbill-pos/assets/css/style.css?v=1">

    <link rel="preconnect" href="https://fonts.googleapis.com">

    <link rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <script src="https://unpkg.com/lucide@latest"></script>

</head>

<body>

    <header class="main-header">

        <div class="header-container">

            <a href="dashboard.php" class="brand">

                <div class="brand-icon">
                    <i data-lucide="shopping-bag"></i>
                </div>

                <div class="brand-text">
                    <strong>QuickBill</strong>
                    <span>POS SYSTEM</span>
                </div>

            </a>

            <nav class="main-nav">

                <?php foreach ($navigation as $url => $item): ?>

                    <a href="<?= e($url) ?>"
                        class="<?= $currentPage === $url ? 'active' : '' ?>">

                        <i data-lucide="<?= e($item['icon']) ?>"></i>

                        <span><?= e($item['label']) ?></span>

                    </a>

                <?php endforeach; ?>

            </nav>

            <div class="header-user">

                <div class="user-avatar">
                    <i data-lucide="user"></i>
                </div>

                <div class="user-info">
                    <strong>
                        <?= e($_SESSION['user']['name'] ?? 'User') ?>
                    </strong>
                    <span>Administrator</span>
                </div>

                <a href="logout.php"
                    class="logout-link"
                    title="Logout">

                    <i data-lucide="log-out"></i>

                </a>

            </div>

        </div>

    </header>

    <main class="page">

        <script>
            document.addEventListener('DOMContentLoaded', function() {
                if (window.lucide) {
                    lucide.createIcons();
                }
            });
        </script>
<div class="video-overlayer">
        <div class="video-background">
    <video autoplay muted loop playsinline>
        <source src="/quickbill-pos/assets/video/sale4.mp4"
                type="video/mp4">
    </video>
</div>
</div>