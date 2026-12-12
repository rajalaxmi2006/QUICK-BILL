<?php
/**
 * QuickBill POS — product management.
 * File: products.php
 *
 *   products.php                      list, search, filter by category
 *   products.php?action=add           add form
 *   products.php?action=edit&id=5     edit form
 *   products.php?action=view&id=5     product details
 *   POST action=save | delete         create/update or delete a product
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$action = $_GET['action'] ?? 'list';
$errors = [];
$old = null;

$categories = $pdo->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
$categoryIds = array_map('intval', array_column($categories, 'id'));

/* --------------------------------------------------------------------------
 * POST: save / delete
 * -------------------------------------------------------------------------- */
if (is_post()) {
    csrf_verify();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'delete') {
        $id = parse_int_range($_POST['id'] ?? '', 1, PHP_INT_MAX);
        $stmt = $pdo->prepare('SELECT id, name, image FROM products WHERE id = ?');
        $stmt->execute([$id ?? 0]);
        $product = $stmt->fetch();
        if ($product) {
            // Sold invoices keep their own copy of the product name and prices
            // (sale_items), so deleting a product never damages sales history.
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$product['id']]);
            delete_product_image($product['image']);
            flash('success', 'Product "' . $product['name'] . '" deleted.');
        } else {
            flash('error', 'That product no longer exists.');
        }
        redirect('products.php');
    }

    if ($postAction === 'save') {
        $id = parse_int_range($_POST['id'] ?? '', 1, PHP_INT_MAX);
        $existing = null;
        if ($id) {
            $stmt = $pdo->prepare('SELECT * FROM products WHERE id = ?');
            $stmt->execute([$id]);
            $existing = $stmt->fetch();
            if (!$existing) {
                flash('error', 'That product no longer exists.');
                redirect('products.php');
            }
        }

        // ---- Read & validate every field on the server ----
        $old = [
            'id'                  => $id,
            'name'                => clean_text($_POST['name'] ?? '', 190),
            'brand'               => clean_text($_POST['brand'] ?? '', 120),
            'category_id'         => parse_int_range($_POST['category_id'] ?? '', 1, PHP_INT_MAX),
            'sku'                 => clean_text($_POST['sku'] ?? '', 64),
            'barcode'             => normalize_barcode($_POST['barcode'] ?? ''),
            'description'         => clean_multiline($_POST['description'] ?? '', 2000),
            'purchase_price'      => trim((string) ($_POST['purchase_price'] ?? '')),
            'selling_price'       => trim((string) ($_POST['selling_price'] ?? '')),
            'gst_percent'         => trim((string) ($_POST['gst_percent'] ?? '')),
            'stock_qty'           => trim((string) ($_POST['stock_qty'] ?? '0')),
            'low_stock_threshold' => trim((string) ($_POST['low_stock_threshold'] ?? '')),
            'unit'                => clean_text($_POST['unit'] ?? '', 20),
            'image'               => $existing['image'] ?? null,
        ];

        if (mb_strlen($old['name']) < 2) {
            $errors['name'] = 'Enter a product name (at least 2 characters).';
        }

        if ($old['category_id'] !== null && !in_array($old['category_id'], $categoryIds, true)) {
            $errors['category_id'] = 'Choose a valid category.';
        }

        if ($old['sku'] !== '') {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._\-\/]{0,63}$/', $old['sku'])) {
                $errors['sku'] = 'SKU may contain letters, numbers, dots, dashes, slashes and underscores.';
            } else {
                $stmt = $pdo->prepare('SELECT id FROM products WHERE sku = ? AND id <> ?');
                $stmt->execute([$old['sku'], $id ?? 0]);
                if ($stmt->fetchColumn()) {
                    $errors['sku'] = 'Another product already uses this SKU.';
                }
            }
        }

        if ($old['barcode'] !== '') {
            if (!is_acceptable_barcode($old['barcode'])) {
                $errors['barcode'] = 'A barcode must be 3 to 128 characters long.';
            } else {
                $clash = find_product_by_barcode($pdo, $old['barcode'], null, $id);
                if ($clash) {
                    $errors['barcode'] = 'This barcode already belongs to "' . $clash['name'] . '".';
                }
            }
        }

        $purchase = $old['purchase_price'] === '' ? '0.00' : parse_money($old['purchase_price']);
        if ($purchase === null) {
            $errors['purchase_price'] = 'Enter a valid purchase price (for example 95.50).';
        }

        $selling = parse_money($old['selling_price']);
        if ($selling === null || (float) $selling <= 0) {
            $errors['selling_price'] = 'Enter a selling price greater than zero.';
        }

        $gst = $old['gst_percent'] === '' ? '0.00' : parse_gst($old['gst_percent']);
        if ($gst === null) {
            $errors['gst_percent'] = 'GST must be between 0 and 100.';
        }

        $threshold = $old['low_stock_threshold'] === ''
            ? DEFAULT_LOW_STOCK_THRESHOLD
            : parse_int_range($old['low_stock_threshold'], 0, 100000);
        if ($threshold === null) {
            $errors['low_stock_threshold'] = 'The low-stock level must be a whole number from 0 to 100000.';
        }

        $initialStock = 0;
        if (!$existing) {
            $initialStock = parse_int_range($old['stock_qty'] === '' ? '0' : $old['stock_qty'], 0, 1000000);
            if ($initialStock === null) {
                $errors['stock_qty'] = 'Opening stock must be a whole number from 0 to 1,000,000.';
            }
        }

        $unit = $old['unit'] !== '' ? $old['unit'] : 'pcs';

        // ---- Image upload (optional) ----
        $newImage = null;
        $hasUpload = isset($_FILES['image']) && ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($hasUpload && !$errors) {
            $upload = save_uploaded_product_image($_FILES['image']);
            if ($upload['ok']) {
                $newImage = $upload['file'];
            } else {
                $errors['image'] = $upload['error'];
            }
        } elseif ($hasUpload) {
            $errors['image'] = $errors['image'] ?? 'Fix the errors above, then choose the image again.';
        }
        $removeImage = !empty($_POST['remove_image']);

        if (!$errors) {
            $pdo->beginTransaction();
            try {
                $sku = $old['sku'] !== '' ? $old['sku'] : ($existing['sku'] ?? generate_sku($pdo));
                $barcode = $old['barcode'] !== '' ? $old['barcode'] : null;

                if ($existing) {
                    $image = $existing['image'];
                    if ($newImage !== null) {
                        $image = $newImage;
                    } elseif ($removeImage) {
                        $image = null;
                    }
                    // The remembered barcode type only stays valid while the barcode is unchanged.
                    $barcodeFormat = $barcode === $existing['barcode'] ? $existing['barcode_format'] : null;
                    $pdo->prepare(
                        'UPDATE products SET category_id = ?, name = ?, brand = ?, sku = ?, barcode = ?, barcode_format = ?, description = ?,
                                purchase_price = ?, selling_price = ?, gst_percent = ?, low_stock_threshold = ?, unit = ?, image = ?
                         WHERE id = ?'
                    )->execute([
                        $old['category_id'], $old['name'], $old['brand'] !== '' ? $old['brand'] : null, $sku, $barcode, $barcodeFormat,
                        $old['description'] !== '' ? $old['description'] : null,
                        $purchase, $selling, $gst, $threshold, $unit, $image, $existing['id'],
                    ]);
                    $pdo->commit();
                    if ($image !== $existing['image']) {
                        delete_product_image($existing['image']);
                    }
                    flash('success', 'Product "' . $old['name'] . '" updated.');
                    redirect('products.php?action=view&id=' . (int) $existing['id']);
                }

                $pdo->prepare(
                    'INSERT INTO products (category_id, name, brand, sku, barcode, description, purchase_price, selling_price,
                                           gst_percent, stock_qty, low_stock_threshold, unit, image, source)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?)'
                )->execute([
                    $old['category_id'], $old['name'], $old['brand'] !== '' ? $old['brand'] : null, $sku, $barcode,
                    $old['description'] !== '' ? $old['description'] : null,
                    $purchase, $selling, $gst, $threshold, $unit, $newImage, 'manual',
                ]);
                $newId = (int) $pdo->lastInsertId();
                if ($initialStock > 0) {
                    change_stock($pdo, $newId, $initialStock, 'initial', 'Opening stock when the product was created', current_user_id());
                }
                $pdo->commit();
                flash('success', 'Product "' . $old['name'] . '" added.');
                redirect('products.php?action=view&id=' . $newId);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                delete_product_image($newImage);
                if ($e instanceof PDOException && $e->getCode() === '23000') {
                    $errors['general'] = 'Another product already uses this SKU or barcode.';
                } else {
                    throw $e;
                }
            }
        }

        // Validation failed: show the form again with the entered values.
        $action = $existing ? 'edit' : 'add';
    }
}

