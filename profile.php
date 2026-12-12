<?php
/**
 * QuickBill POS — change the signed-in user's password.
 * File: profile.php
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$user = current_user();
$errors = [];

if (is_post()) {
    csrf_verify();
    $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirm = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';

    $stmt = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$user['id']]);
    $hash = (string) $stmt->fetchColumn();

    if (!password_verify($current, $hash)) {
        $errors[] = 'Your current password is not correct.';
    }
    if (strlen($new) < 8 || strlen($new) > 72) {
        $errors[] = 'The new password must be 8 to 72 characters long.';
    } elseif (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) {
        $errors[] = 'The new password must contain at least one letter and one number.';
    }
    if ($new !== $confirm) {
        $errors[] = 'The new password and its confirmation do not match.';
    }
    if (!$errors && password_verify($new, $hash)) {
        $errors[] = 'Choose a password that is different from the current one.';
    }

    if (!$errors) {
        db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        session_regenerate_id(true);
        flash('success', 'Your password has been changed.');
        redirect('dashboard.php');
    }
}

$pageTitle = 'Change password';
$pageSubtitle = 'Signed in as ' . $user['username'];
$activeNav = 'profile';
require __DIR__ . '/includes/header.php';
?>

<div class="card card-narrow">
    <div class="card-head">
        <div>
            <h2>Account security</h2>
            <p>Passwords are stored only as a one-way hash and can never be read back.</p>
        </div>
    </div>
    <form method="post" action="profile.php" class="card-body form-stack" autocomplete="off">
        <?= csrf_field() ?>

        <?php if ($errors): ?>
            <div class="alert alert-error" role="alert">
                <i data-lucide="circle-alert"></i>
                <div><?= implode('<br>', array_map('e', $errors)) ?></div>
            </div>
        <?php endif; ?>

        <div class="field">
            <label for="current_password">Current password</label>
            <input type="password" id="current_password" name="current_password" autocomplete="current-password" required>
        </div>
        <div class="field">
            <label for="new_password">New password</label>
            <input type="password" id="new_password" name="new_password" minlength="8" maxlength="72" autocomplete="new-password" required>
            <small class="hint">At least 8 characters with a letter and a number.</small>
        </div>
        <div class="field">
            <label for="confirm_password">Confirm new password</label>
            <input type="password" id="confirm_password" name="confirm_password" minlength="8" maxlength="72" autocomplete="new-password" required>
        </div>

        <div class="form-actions">
            <a href="dashboard.php" class="btn btn-ghost">Cancel</a>
            <button type="submit" class="btn btn-primary"><i data-lucide="shield-check"></i>Update password</button>
        </div>
    </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
