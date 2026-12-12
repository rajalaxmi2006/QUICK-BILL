
<?php

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict',
    'use_strict_mode' => true
]);

date_default_timezone_set('Asia/Kolkata');

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=quickbill;charset=utf8mb4',
        'root',
        '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    $db->exec("SET time_zone = '+05:30'");
} catch (PDOException $e) {
    http_response_code(500);
    exit('Database connection failed. Check your MySQL configuration.');
}

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function e($value)
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

function auth()
{
    if (empty($_SESSION['user'])) {
        header('Location: login.php');
        exit;
    }
}

function csrf()
{
    return $_SESSION['csrf'] ?? '';
}

function posted()
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}