/* --------------------------------------------------------------------------
 * GET: load data for the selected view
 * -------------------------------------------------------------------------- */
$product = null;
if (in_array($action, ['edit', 'view'], true)) {
    $id = $old['id'] ?? parse_int_range($_GET['id'] ?? '', 1, PHP_INT_MAX);
    $stmt = $pdo->prepare(
        'SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?'
    );
    $stmt->execute([$id ?? 0]);
    $product = $stmt->fetch();
    if (!$product) {
        flash('error', 'Product not found.');
        redirect('products.php');
    }
}

$pageScripts = ['assets/vendor/html5-qrcode.min.js', 'assets/js/barcode-scanner.js', 'assets/js/products.js'];
$activeNav = 'products';

/* ==========================================================================
 * VIEW: add / edit form
 * ========================================================================== */
if ($action === 'add' || $action === 'edit') {
    $isEdit = $action === 'edit';
    $form = $old ?? ($isEdit ? $product : [
        'id' => null, 'name' => '', 'brand' => '', 'category_id' => null, 'sku' => '',
        'barcode' => normalize_barcode($_GET['barcode'] ?? ''), 'description' => '',
        'purchase_price' => '', 'selling_price' => '', 'gst_percent' => (string) DEFAULT_GST_PERCENT,
        'stock_qty' => '0', 'low_stock_threshold' => (string) DEFAULT_LOW_STOCK_THRESHOLD, 'unit' => 'pcs', 'image' => null,
    ]);
    $imageUrl = product_image_url($form['image'] ?? null);

    $pageTitle = $isEdit ? 'Edit product' : 'Add product';
    $pageSubtitle = $isEdit ? $product['name'] : 'Create a new item for your catalog';
    require __DIR__ . '/includes/header.php';
    ?>
    <a href="<?= $isEdit ? 'products.php?action=view&id=' . (int) $product['id'] : 'products.php' ?>" class="back-link">
        <i data-lucide="arrow-left"></i>Back
    </a>

    <form method="post" action="products.php<?= $isEdit ? '?action=edit&id=' . (int) $product['id'] : '?action=add' ?>"
          enctype="multipart/form-data" class="form-grid" id="productForm" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" value="<?= $isEdit ? (int) $product['id'] : '' ?>">
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int) PRODUCT_IMAGE_MAX_BYTES ?>">

        <?php if ($errors): ?>
            <div class="alert alert-error form-grid-full" role="alert">
                <i data-lucide="circle-alert"></i>
                <div>
                    <strong>Please fix the following:</strong>
                    <ul class="plain-list">
                        <?php foreach ($errors as $message): ?>
                            <li><?= e($message) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-head"><div><h2>Product details</h2><p>What the cashier sees while billing</p></div></div>
            <div class="card-body form-stack">
                <div class="field<?= isset($errors['name']) ? ' has-error' : '' ?>">
                    <label for="name">Product name <span class="req">*</span></label>
                    <input type="text" id="name" name="name" value="<?= e($form['name']) ?>" maxlength="190" required>
                </div>

                <div class="field-row">
                    <div class="field">
                        <label for="brand">Brand</label>
                        <input type="text" id="brand" name="brand" value="<?= e($form['brand'] ?? '') ?>" maxlength="120" placeholder="Optional">
                    </div>
                    <div class="field<?= isset($errors['category_id']) ? ' has-error' : '' ?>">
                        <label for="category_id">Category</label>
                        <select id="category_id" name="category_id">
                            <option value="">Uncategorised</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= (int) $category['id'] ?>" <?= (int) ($form['category_id'] ?? 0) === (int) $category['id'] ? 'selected' : '' ?>>
                                    <?= e($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="field-row">
                    <div class="field<?= isset($errors['sku']) ? ' has-error' : '' ?>">
                        <label for="sku">SKU</label>
                        <input type="text" id="sku" name="sku" value="<?= e($form['sku']) ?>" maxlength="64" spellcheck="false"
                               placeholder="<?= $isEdit ? '' : 'Leave empty to auto-generate' ?>">
                        <small class="hint">Your own stock code. Must be unique.</small>
                    </div>
                    <div class="field<?= isset($errors['barcode']) ? ' has-error' : '' ?>">
                        <label for="barcode">Barcode</label>
                        <div class="input-group">
                            <input type="text" id="barcode" name="barcode" value="<?= e($form['barcode'] ?? '') ?>" maxlength="128"
                                   inputmode="text" spellcheck="false" autocomplete="off" placeholder="Scan or type">
                            <button type="button" class="btn btn-secondary" id="scanBarcodeBtn" title="Scan with camera">
                                <i data-lucide="scan-line"></i><span>Scan</span>
                            </button>
                        </div>
                        <small class="hint">Stored as text, so leading zeros are kept.</small>
                    </div>
                </div>

                <div class="field">
                    <label for="description">Description</label>
                    <textarea id="description" name="description" rows="3" maxlength="2000" placeholder="Optional"><?= e($form['description'] ?? '') ?></textarea>
                </div>
            </div>
        </div>

        <div class="form-side">
            <div class="card">
                <div class="card-head"><div><h2>Pricing &amp; tax</h2>
                        <p><?= PRICES_INCLUDE_GST ? 'Selling price includes GST' : 'GST is added on top of the selling price' ?></p></div></div>
                <div class="card-body form-stack">
                    <div class="field-row">
                        <div class="field<?= isset($errors['purchase_price']) ? ' has-error' : '' ?>">
                            <label for="purchase_price">Purchase price (<?= e(CURRENCY_SYMBOL) ?>)</label>
                            <input type="number" id="purchase_price" name="purchase_price" value="<?= e($form['purchase_price']) ?>"
                                   min="0" step="0.01" inputmode="decimal" placeholder="0.00">
                        </div>
                        <div class="field<?= isset($errors['selling_price']) ? ' has-error' : '' ?>">
                            <label for="selling_price">Selling price (<?= e(CURRENCY_SYMBOL) ?>) <span class="req">*</span></label>
                            <input type="number" id="selling_price" name="selling_price" value="<?= e($form['selling_price']) ?>"
                                   min="0.01" step="0.01" inputmode="decimal" placeholder="0.00" required>
                        </div>
                    </div>
                    <div class="field-row">
                        <div class="field<?= isset($errors['gst_percent']) ? ' has-error' : '' ?>">
                            <label for="gst_percent">GST %</label>
                            <input type="number" id="gst_percent" name="gst_percent" value="<?= e($form['gst_percent'] === '' ? '' : pct($form['gst_percent'])) ?>"
                                   min="0" max="100" step="0.01" inputmode="decimal" list="gstRates">
                            <datalist id="gstRates"><option value="0"><option value="5"><option value="12"><option value="18"><option value="28"></datalist>
                        </div>
                        <div class="field">
                            <label>Margin</label>
                            <output class="readout" id="marginReadout">—</output>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div><h2>Stock</h2><p>Quantities are tracked in the stock ledger</p></div></div>
                <div class="card-body form-stack">
                    <div class="field-row">
                        <?php if ($isEdit): ?>
                            <div class="field">
                                <label>Available stock</label>
                                <output class="readout"><?= (int) $product['stock_qty'] ?> <?= e($product['unit']) ?></output>
                                <small class="hint"><a href="inventory.php?adjust=<?= (int) $product['id'] ?>">Adjust stock</a> — every change needs a reason.</small>
                            </div>
                        <?php else: ?>
                            <div class="field<?= isset($errors['stock_qty']) ? ' has-error' : '' ?>">
                                <label for="stock_qty">Opening stock</label>
                                <input type="number" id="stock_qty" name="stock_qty" value="<?= e($form['stock_qty']) ?>" min="0" max="1000000" step="1" inputmode="numeric">
                            </div>
                        <?php endif; ?>
                        <div class="field<?= isset($errors['low_stock_threshold']) ? ' has-error' : '' ?>">
                            <label for="low_stock_threshold">Low-stock alert at</label>
                            <input type="number" id="low_stock_threshold" name="low_stock_threshold" value="<?= e($form['low_stock_threshold']) ?>" min="0" max="100000" step="1" inputmode="numeric">
                        </div>
                    </div>
                    <div class="field">
                        <label for="unit">Unit</label>
                        <input type="text" id="unit" name="unit" value="<?= e($form['unit']) ?>" maxlength="20" list="unitList" placeholder="pcs">
                        <datalist id="unitList"><option value="pcs"><option value="pkt"><option value="box"><option value="btl"><option value="kg"><option value="pack"></datalist>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-head"><div><h2>Image</h2><p>JPG, PNG, WEBP or GIF · up to 2 MB</p></div></div>
                <div class="card-body form-stack">
                    <div class="image-picker<?= isset($errors['image']) ? ' has-error' : '' ?>">
                        <div class="image-preview" id="imagePreview">
                            <?php if ($imageUrl): ?>
                                <img src="<?= e($imageUrl) ?>" alt="Current product image">
                            <?php else: ?>
                                <i data-lucide="image"></i>
                            <?php endif; ?>
                        </div>
                        <div class="image-picker-controls">
                            <label class="btn btn-secondary btn-sm" for="image"><i data-lucide="upload"></i>Choose image</label>
                            <input type="file" id="image" name="image" accept="image/jpeg,image/png,image/webp,image/gif" class="visually-hidden">
                            <?php if ($imageUrl): ?>
                                <label class="check"><input type="checkbox" name="remove_image" value="1"><span>Remove current image</span></label>
                            <?php endif; ?>
                            <small class="hint" id="imageName">No file chosen</small>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="form-actions form-grid-full sticky-actions">
            <a href="<?= $isEdit ? 'products.php?action=view&id=' . (int) $product['id'] : 'products.php' ?>" class="btn btn-ghost">Cancel</a>
            <button type="submit" class="btn btn-primary"><i data-lucide="check"></i><?= $isEdit ? 'Save changes' : 'Add product' ?></button>
        </div>
    </form>
    <?php
    $pageData = ['view' => 'product-form'];
    require __DIR__ . '/includes/footer.php';
    exit;
}

