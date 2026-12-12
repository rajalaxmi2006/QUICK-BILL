<?php

require_once __DIR__ . '/config/db.php';
auth();

$message = '';
$messageType = 'success';
$editProduct = null;

// Handle product actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  try {

    // CSRF validation
    if (
      !isset($_POST['csrf']) ||
      !hash_equals($_SESSION['csrf'], $_POST['csrf'])
    ) {
      throw new Exception('Invalid request. Please refresh the page.');
    }

    // -----------------------------------
    // DELETE PRODUCT
    // -----------------------------------

    if (isset($_POST['delete_id'])) {

      $id = (int) $_POST['delete_id'];

      if ($id <= 0) {
        throw new Exception('Invalid product selected.');
      }

      $db->beginTransaction();

      // Prevent deleting products already used in sales
      $stmt = $db->prepare(
        "SELECT COUNT(*) FROM sale_items WHERE product_id = ?"
      );
      $stmt->execute([$id]);

      if ((int) $stmt->fetchColumn() > 0) {
        throw new Exception(
          'This product has sales history and cannot be deleted. You can set its stock to zero instead.'
        );
      }

      // Delete stock history first
      $stmt = $db->prepare(
        "DELETE FROM stock_history WHERE product_id = ?"
      );
      $stmt->execute([$id]);

      // Delete product
      $stmt = $db->prepare(
        "DELETE FROM products WHERE id = ?"
      );
      $stmt->execute([$id]);

      if ($stmt->rowCount() === 0) {
        throw new Exception('Product not found.');
      }

      $db->commit();

      header('Location: products.php?deleted=1');
      exit;
    }

    // -----------------------------------
    // ADD OR UPDATE PRODUCT
    // -----------------------------------

    $id = (int) ($_POST['id'] ?? 0);

    $name = trim($_POST['name'] ?? '');
    $sku = trim($_POST['sku'] ?? '');
    $barcode = trim($_POST['barcode'] ?? '');
    $category = trim($_POST['category'] ?? '');

    $purchaseInput = trim($_POST['purchase_price'] ?? '');
    $sellingInput = trim($_POST['selling_price'] ?? '');
    $gstInput = trim($_POST['gst'] ?? '');
    $stockInput = trim($_POST['stock'] ?? '');

    if (
      $name === '' ||
      $sku === '' ||
      $barcode === '' ||
      $category === ''
    ) {
      throw new Exception('Please fill in all required fields.');
    }

    if (
      strlen($name) > 120 ||
      strlen($sku) > 40 ||
      strlen($barcode) > 40
    ) {
      throw new Exception('One or more product fields exceed the allowed length.');
    }

    if (
      !is_numeric($purchaseInput) ||
      !is_numeric($sellingInput) ||
      !is_numeric($gstInput) ||
      !ctype_digit($stockInput)
    ) {
      throw new Exception('Please enter valid product values.');
    }

    $purchase = (float) $purchaseInput;
    $selling = (float) $sellingInput;
    $gst = (float) $gstInput;
    $stock = (int) $stockInput;

    if (
      !is_finite($purchase) ||
      !is_finite($selling) ||
      !is_finite($gst) ||
      $purchase < 0 ||
      $selling < 0 ||
      $gst < 0 ||
      $gst > 100 ||
      $stock < 0
    ) {
      throw new Exception('Please enter valid prices, GST and stock.');
    }

    $db->beginTransaction();

    // Find or create category
    $stmt = $db->prepare(
      "SELECT id FROM categories WHERE name = ?"
    );
    $stmt->execute([$category]);

    $categoryId = $stmt->fetchColumn();

    if (!$categoryId) {

      $stmt = $db->prepare(
        "INSERT INTO categories (name) VALUES (?)"
      );

      $stmt->execute([$category]);

      $categoryId = $db->lastInsertId();
    }

    // Check whether product exists while editing
    if ($id > 0) {

      $stmt = $db->prepare(
        "SELECT id FROM products WHERE id = ?"
      );
      $stmt->execute([$id]);

      if (!$stmt->fetchColumn()) {
        throw new Exception('Product not found.');
      }

      $stmt = $db->prepare("
                UPDATE products SET
                    name = ?,
                    sku = ?,
                    barcode = ?,
                    category_id = ?,
                    purchase_price = ?,
                    selling_price = ?,
                    gst = ?,
                    stock = ?
                WHERE id = ?
            ");

      $stmt->execute([
        $name,
        $sku,
        $barcode,
        $categoryId,
        $purchase,
        $selling,
        $gst,
        $stock,
        $id
      ]);

      $pid = $id;
    } else {

      $stmt = $db->prepare("
                INSERT INTO products (
                    name,
                    sku,
                    barcode,
                    category_id,
                    purchase_price,
                    selling_price,
                    gst,
                    stock
                )
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");

      $stmt->execute([
        $name,
        $sku,
        $barcode,
        $categoryId,
        $purchase,
        $selling,
        $gst,
        $stock
      ]);

      $pid = (int) $db->lastInsertId();
    }

    // -----------------------------------
    // PRODUCT IMAGE UPLOAD
    // -----------------------------------

    if (
      isset($_FILES['image']) &&
      $_FILES['image']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

      if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Image upload failed.');
      }

      if ($_FILES['image']['size'] > 3 * 1024 * 1024) {
        throw new Exception('Image must be smaller than 3 MB.');
      }

      $imageInfo = getimagesize($_FILES['image']['tmp_name']);

      if (
        !$imageInfo ||
        !in_array($imageInfo[2], [
          IMAGETYPE_JPEG,
          IMAGETYPE_PNG,
          IMAGETYPE_WEBP
        ], true)
      ) {
        throw new Exception('Only JPG, PNG and WEBP images are allowed.');
      }

      $extensions = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_WEBP => 'webp'
      ];

      $extension = $extensions[$imageInfo[2]];

      $folder = __DIR__ . '/assets/images/';

      if (!is_dir($folder)) {
        if (!mkdir($folder, 0755, true)) {
          throw new Exception('Could not create image folder.');
        }
      }

      $fileName = 'product_' . $pid . '_' .
        bin2hex(random_bytes(5)) . '.' . $extension;

      $destination = $folder . $fileName;

      if (!move_uploaded_file(
        $_FILES['image']['tmp_name'],
        $destination
      )) {
        throw new Exception('Could not save product image.');
      }

      $imagePath = 'assets/images/' . $fileName;

      $stmt = $db->prepare(
        "UPDATE products SET image = ? WHERE id = ?"
      );

      $stmt->execute([$imagePath, $pid]);
    }

    $db->commit();

    header('Location: products.php?saved=1');
    exit;
  } catch (Throwable $e) {

    if ($db->inTransaction()) {
      $db->rollBack();
    }

    if (
      $e instanceof PDOException &&
      $e->getCode() === '23000'
    ) {
      $message = 'SKU or barcode already exists. Please use unique values.';
    } else {
      $message = $e->getMessage();
    }

    $messageType = 'error';
  }
}

