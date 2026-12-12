<?php require 'includes/header.php';
$q = $_GET['q'] ?? '';
$from = ($_GET['from'] ?? '') ?: '2000-01-01';
$to = ($_GET['to'] ?? '') ?: date('Y-m-d');
echo '<form class="box grid"><input name=q placeholder="Invoice number" value="' . e($q) . '"><label>From<input type=date name=from value="' . e($from) . '"></label><label>To<input type=date name=to value="' . e($to) . '"></label><button>Filter</button></form><div class=box>';
table(['Invoice', 'Date', 'Cashier', 'Total', 'Payment', ''], array_map(
    fn($r) => [$r['invoice_no'], $r['created_at'], e($r['cashier']), '₹' . $r['total'], strtoupper($r['methods'] ?? ''), "<a href='receipt.php?id={$r['id']}'>View and print</a>"],
    all('SELECT s.*,u.name cashier,(SELECT GROUP_CONCAT(method) FROM payments WHERE sale_id=s.id) methods FROM sales s JOIN users u ON u.id=s.user_id WHERE s.invoice_no LIKE ? AND DATE(s.created_at) BETWEEN ? AND ? ORDER BY s.id DESC', ["%$q%", $from, $to])
));
echo '</div></div>';