/* ==========================================================================
 * VIEW: product details
 * ========================================================================== */
if ($action === 'view') {
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(quantity), 0) AS units, COALESCE(SUM(line_total), 0) AS revenue, COUNT(DISTINCT sale_id) AS bills
         FROM sale_items WHERE product_id = ?'
    );
    $stmt->execute([$product['id']]);
    $salesStats = $stmt->fetch();

    $stmt = $pdo->prepare(
        'SELECT h.*, u.name AS user_name FROM stock_history h LEFT JOIN users u ON u.id = h.user_id
         WHERE h.product_id = ? ORDER BY h.id DESC LIMIT 8'
    );
    $stmt->execute([$product['id']]);
    $movements = $stmt->fetchAll();
    $typeLabels = stock_type_labels();

    $imageUrl = product_image_url($product['image']);
    $margin = (float) $product['selling_price'] - (float) $product['purchase_price'];
    $marginPct = (float) $product['selling_price'] > 0 ? $margin / (float) $product['selling_price'] * 100 : 0;

    $pageTitle = 'Product details';
    $pageSubtitle = $product['sku'];
    require __DIR__ . '/includes/header.php';
    ?>
    <a href="products.php" class="back-link"><i data-lucide="arrow-left"></i>All products</a>

    <div class="detail-grid">
        <div class="card detail-hero">
            <div class="detail-image">
                <?php if ($imageUrl): ?>
                    <img src="<?= e($imageUrl) ?>" alt="<?= e($product['name']) ?>">
                <?php else: ?>
                    <span class="thumb-fallback" data-hue="<?= (int) ($product['category_id'] ?? 0) ?>"><?= e(mb_strtoupper(mb_substr($product['name'], 0, 1))) ?></span>
                <?php endif; ?>
            </div>
            <div class="detail-main">
                <div class="detail-tags">
                    <span class="chip"><?= e($product['category_name'] ?? 'Uncategorised') ?></span>
                    <?= stock_badge($product) ?>
                    <?php if ($product['source'] === 'external_lookup'): ?>
                        <span class="chip chip-info" title="Details were suggested by an online product catalog and confirmed by a cashier">
                            <i data-lucide="globe"></i><?= e($product['external_source'] ?: 'Online catalog') ?>
                        </span>
                    <?php elseif ($product['source'] === 'scanner_manual'): ?>
                        <span class="chip chip-info"><i data-lucide="scan-barcode"></i>Added from scanner</span>
                    <?php endif; ?>
                </div>
                <h2><?= e($product['name']) ?></h2>
                <?php if ($product['brand']): ?><p class="muted"><?= e($product['brand']) ?></p><?php endif; ?>
                <p class="detail-price"><?= e(money($product['selling_price'])) ?>
                    <small><?= PRICES_INCLUDE_GST ? 'incl.' : '+' ?> <?= e(pct($product['gst_percent'])) ?>% GST</small></p>
                <?php if ($product['description']): ?>
                    <p class="detail-desc"><?= nl2br(e($product['description'])) ?></p>
                <?php endif; ?>
                <div class="detail-actions">
                    <a href="products.php?action=edit&id=<?= (int) $product['id'] ?>" class="btn btn-primary"><i data-lucide="pencil"></i>Edit</a>
                    <a href="inventory.php?adjust=<?= (int) $product['id'] ?>" class="btn btn-secondary"><i data-lucide="arrow-up-down"></i>Adjust stock</a>
                    <form method="post" action="products.php" class="inline-form"
                          data-confirm="Delete “<?= e($product['name']) ?>”? Its stock history is removed too. Past invoices are not affected."
                          data-confirm-label="Delete product">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
                        <button type="submit" class="btn btn-danger-ghost"><i data-lucide="trash-2"></i>Delete</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><div><h2>Identification</h2></div></div>
            <dl class="kv card-body">
                <div><dt>SKU</dt><dd class="mono"><?= e($product['sku']) ?></dd></div>
                <div><dt>Barcode</dt><dd class="mono"><?= $product['barcode'] !== null ? e($product['barcode']) : '—' ?></dd></div>
                <?php if ($product['barcode_format']): ?>
                    <div><dt>Barcode type</dt><dd><?= e(str_replace('_', '-', $product['barcode_format'])) ?></dd></div>
                <?php endif; ?>
                <div><dt>Unit</dt><dd><?= e($product['unit']) ?></dd></div>
                <div><dt>Added</dt><dd><?= e(qb_date($product['created_at'])) ?></dd></div>
                <div><dt>Last updated</dt><dd><?= e(qb_date($product['updated_at'])) ?></dd></div>
            </dl>
        </div>

        <div class="card">
            <div class="card-head"><div><h2>Pricing &amp; stock</h2></div></div>
            <dl class="kv card-body">
                <div><dt>Purchase price</dt><dd><?= e(money($product['purchase_price'])) ?></dd></div>
                <div><dt>Selling price</dt><dd><?= e(money($product['selling_price'])) ?></dd></div>
                <div><dt>GST</dt><dd><?= e(pct($product['gst_percent'])) ?>%</dd></div>
                <div><dt>Margin</dt><dd><?= e(money($margin)) ?> (<?= number_format($marginPct, 1) ?>%)</dd></div>
                <div><dt>Available stock</dt><dd><strong><?= (int) $product['stock_qty'] ?></strong> <?= e($product['unit']) ?></dd></div>
                <div><dt>Low-stock alert at</dt><dd><?= (int) $product['low_stock_threshold'] ?></dd></div>
                <div><dt>Units sold</dt><dd><?= (int) $salesStats['units'] ?> in <?= (int) $salesStats['bills'] ?> bill(s)</dd></div>
                <div><dt>Sales value</dt><dd><?= e(money($salesStats['revenue'])) ?></dd></div>
            </dl>
        </div>

        <div class="card detail-wide">
            <div class="card-head">
                <div><h2>Recent stock movement</h2><p>Latest ledger entries for this product</p></div>
                <a href="inventory.php?tab=history&product_id=<?= (int) $product['id'] ?>" class="btn btn-ghost btn-sm">Full history<i data-lucide="arrow-right"></i></a>
            </div>
            <?php if ($movements): ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr><th>Date</th><th>Type</th><th>Reason</th><th class="num">Change</th><th class="num">Stock after</th><th>By</th></tr></thead>
                        <tbody>
                        <?php foreach ($movements as $move): ?>
                            <tr>
                                <td class="nowrap"><?= e(qb_date($move['created_at'], 'd M Y, h:i A')) ?></td>
                                <td><?= e($typeLabels[$move['type']] ?? $move['type']) ?></td>
                                <td><?= e($move['reason']) ?></td>
                                <td class="num strong <?= (int) $move['change_qty'] >= 0 ? 'text-success' : 'text-danger' ?>">
                                    <?= ((int) $move['change_qty'] > 0 ? '+' : '') . (int) $move['change_qty'] ?></td>
                                <td class="num"><?= (int) $move['stock_after'] ?></td>
                                <td><?= e($move['user_name'] ?? '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty empty-sm"><i data-lucide="history"></i><h3>No stock movement yet</h3><p>Stock additions, sales and adjustments will be listed here.</p></div>
            <?php endif; ?>
        </div>
    </div>
    <?php
    $pageData = ['view' => 'product-detail'];
    require __DIR__ . '/includes/footer.php';
    exit;
}

