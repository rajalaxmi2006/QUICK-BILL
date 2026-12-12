<?php
/**
 * QuickBill POS — sign out.
 * File: logout.php
 * Only accepts a POST with a valid CSRF token so other sites cannot log the
 * cashier out with a stray link.
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';

if (is_post() && current_user()) {
    csrf_verify();
    logout_user();
    session_start();
    session_regenerate_id(true);
    flash('success', 'You have been signed out.');
    redirect('login.php');
}

redirect(current_user() ? 'dashboard.php' : 'login.php');
