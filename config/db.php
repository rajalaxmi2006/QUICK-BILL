<?php
/**
 * QuickBill POS — database connection.
 * File: config/db.php
 *
 * XAMPP defaults are host 127.0.0.1, user "root" and an empty password.
 * On Hostinger replace the four values below with the database name, user and
 * password created in hPanel > Databases.
 *
 * This folder is protected by config/.htaccess and the file prints nothing, so
 * the credentials are never sent to a browser.
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

define('DB_HOST', getenv('QB_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('QB_DB_PORT') ?: '3306');
define('DB_NAME', getenv('QB_DB_NAME') ?: 'quickbill');
define('DB_USER', getenv('QB_DB_USER') ?: 'root');
define('DB_PASS', getenv('QB_DB_PASS') !== false ? getenv('QB_DB_PASS') : '');

/**
 * Shared PDO connection (created on first use).
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        // Keep MySQL's NOW()/CURRENT_TIMESTAMP in the same time zone as PHP.
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    } catch (PDOException $e) {
        // Never show connection details to the visitor.
        error_log('QuickBill DB connection failed: ' . $e->getMessage());
        throw new RuntimeException('Database connection failed.');
    }

    return $pdo;
}
