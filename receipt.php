<?php require 'config/db.php';
auth();
function rows($db, $sql, $id)
{
    $q = $db->prepare($sql);
    $q->execute([$id]);
    return $q->fetchAll();
}
$id = (int)($_GET['id'] ?? 0);
$s = rows($db, 'SELECT s.*,u.name cashier FROM sales s JOIN users u ON u.id=s.user_id WHERE s.id=?', $id)[0] ?? exit('Receipt not found'); ?>
<!doctype html>
<meta charset="utf-8">
<title><?= e($s['invoice_no']) ?></title>
<link rel="stylesheet" href="assets/css/style.css">
<div class="receipt">
    <h3>QuickBill Store</h3>
    <p>Your store address<br>GSTIN: XXXXXXXXXXXXXXX</p>
    <p><?= e($s['invoice_no']) ?><br><?= e($s['created_at']) ?><br>Cashier: <?= e($s['cashier']) ?></p>
    <hr>
    <?php foreach (rows($db, 'SELECT * FROM sale_items WHERE sale_id=?', $id) as $i): ?>
        <p><?= e($i['name']) ?><br><?= $i['qty'] ?> × <?= $i['price'] ?>, disc <?= $i['discount'] ?>, GST <?= $i['gst'] ?><b><?= $i['total'] ?></b></p>
    <?php endforeach ?>
    <hr>
    <p>Subtotal <b><?= $s['subtotal'] ?></b><br>Discount <b><?= $s['discount'] ?></b><br>GST <b><?= $s['gst'] ?></b><br>Total <b>₹<?= $s['total'] ?></b></p>
    <?php foreach (rows($db, 'SELECT * FROM payments WHERE sale_id=?', $id) as $p): ?><p><?= strtoupper($p['method']) ?> <b><?= $p['amount'] ?></b></p><?php endforeach ?>
    <p>Change <b><?= $s['change_due'] ?></b></p>
    <p>Thank you. Visit again!</p>
</div>
<p class="noprint"><button onclick="print()">Print</button> <a href="pos.php">New bill</a></p>
<script>
    addEventListener('keydown', e => {
        if (e.key === 'F9') {
            e.preventDefault();
            print()
        }
    })
</script>