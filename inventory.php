<?php require 'includes/header.php';
$msg = '';
if (posted()) {
  $id = (int)$_POST['product'];
  $n = (int)$_POST['qty'];
  if ($_POST['type'] === 'out') $n = -$n;
  if ((int)$_POST['qty'] < 1) $msg = 'Enter a quantity of 1 or more.';
  else {
    $db->beginTransaction();
    $q = $db->prepare('UPDATE products SET stock=stock+? WHERE id=? AND CAST(stock AS SIGNED)+?>=0');
    $q->execute([$n, $id, $n]);
    if ($q->rowCount()) {
      $db->prepare('INSERT INTO stock_history(product_id,change_qty,reason) VALUES(?,?,?)')->execute([$id, $n, $n > 0 ? 'Stock in' : 'Stock out']);
      $db->commit();
      $msg = 'Stock updated.';
    } else {
      $db->rollBack();
      $msg = 'Not enough stock.';
    }
  }
}
echo '<p class=err>' . e($msg) . '</p><form method=post class="box grid">' . csrf() . '<select name=product>';
foreach (all('SELECT * FROM products ORDER BY name') as $p) echo "<option value={$p['id']}>" . e($p['name']) . " (stock {$p['stock']})</option>";
echo '</select><select name=type><option value=in>Stock in</option><option value=out>Stock out</option></select><input name=qty type=number min=1 placeholder=Quantity required><button>Update stock</button></form><div class=box><h3>Stock history</h3>';
$id = (int)($_GET['id'] ?? 0);
table(['Date', 'Product', 'Change', 'Reason'], array_map(
  fn($r) => [$r['created_at'], "<a href='?id={$r['product_id']}'>" . e($r['name']) . '</a>', $r['change_qty'], e($r['reason'])],
  all('SELECT h.*,p.name FROM stock_history h JOIN products p ON p.id=h.product_id WHERE ?=0 OR h.product_id=? ORDER BY h.id DESC LIMIT 100', [$id, $id])
));
echo '</div></div>';
