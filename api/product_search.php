<?php
/**
 * QuickBill POS — product search API (used by the POS product grid).
 * File: api/product_search.php
 *
 * GET  q            text matched against name, SKU, barcode and brand
 *      category_id  optional category filter
 *      limit        1–100 (default 48)
 *
 * Response: { ok, products: [...], total }
 */

define('QB_APP', true);
define('QB_API', true);
require __DIR__ . '/../includes/auth.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

$pdo = db();
$query = clean_text($_GET['q'] ?? '', 100);
$categoryId = parse_int_range($_GET['category_id'] ?? '', 1, PHP_INT_MAX);
$limit = parse_int_range($_GET['limit'] ?? '48', 1, 100) ?? 48;

$where = [];
$params = [];
$order = 'p.name ASC';
$orderParams = [];

if ($query !== '') {
    $like = '%' . addcslashes($query, '\\%_') . '%';
    $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ? OR p.brand LIKE ?)';
    array_push($params, $like, $like, $like, $like);

    // Exact barcode / SKU matches first, then names that start with the query.
    $exact = barcode_candidates(normalize_barcode($query));
    $marks = implode(',', array_fill(0, count($exact), '?'));
    $order = "(p.barcode IN ($marks)) DESC, (p.sku = ?) DESC, (p.name LIKE ?) DESC, p.name ASC";
    $orderParams = array_merge($exact, [$query, addcslashes($query, '\\%_') . '%']);
}
if ($categoryId !== null) {
    $where[] = 'p.category_id = ?';
    $params[] = $categoryId;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$count = $pdo->prepare("SELECT COUNT(*) FROM products p $whereSql");
$count->execute($params);
$total = (int) $count->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT p.*, c.name AS category_name
     FROM products p LEFT JOIN categories c ON c.id = p.category_id
     $whereSql ORDER BY $order LIMIT $limit"
);
$stmt->execute(array_merge($params, $orderParams));

json_response([
    'ok'       => true,
    'products' => array_map('product_public', $stmt->fetchAll()),
    'total'    => $total,
]);
