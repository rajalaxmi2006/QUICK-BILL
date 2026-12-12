<?php
require_once __DIR__ . '/config/db.php';
auth();

$error = '';

if (posted()) {
  $token = $_POST['csrf_token'] ?? '';

  if (!is_string($token) || !hash_equals(csrf(), $token)) {
    $error = 'Invalid security token. Please refresh the page and try again.';
  } else {
    $productId = filter_var(
      $_POST['product_id'] ?? null,
      FILTER_VALIDATE_INT
    );

    $movement = $_POST['movement'] ?? '';
    $quantity = filter_var(
      $_POST['quantity'] ?? null,
      FILTER_VALIDATE_INT
    );

    $reason = trim($_POST['reason'] ?? '');

    if (!$productId || $productId < 1) {
      $error = 'Please select a valid product.';
    } elseif (!in_array($movement, ['in', 'out'], true)) {
      $error = 'Please select a valid stock movement.';
    } elseif ($quantity === false || $quantity < 1 || $quantity > 1000000) {
      $error = 'Enter a valid quantity between 1 and 1,000,000.';
    } elseif (strlen($reason) > 60) {
      $error = 'Reason must not exceed 60 characters.';
    } else {
      $reason = $reason !== '' ? $reason : (
        $movement === 'in' ? 'Manual stock in' : 'Manual stock out'
      );

      $changeQty = $movement === 'in' ? $quantity : -$quantity;

      try {
        $db->beginTransaction();

        $productStmt = $db->prepare("
                    SELECT id, name, stock
                    FROM products
                    WHERE id = ?
                    FOR UPDATE
                ");
        $productStmt->execute([$productId]);
        $product = $productStmt->fetch();

        if (!$product) {
          throw new RuntimeException('Selected product was not found.');
        }

        $currentStock = (int) $product['stock'];
        $newStock = $currentStock + $changeQty;

        if ($newStock < 0) {
          throw new RuntimeException(
            'Insufficient stock. Available quantity: ' . $currentStock
          );
        }

        $updateStmt = $db->prepare("
                    UPDATE products
                    SET stock = ?
                    WHERE id = ?
                ");
        $updateStmt->execute([$newStock, $productId]);

        $historyStmt = $db->prepare("
                    INSERT INTO stock_history
                        (product_id, change_qty, reason)
                    VALUES (?, ?, ?)
                ");
        $historyStmt->execute([
          $productId,
          $changeQty,
          $reason
        ]);

        $db->commit();

        header('Location: inventory.php?updated=1');
        exit;
      } catch (Throwable $exception) {
        if ($db->inTransaction()) {
          $db->rollBack();
        }

        $error = $exception instanceof RuntimeException
          ? $exception->getMessage()
          : 'Unable to update inventory. Please try again.';
      }
    }
  }
}

// Inventory summary
$summary = $db->query("
    SELECT
        COUNT(*) AS total_products,
        COALESCE(SUM(stock), 0) AS total_stock,
        COALESCE(SUM(CASE WHEN stock <= 5 THEN 1 ELSE 0 END), 0) AS low_stock,
        COALESCE(SUM(purchase_price * stock), 0) AS stock_value
    FROM products
")->fetch();

// Products for stock adjustment form
$products = $db->query("
    SELECT id, name, sku, stock
    FROM products
    ORDER BY name ASC
")->fetchAll();

// Recent stock movement history
$history = $db->query("
    SELECT
        h.id,
        h.product_id,
        h.change_qty,
        h.reason,
        h.created_at,
        p.name AS product_name,
        p.sku AS product_sku
    FROM stock_history h
    LEFT JOIN products p ON p.id = h.product_id
    ORDER BY h.id DESC
    LIMIT 50
")->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<div class="inventory-page">

  <div class="inventory-heading">
    <div>
      <h1 style="color:aqua;">Inventory Management</h1>
      <p style="color: white;">Monitor stock levels and manage product stock movements.</p>
    </div>
  </div>

  <?php if (isset($_GET['updated'])): ?>
    <div style="
            padding:12px 15px;
            border-radius:8px;
            color:#047857;
            background:#d1fae5;
            font-size:12px;
            font-weight:600;
        ">
      Inventory updated successfully.
    </div>
  <?php endif; ?>

  <?php if ($error !== ''): ?>
    <div style="
            padding:12px 15px;
            border-radius:8px;
            color:#b91c1c;
            background:#fee2e2;
            font-size:12px;
            font-weight:600;
        ">
      <?= e($error) ?>
    </div>
  <?php endif; ?>

  <div class="inventory-stats">

    <div class="inventory-card">
      <span>Total Products</span>
      <h2><?= number_format((int) $summary['total_products']) ?></h2>
    </div>

    <div class="inventory-card">
      <span>Total Stock Units</span>
      <h2><?= number_format((int) $summary['total_stock']) ?></h2>
    </div>

    <div class="inventory-card">
      <span>Low Stock Products (5 or less)</span>
      <h2><?= number_format((int) $summary['low_stock']) ?></h2>
    </div>

  </div>

  <div class="inventory-card">
    <span>Total Inventory Purchase Value</span>
    <h2><?= money($summary['stock_value']) ?></h2>
  </div>

  <div class="inventory-layout">

    <!-- Stock adjustment form -->
    <section class="inventory-form">

      <h2>Adjust Stock</h2>

      <?php if (!$products): ?>
        <p style="color:#64748b;font-size:12px;">
          No products available. Add products before adjusting stock.
        </p>
      <?php else: ?>

        <form method="POST" action="inventory.php">

          <input
            type="hidden"
            name="csrf_token"
            value="<?= e(csrf()) ?>">

          <div class="form-group">
            <label for="product_id">Select Product</label>

            <select id="product_id" name="product_id" required>
              <option value="">Choose a product</option>

              <?php foreach ($products as $product): ?>
                <option
                  value="<?= (int) $product['id'] ?>"
                  <?= (string) ($_POST['product_id'] ?? '') === (string) $product['id'] ? 'selected' : '' ?>>
                  <?= e($product['name']) ?>
                  (<?= e($product['sku']) ?>)
                  - Stock: <?= (int) $product['stock'] ?>
                </option>
              <?php endforeach; ?>

            </select>
          </div>

          <div class="form-group">
            <label for="movement">Stock Movement</label>

            <select id="movement" name="movement" required>
              <option value="in" <?= ($_POST['movement'] ?? 'in') === 'in' ? 'selected' : '' ?>>
                Stock In (+)
              </option>

              <option value="out" <?= ($_POST['movement'] ?? '') === 'out' ? 'selected' : '' ?>>
                Stock Out (-)
              </option>
            </select>
          </div>

          <div class="form-group">
            <label for="quantity">Quantity</label>

            <input
              type="number"
              id="quantity"
              name="quantity"
              min="1"
              max="1000000"
              step="1"
              value="<?= e($_POST['quantity'] ?? '1') ?>"
              required>
          </div>

          <div class="form-group">
            <label for="reason">Reason</label>

            <input
              type="text"
              id="reason"
              name="reason"
              maxlength="60"
              placeholder="e.g. New stock purchase"
              value="<?= e($_POST['reason'] ?? '') ?>">
          </div>

          <button type="submit">
            Update Inventory
          </button>

        </form>

      <?php endif; ?>

    </section>

    <!-- Stock movement history -->
    <section class="inventory-history">

      <h2>Recent Stock Movements</h2>

      <div class="inventory-table-wrap">

        <table class="inventory-table">

          <thead>
            <tr>
              <th>Product</th>
              <th>SKU</th>
              <th>Movement</th>
              <th>Quantity</th>
              <th>Reason</th>
              <th>Date</th>
            </tr>
          </thead>

          <tbody>

            <?php if (!$history): ?>

              <tr>
                <td colspan="6" class="empty-state">
                  No stock movements recorded yet.
                </td>
              </tr>

            <?php else: ?>

              <?php foreach ($history as $item): ?>

                <?php
                $isStockIn = (int) $item['change_qty'] > 0;
                $movementClass = $isStockIn ? 'stock-in' : 'stock-out';
                $movementLabel = $isStockIn ? 'Stock In' : 'Stock Out';
                ?>

                <tr>

                  <td>
                    <strong><?= e($item['product_name'] ?? 'Deleted product') ?></strong>
                  </td>

                  <td><?= e($item['product_sku'] ?? 'N/A') ?></td>

                  <td>
                    <span class="<?= $movementClass ?>">
                      <?= e($movementLabel) ?>
                    </span>
                  </td>

                  <td>
                    <strong class="<?= $movementClass ?>">
                      <?= $isStockIn ? '+' : '' ?><?= number_format((int) $item['change_qty']) ?>
                    </strong>
                  </td>

                  <td><?= e($item['reason']) ?></td>

                  <td>
                    <?= e(date('d M Y, h:i A', strtotime($item['created_at']))) ?>
                  </td>

                </tr>

              <?php endforeach; ?>

            <?php endif; ?>

          </tbody>

        </table>

      </div>

      <p style="margin-top:12px;color:#64748b;font-size:11px;">
        Showing the latest 50 stock movements.
      </p>

    </section>

  </div>

</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>