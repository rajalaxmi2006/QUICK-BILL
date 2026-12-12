<?php require_once __DIR__ . '/../config/db.php';
auth();
function csrf()
{
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}
function posted()
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return false;
    if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) exit('Invalid request. Reload the page.');
    return true;
}
function all($sql, $args = [])
{
    global $db;
    $q = $db->prepare($sql);
    $q->execute($args);
    return $q->fetchAll();
}
function table($heads, $rows)
{
    echo '<table><tr><th>' . implode('</th><th>', $heads) . '</th></tr>';
    foreach ($rows as $r) echo '<tr><td>' . implode('</td><td>', $r) . '</td></tr>';
    echo $rows ? '</table>' : '</table><p>No records yet.</p>';
}
?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>QuickBill POS</title>
<link rel="stylesheet" href="assets/css/style.css">
<header><b>QuickBill POS</b>
    <nav><a href="dashboard.php">Dashboard</a><a href="pos.php">Billing</a><a href="products.php">Products</a><a href="inventory.php">Inventory</a><a href="sales.php">Sales</a><a href="logout.php">Log out</a></nav>
</header>
<script src="https://cdn.jsdelivr.net/npm/lucide@0.468.0/dist/umd/lucide.min.js"></script>
<script src="assets/js/nav.js"></script>
<div class="page">