
<?php
require 'config/db.php';

header('Content-Type: application/json');

function fail($message)
{
  throw new DomainException($message);
}

try {
  // 1. AUTHENTICATION
  if (empty($_SESSION['user'])) {
    fail('Please log in again.');
  }

  // 2. REQUEST VALIDATION
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Invalid request method.');
  }

  if (
    empty($_SESSION['csrf']) ||
    !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF'] ?? '')
  ) {
    fail('Invalid request. Reload the page.');
  }

  // 3. READ JSON INPUT
  $in = json_decode(file_get_contents('php://input'), true);

  if (!is_array($in)) {
    fail('Invalid request data.');
  }

  if (empty($in['items']) || !is_array($in['items'])) {
    fail('Cart is empty.');
  }

  if (!isset($in['pay']) || !is_array($in['pay'])) {
    fail('Invalid payment details.');
  }

  // 4. HELPERS
  $pct = fn($v) => min(100, max(0, (float)$v));

  $paise = function ($v) {
    if (!is_numeric($v) || !is_finite((float)$v)) {
      fail('Invalid payment amount.');
    }

    return (int) round((float)$v * 100);
  };

  $rs = fn($p) => number_format($p / 100, 2, '.', '');

  // 5. SORT ITEMS TO AVOID DEADLOCKS
  foreach ($in['items'] as $item) {
    if (
      !is_array($item) ||
      !isset($item['id'], $item['qty']) ||
      !is_numeric($item['id']) ||
      !is_numeric($item['qty'])
    ) {
      fail('Invalid cart item.');
    }
  }

  usort($in['items'], fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);

  $billDiscount = $pct($in['disc'] ?? 0);

  // 6. START DATABASE TRANSACTION
  $db->beginTransaction();

  $find = $db->prepare(
    'SELECT * FROM products WHERE id = ? FOR UPDATE'
  );

  $lines = [];

  $sub = 0;
  $off = 0;
  $tax = 0;

  $seen = [];

  // 7. VALIDATE PRODUCTS AND CALCULATE BILL
  foreach ($in['items'] as $i) {

    $id = (int)$i['id'];
    $qty = (int)$i['qty'];

    if ($id < 1 || $qty < 1 || isset($seen[$id])) {
      fail('Invalid cart item.');
    }

    $find->execute([$id]);

    $p = $find->fetch(PDO::FETCH_ASSOC);

    if (!$p) {
      fail('Product not found.');
    }

    if ($qty > (int)$p['stock']) {
      fail('Not enough stock: ' . $p['name']);
    }

    $seen[$id] = true;

    $itemDiscount = $pct($i['disc'] ?? 0);

    $gross = $paise($p['selling_price']) * $qty;

    $net = $gross - (int)round(
      $gross * $itemDiscount / 100
    );

    $net -= (int)round(
      $net * $billDiscount / 100
    );

    $gstRate = (float)$p['gst'];

    if (!is_finite($gstRate) || $gstRate < 0) {
      fail('Invalid GST rate for ' . $p['name']);
    }

    $gst = (int)round($net * $gstRate / 100);

    $sub += $gross;
    $off += $gross - $net;
    $tax += $gst;

    $lines[] = [
      $id,
      $p['name'],
      $qty,
      $p['selling_price'],
      $rs($gross - $net),
      $rs($gst),
      $rs($net + $gst)
    ];
  }

  // 8. FINAL BILL TOTAL
  $total = $sub - $off + $tax;

  if (
    !isset($in['expected']) ||
    !is_numeric($in['expected']) ||
    (int)$in['expected'] !== $total
  ) {
    fail('Prices changed. Reload and bill again.');
  }

  // 9. VALIDATE PAYMENT METHODS
  $pay = [];

  foreach (['cash', 'upi', 'card'] as $method) {

    $amount = $in['pay'][$method] ?? 0;

    $pay[$method] = $paise($amount);

    if ($pay[$method] < 0) {
      fail('Invalid payment amount.');
    }
  }

  $change = array_sum($pay) - $total;

  if ($change < 0) {
    fail('Payment is incomplete.');
  }

  // Only cash can produce change.
  if ($change > $pay['cash']) {
    fail('Only cash can exceed the total.');
  }

  // Deduct change from recorded cash payment.
  $pay['cash'] -= $change;

  // IMPORTANT:
  // UPI and card amounts are recorded only.
  // This code does not verify actual bank/payment receipt.

  // 10. SAVE SALE
  $stmt = $db->prepare(
    'INSERT INTO sales
        (user_id, subtotal, discount, gst, total, change_due)
        VALUES (?, ?, ?, ?, ?, ?)'
  );

  $stmt->execute([
    $_SESSION['user']['id'],
    $rs($sub),
    $rs($off),
    $rs($tax),
    $rs($total),
    $rs($change)
  ]);

  $sale = $db->lastInsertId();

  // 11. GENERATE INVOICE NUMBER
  $invoice = 'QB-' . date('Ymd') . '-' .
    str_pad($sale, 5, '0', STR_PAD_LEFT);

  $db->prepare(
    'UPDATE sales SET invoice_no = ? WHERE id = ?'
  )->execute([$invoice, $sale]);

  // 12. SAVE ITEMS AND UPDATE INVENTORY
  $insertItem = $db->prepare(
    'INSERT INTO sale_items
        (sale_id, product_id, name, qty, price, discount, gst, total)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
  );

  $updateStock = $db->prepare(
    'UPDATE products SET stock = stock - ? WHERE id = ?'
  );

  $stockHistory = $db->prepare(
    'INSERT INTO stock_history
        (product_id, change_qty, reason)
        VALUES (?, ?, ?)'
  );

  foreach ($lines as $l) {

    $insertItem->execute([
      $sale,
      ...$l
    ]);

    $updateStock->execute([
      $l[2],
      $l[0]
    ]);

    $stockHistory->execute([
      $l[0],
      -$l[2],
      "Sale #$sale"
    ]);
  }

  // 13. SAVE PAYMENT RECORDS
  $insertPayment = $db->prepare(
    'INSERT INTO payments (sale_id, method, amount)
        VALUES (?, ?, ?)'
  );

  foreach ($pay as $method => $amount) {

    if ($amount > 0) {
      $insertPayment->execute([
        $sale,
        $method,
        $rs($amount)
      ]);
    }
  }

  // 14. COMMIT TRANSACTION
  $db->commit();

  echo json_encode([
    'success' => true,
    'id' => $sale,
    'invoice_no' => $invoice,
    'total' => $rs($total),
    'change' => $rs($change)
  ]);
} catch (Throwable $x) {

  if ($db->inTransaction()) {
    $db->rollBack();
  }

  http_response_code(400);

  echo json_encode([
    'error' => $x instanceof DomainException
      ? $x->getMessage()
      : 'Sale not saved. Try again.'
  ]);
}