// -----------------------------------
// SUCCESS MESSAGES
// -----------------------------------

if (isset($_GET['saved'])) {
  $message = 'Product saved successfully.';
}

if (isset($_GET['deleted'])) {
  $message = 'Product deleted successfully.';
}

// -----------------------------------
// EDIT PRODUCT
// -----------------------------------

if (isset($_GET['edit'])) {

  $stmt = $db->prepare("
        SELECT p.*, c.name AS category_name
        FROM products p
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE p.id = ?
    ");

  $stmt->execute([(int) $_GET['edit']]);

  $editProduct = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$editProduct) {
    $message = 'Product not found.';
    $messageType = 'error';
  }
}

// -----------------------------------
// SEARCH PRODUCTS
// -----------------------------------

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT p.*, c.name AS category_name
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
";

$params = [];

if ($search !== '') {

  $sql .= "
        WHERE p.name LIKE ?
        OR p.sku LIKE ?
        OR p.barcode LIKE ?
        OR c.name LIKE ?
    ";

  $term = "%{$search}%";

  $params = [
    $term,
    $term,
    $term,
    $term
  ];
}

$sql .= " ORDER BY p.id DESC";

$stmt = $db->prepare($sql);
$stmt->execute($params);

$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

// -----------------------------------
// DASHBOARD STATISTICS
// -----------------------------------

