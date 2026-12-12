<?php
/**
 * QuickBill POS — administrator login.
 * File: login.php
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = '';
$username = '';

if (is_post()) {
    csrf_verify();
    $username = clean_text($_POST['username'] ?? '', 50);
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if ($username === '' || $password === '') {
        $error = 'Enter your username and password.';
    } else {
        $result = attempt_login($username, $password);
        if ($result['ok']) {
            flash('success', $result['message']);
            redirect('dashboard.php');
        }
        $error = $result['message'];
    }
}

$notices = take_flashes();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#090E1F">
    <title>Sign in · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/png" href="<?= e(asset('assets/images/logo.png')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset('assets/css/style.css')) ?>">
</head>
<body class="auth-page">
<main class="auth-shell">
    <section class="auth-hero" aria-hidden="true">
        <div class="auth-hero-inner">
            <div class="auth-brand">
                <img src="<?= e(asset('assets/images/logo.png')) ?>" alt="" width="48" height="48">
                <span>QuickBill <em>POS</em></span>
            </div>
            <h2>Scan. Bill. Done.</h2>
            <p>Fast billing, live inventory and camera barcode scanning for your retail counter.</p>
            <ul class="auth-points">
                <li><i data-lucide="scan-barcode"></i><span>Scan any barcode with your phone or webcam</span></li>
                <li><i data-lucide="wallet-cards"></i><span>Split payments across cash, UPI and card</span></li>
                <li><i data-lucide="boxes"></i><span>Stock updates itself with every sale</span></li>
                <li><i data-lucide="printer"></i><span>58&nbsp;mm and 80&nbsp;mm thermal receipts</span></li>
            </ul>
        </div>
    </section>

    <section class="auth-panel">
        <form class="auth-card" method="post" action="login.php" novalidate>
            <div class="auth-card-brand">
                <img src="<?= e(asset('assets/images/logo.png')) ?>" alt="" width="44" height="44">
            </div>
            <h1>Welcome back</h1>
            <p class="auth-sub">Sign in to open the billing counter.</p>

            <?php foreach ($notices as $notice): ?>
                <div class="alert alert-<?= $notice['type'] === 'success' ? 'success' : 'info' ?>">
                    <i data-lucide="<?= $notice['type'] === 'success' ? 'circle-check' : 'info' ?>"></i>
                    <div><?= e($notice['message']) ?></div>
                </div>
            <?php endforeach; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-error" role="alert">
                    <i data-lucide="circle-alert"></i>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <?= csrf_field() ?>

            <div class="field">
                <label for="username">Username</label>
                <div class="input-icon">
                    <i data-lucide="user"></i>
                    <input type="text" id="username" name="username" value="<?= e($username) ?>" maxlength="50"
                           autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
                </div>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="input-icon">
                    <i data-lucide="lock"></i>
                    <input type="password" id="password" name="password" autocomplete="current-password" required>
                    <button type="button" class="input-icon-btn" id="togglePassword" aria-label="Show password">
                        <i data-lucide="eye"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary btn-lg btn-block">
                <i data-lucide="log-in"></i>Sign in
            </button>

            <p class="auth-foot">Protected area · <?= e(SHOP_NAME) ?></p>
        </form>
    </section>
</main>

<script src="<?= e(asset('assets/vendor/lucide.min.js')) ?>"></script>
<script>
    lucide.createIcons();
    document.getElementById('togglePassword').addEventListener('click', function () {
        var input = document.getElementById('password');
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    });
</script>
</body>
</html>
