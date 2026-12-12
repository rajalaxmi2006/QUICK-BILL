<?php require 'config/db.php';
header('Content-Type: application/json');
function fail($m)
{
  throw new DomainException($m);
}
try {
  if (empty($_SESSION['user'])) fail('Please log in again.');
  if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF'] ?? '')) fail('Invalid request. Reload the page.');
  $in = json_decode(file_get_contents('php://input'), true);
  if (empty($in['items'])) fail('Cart is empty.');
  $pct = fn($v) => min(100, max(0, (float)$v));
  $paise = fn($v) => (int)round((float)$v * 100);
  $rs = fn($p) => number_format($p / 100, 2, '.', '');
  usort($in['items'], fn($a, $b) => $a['id'] <=> $b['id']); // same lock order avoids deadlocks
  $db->beginTransaction();
  $find = $db->prepare('SELECT * FROM products WHERE id=? FOR UPDATE');
  $lines = [];
  $sub = $off = $tax = 0;
  $seen = [];
  foreach ($in['items'] as $i) {
    $id = (int)$i['id'];
    $qty = (int)$i['qty'];
    $find->execute([$id]);
    $p = $find->fetch();
    if (!$p || $qty < 1 || isset($seen[$id])) fail('Invalid cart item.');
    if ($qty > $p['stock']) fail('Not enough stock: ' . $p['name']);
    $seen[$id] = true;
    $gross = $paise($p['selling_price']) * $qty;
    $net = $gross - (int)round($gross * $pct($i['disc']) / 100);
    $net -= (int)round($net * $pct($in['disc']) / 100);
    $g = (int)round($net * $p['gst'] / 100);
    $sub += $gross;
    $off += $gross - $net;
    $tax += $g;
    $lines[] = [$id, $p['name'], $qty, $p['selling_price'], $rs($gross - $net), $rs($g), $rs($net + $g)];
  }
  $total = $sub - $off + $tax;
  if ($total !== (int)($in['expected'] ?? -1)) fail('Prices changed. Reload and bill again.');
  $pay = [];
  foreach (['cash', 'upi', 'card'] as $m) {
    $pay[$m] = $paise($in['pay'][$m] ?? 0);
    if ($pay[$m] < 0) fail('Invalid payment.');
  }
  $change = array_sum($pay) - $total;
  if ($change < 0) fail('Payment is incomplete.');
  if ($change > $pay['cash']) fail('Only cash can exceed the total.');
  $pay['cash'] -= $change;
  $db->prepare('INSERT INTO sales(user_id,subtotal,discount,gst,total,change_due) VALUES(?,?,?,?,?,?)')->execute([$_SESSION['user']['id'], $rs($sub), $rs($off), $rs($tax), $rs($total), $rs($change)]);
  $sale = $db->lastInsertId();
  $db->prepare('UPDATE sales SET invoice_no=? WHERE id=?')->execute(['QB-' . date('Ymd') . '-' . str_pad($sale, 5, '0', STR_PAD_LEFT), $sale]);
  foreach ($lines as $l) {
    $db->prepare('INSERT INTO sale_items(sale_id,product_id,name,qty,price,discount,gst,total) VALUES(?,?,?,?,?,?,?,?)')->execute([$sale, ...$l]);
    $db->prepare('UPDATE products SET stock=stock-? WHERE id=?')->execute([$l[2], $l[0]]);
    $db->prepare("INSERT INTO stock_history(product_id,change_qty,reason) VALUES(?,?,?)")->execute([$l[0], -$l[2], "Sale #$sale"]);
  }
  foreach ($pay as $m => $a) if ($a) $db->prepare('INSERT INTO payments(sale_id,method,amount) VALUES(?,?,?)')->execute([$sale, $m, $rs($a)]);
  $db->commit();
  echo json_encode(['id' => $sale]);
} catch (Throwable $x) {
  if ($db->inTransaction()) $db->rollBack();
  http_response_code(400);
  echo json_encode(['error' => $x instanceof DomainException ? $x->getMessage() : 'Sale not saved. Try again.']);
}