$stats = $db->query("
    SELECT
        COUNT(*) AS total_products,
        COALESCE(SUM(stock), 0) AS total_stock,
        COALESCE(
            SUM(CASE WHEN stock <= 5 THEN 1 ELSE 0 END),
            0
        ) AS low_stock,
        COALESCE(SUM(selling_price * stock), 0) AS stock_value
    FROM products
")->fetch(PDO::FETCH_ASSOC);

// -----------------------------------
// CATEGORIES
// -----------------------------------

$categoryStmt = $db->query(
  "SELECT name FROM categories ORDER BY name"
);

$categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

// Load header only after all POST processing
require_once __DIR__ . '/includes/header.php';

?>

<div class="products-page">

  <div class="products-heading">
    <div>
      <span class="products-eyebrow" style="color:blue;">INVENTORY MANAGEMENT</span>
      <h1 style="color:aqua;">Products</h1>
      <p style="color: white;">Manage your products, pricing and stock in one place.</p>
    </div>

    <a href="#product-form" class="product-add-btn">
      <i data-lucide="plus"></i>
      Add Product
    </a>
  </div>

  <?php if ($message): ?>
    <div class="product-alert <?= e($messageType) ?>">
      <i data-lucide="<?= $messageType === 'success' ? 'check-circle' : 'alert-circle' ?>"></i>
      <?= e($message) ?>
    </div>
  <?php endif; ?>

  <div class="product-stats">

    <div class="product-stat-card">
      <div class="product-stat-icon purple">
        <i data-lucide="package"></i>
      </div>
      <div>
        <span>Total Products</span>
        <h2><?= number_format($stats['total_products']) ?></h2>
      </div>
    </div>

    <div class="product-stat-card">
      <div class="product-stat-icon blue">
        <i data-lucide="boxes"></i>
      </div>
      <div>
        <span>Total Stock Units</span>
        <h2><?= number_format($stats['total_stock']) ?></h2>
      </div>
    </div>

    <div class="product-stat-card">
      <div class="product-stat-icon orange">
        <i data-lucide="alert-triangle"></i>
      </div>
      <div>
        <span>Low Stock Products</span>
        <h2><?= number_format($stats['low_stock']) ?></h2>
      </div>
    </div>

    <div class="product-stat-card">
      <div class="product-stat-icon green">
        <i data-lucide="indian-rupee"></i>
      </div>
      <div>
        <span>Stock Value</span>
        <h2>₹<?= number_format((float) $stats['stock_value'], 2) ?></h2>
      </div>
    </div>

  </div>

  <div class="product-main-grid">

    <!-- PRODUCT FORM -->

    <section class="product-form-card" id="product-form">

      <div class="product-section-heading">
        <div>
          <h2><?= $editProduct ? 'Edit Product' : 'Add New Product' ?></h2>
          <p>Enter product information below.</p>
        </div>

        <i data-lucide="package-plus"></i>
      </div>

      <form method="POST" enctype="multipart/form-data">

        <input
          type="hidden"
          name="csrf"
          value="<?= e($_SESSION['csrf']) ?>">

        <input
          type="hidden"
          name="id"
          value="<?= (int) ($editProduct['id'] ?? 0) ?>">

        <div class="product-field">
          <label>Product Name *</label>

          <input
            type="text"
            name="name"
            maxlength="120"
            required
            placeholder="Example: Wireless Mouse"
            value="<?= e($editProduct['name'] ?? '') ?>">
        </div>

        <div class="product-form-row">

          <div class="product-field">
            <label>SKU *</label>

            <input
              type="text"
              name="sku"
              maxlength="40"
              required
              placeholder="PRD-001"
              value="<?= e($editProduct['sku'] ?? '') ?>">
          </div>

          <div class="product-field">
            <label>Barcode *</label>

            <input
              type="text"
              name="barcode"
              maxlength="40"
              required
              placeholder="8901234567890"
              value="<?= e($editProduct['barcode'] ?? '') ?>">
          </div>

        </div>

        <div class="product-field">
          <label>Category *</label>

          <input
            type="text"
            name="category"
            list="category-list"
            maxlength="60"
            required
            placeholder="Select or type category"
            value="<?= e($editProduct['category_name'] ?? '') ?>">

          <datalist id="category-list">
            <?php foreach ($categories as $cat): ?>
              <option value="<?= e($cat['name']) ?>"></option>
            <?php endforeach; ?>
          </datalist>
        </div>

        <div class="product-form-row">

          <div class="product-field">
            <label>Purchase Price (₹)</label>

            <input
              type="number"
              name="purchase_price"
              min="0"
              step="0.01"
              required
              placeholder="0.00"
              value="<?= e((string) ($editProduct['purchase_price'] ?? '')) ?>">
          </div>

          <div class="product-field">
            <label>Selling Price (₹)</label>

            <input
              type="number"
              name="selling_price"
              min="0"
              step="0.01"
              required
              placeholder="0.00"
              value="<?= e((string) ($editProduct['selling_price'] ?? '')) ?>">
          </div>

        </div>

        <div class="product-form-row">

          <div class="product-field">
            <label>GST (%)</label>

            <input
              type="number"
              name="gst"
              min="0"
              max="100"
              step="0.01"
              required
              placeholder="18"
              value="<?= e((string) ($editProduct['gst'] ?? '0')) ?>">
          </div>

          <div class="product-field">
            <label>Stock Quantity</label>

            <input
              type="number"
              name="stock"
              min="0"
              required
              placeholder="0"
              value="<?= e((string) ($editProduct['stock'] ?? '0')) ?>">
          </div>

        </div>

        <div class="product-field">

          <label>Product Image</label>

          <div class="product-upload-box">

            <input
              type="file"
              name="image"
              id="product-image"
              accept="image/jpeg,image/png,image/webp">

            <i data-lucide="cloud-upload"></i>

            <strong>Choose product image</strong>

            <span>JPG, PNG or WEBP · Maximum 3 MB</span>

          </div>

          <div id="image-preview" class="product-image-preview">

            <?php if (!empty($editProduct['image'])): ?>

              <img
                src="<?= e($editProduct['image']) ?>"
                alt="Current product image">

            <?php endif; ?>

          </div>

        </div>

        <button type="submit" class="product-submit-btn">

          <i data-lucide="<?= $editProduct ? 'save' : 'plus-circle' ?>"></i>

          <?= $editProduct ? 'Update Product' : 'Save Product' ?>

        </button>

        <?php if ($editProduct): ?>

          <a href="products.php" class="product-cancel-btn">
            Cancel Editing
          </a>

        <?php endif; ?>

      </form>

    </section>

    <!-- PRODUCT CATALOGUE -->

    <section class="product-list-card">

      <div class="product-section-heading">
        <div>
          <h2>Product Catalogue</h2>
          <p><?= count($products) ?> products found</p>
        </div>

        <i data-lucide="layout-list"></i>
      </div>

      <form method="GET" class="product-search">

        <i data-lucide="search"></i>

        <input
          type="search"
          name="search"
          placeholder="Search name, SKU, barcode..."
          value="<?= e($search) ?>">

        <button type="submit">Search</button>

        <?php if ($search !== ''): ?>
          <a href="products.php" class="product-clear-search">
            Clear
          </a>
        <?php endif; ?>

      </form>

      <div class="product-table-wrap">

        <table class="product-table">

          <thead>
            <tr>
              <th>Product</th>
              <th>SKU / Barcode</th>
              <th>Price</th>
              <th>Stock</th>
              <th>GST</th>
              <th>Actions</th>
            </tr>
          </thead>

          <tbody>

            <?php if (!$products): ?>

              <tr>
                <td colspan="6" class="product-empty">
                  <i data-lucide="package-open"></i>
                  <strong>No products found</strong>
                  <span>Try another search or add a new product.</span>
                </td>
              </tr>

            <?php endif; ?>

            <?php foreach ($products as $p): ?>

              <tr>

                <td>
                  <div class="product-info">

                    <?php if (!empty($p['image'])): ?>

                      <img
                        src="<?= e($p['image']) ?>"
                        alt="<?= e($p['name']) ?>">

                    <?php else: ?>

                      <div class="product-placeholder">
                        <i data-lucide="package"></i>
                      </div>

                    <?php endif; ?>

                    <div>
                      <strong><?= e($p['name']) ?></strong>

                      <span>
                        <?= e($p['category_name'] ?? 'Uncategorised') ?>
                      </span>
                    </div>

                  </div>
                </td>

                <td>
                  <strong><?= e($p['sku']) ?></strong>

                  <span class="product-barcode">
                    <?= e($p['barcode']) ?>
                  </span>
                </td>

                <td>
                  <strong>
                    ₹<?= number_format((float) $p['selling_price'], 2) ?>
                  </strong>
                </td>

                <td>
                  <span class="stock-badge <?= (int) $p['stock'] <= 5 ? 'low' : 'available' ?>">
                    <?= (int) $p['stock'] ?> units
                  </span>
                </td>

                <td>
                  <?= number_format((float) $p['gst'], 2) ?>%
                </td>

                <td>

                  <div class="product-actions">

                    <a
                      href="products.php?edit=<?= (int) $p['id'] ?>"
                      class="product-action edit"
                      title="Edit product">
                      <i data-lucide="pencil"></i>
                    </a>

                    <form
                      method="POST"
                      onsubmit="return confirm('Delete this product? This cannot be undone.');">

                      <input
                        type="hidden"
                        name="csrf"
                        value="<?= e($_SESSION['csrf']) ?>">

                      <input
                        type="hidden"
                        name="delete_id"
                        value="<?= (int) $p['id'] ?>">

                      <button
                        type="submit"
                        class="product-action delete"
                        title="Delete product">
                        <i data-lucide="trash-2"></i>
                      </button>

                    </form>

                  </div>

                </td>

              </tr>

            <?php endforeach; ?>

          </tbody>

        </table>

      </div>

    </section>

  </div>

</div>

<script>
  document.addEventListener('DOMContentLoaded', function() {

    const fileInput = document.getElementById('product-image');
    const preview = document.getElementById('image-preview');

    if (!fileInput || !preview) {
      return;
    }

    fileInput.addEventListener('change', function() {

      const file = this.files[0];

      if (!file) {
        return;
      }

      const allowedTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
      ];

      if (!allowedTypes.includes(file.type)) {
        alert('Only JPG, PNG and WEBP images are allowed.');
        this.value = '';
        return;
      }

      if (file.size > 3 * 1024 * 1024) {
        alert('Image must be smaller than 3 MB.');
        this.value = '';
        return;
      }

      const reader = new FileReader();

      reader.onload = function(event) {

        preview.innerHTML = '';

        const image = document.createElement('img');

        image.src = event.target.result;
        image.alt = 'Product preview';

        preview.appendChild(image);
      };

      reader.readAsDataURL(file);

    });

  });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>