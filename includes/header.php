<?php
/**
 * QuickBill POS — shared page header (HTML head, sidebar and top bar).
 * File: includes/header.php
 *
 * Pages may set before including this file:
 *   $pageTitle    string  Title shown in the top bar and browser tab
 *   $pageSubtitle string  Small line under the title (optional)
 *   $activeNav    string  Key of the sidebar item to highlight
 *   $bodyClass    string  Extra class for <body> (optional)
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$pageTitle = $pageTitle ?? APP_NAME;
$pageSubtitle = $pageSubtitle ?? '';
$activeNav = $activeNav ?? '';
$bodyClass = $bodyClass ?? '';
$authUser = current_user();
$initials = strtoupper(mb_substr(preg_replace('/[^A-Za-z ]/', '', $authUser['name'] ?? 'U') ?: 'U', 0, 1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<?php if (session_url_param() !== ''): ?>
    <meta name="session-param" content="<?= e(session_url_param()) ?>">
<?php endif; ?>
    <meta name="currency-symbol" content="<?= e(CURRENCY_SYMBOL) ?>">
    <meta name="theme-color" content="#090E1F">
    <title><?= e($pageTitle) ?> · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="<?= e(asset('assets/images/logo.png')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset('assets/css/style.css')) ?>">
</head>
<body class="app <?= e($bodyClass) ?>">
<div class="app-shell">
    <?php require __DIR__ . '/sidebar.php'; ?>

    <div class="app-main">
        <header class="topbar">
            <button type="button" class="icon-btn topbar-menu" id="sidebarToggle" aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false">
                <i data-lucide="menu"></i>
            </button>

            <div class="topbar-title">
                <h1><?= e($pageTitle) ?></h1>
                <?php if ($pageSubtitle !== ''): ?>
                    <p><?= e($pageSubtitle) ?></p>
                <?php endif; ?>
            </div>

            <div class="topbar-actions">
                <div class="topbar-clock" id="topbarClock" aria-hidden="true">
                    <i data-lucide="calendar-clock"></i>
                    <span><?= e(date('D, d M Y')) ?></span>
                </div>

                <?php if ($activeNav !== 'pos'): ?>
                    <a href="pos.php" class="btn btn-primary btn-sm topbar-newsale">
                        <i data-lucide="scan-barcode"></i><span>New sale</span>
                    </a>
                <?php endif; ?>

                <div class="user-menu" id="userMenu">
                    <button type="button" class="user-menu-trigger" id="userMenuTrigger" aria-haspopup="true" aria-expanded="false">
                        <span class="avatar"><?= e($initials) ?></span>
                        <span class="user-menu-name">
                            <strong><?= e($authUser['name'] ?? '') ?></strong>
                            <small><?= e(ucfirst($authUser['role'] ?? '')) ?></small>
                        </span>
                        <i data-lucide="chevron-down"></i>
                    </button>
                    <div class="user-menu-panel" role="menu">
                        <a href="profile.php" role="menuitem"><i data-lucide="key-round"></i>Change password</a>
                        <form method="post" action="logout.php">
                            <?= csrf_field() ?>
                            <button type="submit" role="menuitem" class="danger"><i data-lucide="log-out"></i>Sign out</button>
                        </form>
                    </div>
                </div>
            </div>
        </header>

        <main class="content" id="content">
            <?php if (!empty($authUser['must_change_password']) && $activeNav !== 'profile'): ?>
                <div class="alert alert-warning">
                    <i data-lucide="shield-alert"></i>
                    <div>
                        <strong>You are still using the demo password.</strong>
                        Anyone who knows it can open your shop data.
                        <a href="profile.php">Set your own password now</a>.
                    </div>
                </div>
            <?php endif; ?>

            <?php foreach (take_flashes() as $flashMessage): ?>
                <?php
                $flashType = in_array($flashMessage['type'], ['success', 'error', 'warning', 'info'], true) ? $flashMessage['type'] : 'info';
                $flashIcons = ['success' => 'circle-check', 'error' => 'circle-alert', 'warning' => 'triangle-alert', 'info' => 'info'];
                ?>
                <div class="alert alert-<?= e($flashType) ?>" data-dismissible>
                    <i data-lucide="<?= e($flashIcons[$flashType]) ?>"></i>
                    <div><?= e($flashMessage['message']) ?></div>
                    <button type="button" class="alert-close" aria-label="Dismiss"><i data-lucide="x"></i></button>
                </div>
            <?php endforeach; ?>
