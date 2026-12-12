<?php
/**
 * QuickBill POS — entry point.
 * File: index.php
 * Sends signed-in users to the dashboard and everyone else to the login page.
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';

redirect(current_user() ? 'dashboard.php' : 'login.php');