/* ==========================================================================
 * VIEW: product list
 * ========================================================================== */
$search = clean_text($_GET['q'] ?? '', 100);
$categoryFilter = $_GET['category'] ?? '';
$stockFilter = $_GET['stock'] ?? '';
$page = parse_int_range($_GET['page'] ?? '1', 1, 100000) ?? 1;
$perPage = 12;

$where = [];
$params = [];
if ($search !== '') {
    $like = '%' . addcslashes($search, '\\%_') . '%';
    $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ? OR p.brand LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if ($categoryFilter === 'none') {
    $where[] = 'p.category_id IS NULL';
} elseif (($categoryId = parse_int_range($categoryFilter, 1, PHP_INT_MAX)) !== null) {
    $where[] = 'p.category_id = ?';
    $params[] = $categoryId;
} else {
    $categoryFilter = '';
}
if ($stockFilter === 'low') {
    $where[] = 'p.stock_qty > 0 AND p.stock_qty <= p.low_stock_threshold';
} elseif ($stockFilter === 'out') {
    $where[] = 'p.stock_qty <= 0';
} else {
    $stockFilter = '';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare("SELECT COUNT(*) FROM products p $whereSql");
$stmt->execute($params);
$total = (int) $stmt->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$stmt = $pdo->prepare(
    "SELECT p.*, c.name AS category_name
     FROM products p LEFT JOIN categories c ON c.id = p.category_id
     $whereSql ORDER BY p.name ASC LIMIT $perPage OFFSET $offset"
);
$stmt->execute($params);
$products = $stmt->fetchAll();

$queryBase = array_filter(['q' => $search, 'category' => $categoryFilter, 'stock' => $stockFilter], 'strlen');

$pageTitle = 'Products';
$pageSubtitle = number_format($total) . ' product' . ($total === 1 ? '' : 's') . ($where ? ' match your filters' : ' in the catalog');
require __DIR__ . '/includes/header.php';
?>

<div class="toolbar">
    <form method="get" action="products.php" class="filters" role="search">
        <div class="input-icon filter-search">
            <i data-lucide="search"></i>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name, SKU, barcode or brand" aria-label="Search products" maxlength="100">
        </div>
        <select name="category" aria-label="Filter by category" data-autosubmit>
            <option value="">All categories</option>
            <?php foreach ($categories as $category): ?>
                <option value="<?= (int) $category['id'] ?>" <?= (string) $categoryFilter === (string) $category['id'] ? 'selected' : '' ?>><?= e($category['name']) ?></option>
            <?php endforeach; ?>
            <option value="none" <?= $categoryFilter === 'none' ? 'selected' : '' ?>>Uncategorised</option>
        </select>
        <select name="stock" aria-label="Filter by stock" data-autosubmit>
            <option value="">Any stock level</option>
            <option value="low" <?= $stockFilter === 'low' ? 'selected' : '' ?>>Low stock</option>
            <option value="out" <?= $stockFilter === 'out' ? 'selected' : '' ?>>Out of stock</option>
        </select>
        <button type="submit" class="btn btn-secondary"><i data-lucide="filter"></i>Apply</button>
        <?php if ($queryBase): ?>
            <a href="products.php" class="btn btn-ghost">Clear</a>
        <?php endif; ?>
    </form>
    <a href="products.php?action=add" class="btn btn-primary"><i data-lucide="plus"></i>Add product</a>
</div>

<div class="card">
    <?php if ($products): ?>
        <div class="table-wrap">
            <table class="table table-products">
                <thead>
                <tr>
                    <th>Product</th>
                    <th>SKU / Barcode</th>
                    <th>Category</th>
                    <th class="num">Cost</th>
                    <th class="num">Price</th>
                    <th class="num">GST</th>
                    <th class="num">Stock</th>
                    <th class="actions-col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($products as $row): ?>
                    <?php $thumb = product_image_url($row['image']); ?>
                    <tr>
                        <td>
                            <a class="cell-product" href="products.php?action=view&id=<?= (int) $row['id'] ?>">
                                <?php if ($thumb): ?>
                                    <img class="thumb" src="<?= e($thumb) ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <span class="thumb thumb-fallback" data-hue="<?= (int) ($row['category_id'] ?? 0) ?>"><?= e(mb_strtoupper(mb_substr($row['name'], 0, 1))) ?></span>
                                <?php endif; ?>
                                <span>
                                    <strong><?= e($row['name']) ?></strong>
                                    <?php if ($row['brand']): ?><small><?= e($row['brand']) ?></small><?php endif; ?>
                                </span>
                            </a>
                        </td>
                        <td>
                            <span class="mono"><?= e($row['sku']) ?></span>
                            <small class="mono muted block"><?= $row['barcode'] !== null ? e($row['barcode']) : 'No barcode' ?></small>
                        </td>
                        <td><?= $row['category_name'] ? e($row['category_name']) : '<span class="muted">—</span>' ?></td>
                        <td class="num"><?= e(money($row['purchase_price'])) ?></td>
                        <td class="num strong"><?= e(money($row['selling_price'])) ?></td>
                        <td class="num"><?= e(pct($row['gst_percent'])) ?>%</td>
                        <td class="num">
                            <strong><?= (int) $row['stock_qty'] ?></strong>
                            <div><?= stock_badge($row) ?></div>
                        </td>
                        <td class="actions-col">
                            <a class="icon-btn" href="products.php?action=view&id=<?= (int) $row['id'] ?>" title="View details"><i data-lucide="eye"></i></a>
                            <a class="icon-btn" href="products.php?action=edit&id=<?= (int) $row['id'] ?>" title="Edit"><i data-lucide="pencil"></i></a>
                            <form method="post" action="products.php" class="inline-form"
                                  data-confirm="Delete “<?= e($row['name']) ?>”? Its stock history is removed too. Past invoices are not affected."
                                  data-confirm-label="Delete product">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                                <button type="submit" class="icon-btn danger" title="Delete"><i data-lucide="trash-2"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($pages > 1): ?>
            <nav class="pagination" aria-label="Pages">
                <span class="muted">Showing <?= $offset + 1 ?>–<?= min($offset + $perPage, $total) ?> of <?= $total ?></span>
                <div class="pagination-links">
                    <?php if ($page > 1): ?>
                        <a class="btn btn-ghost btn-sm" href="products.php?<?= e(http_build_query($queryBase + ['page' => $page - 1])) ?>"><i data-lucide="chevron-left"></i>Prev</a>
                    <?php endif; ?>
                    <span class="page-now">Page <?= $page ?> of <?= $pages ?></span>
                    <?php if ($page < $pages): ?>
                        <a class="btn btn-ghost btn-sm" href="products.php?<?= e(http_build_query($queryBase + ['page' => $page + 1])) ?>">Next<i data-lucide="chevron-right"></i></a>
                    <?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
    <?php else: ?>
        <div class="empty">
            <i data-lucide="package-search"></i>
            <h3><?= $where ? 'No products match your filters' : 'No products yet' ?></h3>
            <p><?= $where ? 'Try a different search term or clear the filters.' : 'Add your first product, or scan a barcode in the POS to create one.' ?></p>
            <a href="<?= $where ? 'products.php' : 'products.php?action=add' ?>" class="btn btn-primary btn-sm">
                <?= $where ? 'Clear filters' : 'Add product' ?>
            </a>
        </div>
    <?php endif; ?>
</div>

<?php
$pageData = ['view' => 'product-list'];
require __DIR__ . '/includes/footer.php';
