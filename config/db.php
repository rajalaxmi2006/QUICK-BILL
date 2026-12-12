<?php
session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Strict', 'use_strict_mode' => true]);
date_default_timezone_set('Asia/Kolkata');
$db = new PDO('mysql:host=localhost;dbname=quickbill;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("SET time_zone='+05:30'");
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
function e($v)
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
function auth()
{
    if (empty($_SESSION['user'])) {
        header('Location: login.php');
        exit;
    }
}
