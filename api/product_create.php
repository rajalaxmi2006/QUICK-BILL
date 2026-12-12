<?php
/**
 * QuickBill POS — create a product from the barcode scanner.
 * File: api/product_create.php
 *
 * Called when the cashier confirms a product that was either suggested by an
 * external catalog or typed in by hand for an unknown barcode.
 *
 * POST (JSON, with X-CSRF-Token header)
 *   barcode*, barcode_format, name*, brand, description,
 *   category_id | new_category,
 *   selling_price*, purchase_price, gst_percent*, stock*,
 *   external_source, image_url, use_image,
 *   add_to_cart (bool)
 *
 * The selling price, GST and stock always come from the cashier. External
 * catalog data is only ever used as a suggestion for descriptive fields.
 *
 * Response: { ok, message, product, cart }   or   { ok: false, errors: {field: msg} }
 */

define('QB_APP', true);
define('QB_API', true);
require __DIR__ . '/../includes/auth.php';
require_login();

if (!is_post()) {
    json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
}
csrf_verify();

$pdo = db();
$data = request_data();
$errors = [];

// ---- Validate ------------------------------------------------------------------
$barcode = normalize_barcode($data['barcode'] ?? '');
$format = strtoupper(clean_text($data['barcode_format'] ?? '', 20));
$format = preg_match('/^[A-Z0-9_]{2,20}$/', $format) ? $format : null;
$name = clean_text($data['name'] ?? '', 190);
$brand = clean_text($data['brand'] ?? '', 120);
$description = clean_multiline($data['description'] ?? '', 2000);
$addToCart = !empty($data['add_to_cart']);

if ($barcode === '' || !is_acceptable_barcode($barcode)) {
    $errors['barcode'] = 'The barcode is missing or not usable (3–128 characters).';
}
if (mb_strlen($name) < 2) {
    $errors['name'] = 'Enter the product name.';
}

$selling = parse_money($data['selling_price'] ?? '');
if ($selling === null || (float) $selling <= 0) {
    $errors['selling_price'] = 'Enter your selling price (greater than zero).';
}

$purchaseRaw = trim((string) (is_scalar($data['purchase_price'] ?? '') ? $data['purchase_price'] ?? '' : ''));
$purchase = $purchaseRaw === '' ? '0.00' : parse_money($purchaseRaw);
if ($purchase === null) {
    $errors['purchase_price'] = 'Enter a valid purchase price or leave it empty.';
}

$gst = parse_gst($data['gst_percent'] ?? '');
if ($gst === null) {
    $errors['gst_percent'] = 'Enter the GST % (0 to 100).';
}

$stock = parse_int_range($data['stock'] ?? '', 0, 1000000);
if ($stock === null) {
    $errors['stock'] = 'Enter the stock you have (a whole number).';
} elseif ($addToCart && $stock < 1) {
    $errors['stock'] = 'Stock must be at least 1 to add this product to the bill.';
}

// Category: an existing id, a new name, or none.
$categoryId = parse_int_range($data['category_id'] ?? '', 1, PHP_INT_MAX);
$newCategory = clean_text($data['new_category'] ?? '', 100);
if ($categoryId !== null) {
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE id = ?');
    $stmt->execute([$categoryId]);
    if (!$stmt->fetchColumn()) {
        $errors['category_id'] = 'Choose a valid category.';
    }
} elseif ($newCategory !== '' && mb_strlen($newCategory) < 2) {
    $errors['new_category'] = 'A category name needs at least 2 characters.';
}

// Never create a second product for the same physical barcode.
if (!isset($errors['barcode'])) {
    $existing = find_product_by_barcode($pdo, $barcode, $format);
    if ($existing) {
        json_response([
            'ok'       => false,
            'conflict' => true,
            'message'  => 'This barcode already belongs to "' . $existing['name'] . '".',
            'product'  => product_public($existing),
        ], 409);
    }
}

if ($errors) {
    json_response(['ok' => false, 'message' => 'Please check the highlighted fields.', 'errors' => $errors], 422);
}

// ---- Where did the details come from? -------------------------------------------
$knownSources = ['Open Food Facts', 'Open Products Facts', 'Open Beauty Facts', 'Open Pet Food Facts', 'UPCitemdb'];
$externalSource = clean_text($data['external_source'] ?? '', 60);
$externalSource = in_array($externalSource, $knownSources, true) ? $externalSource : null;
$source = $externalSource !== null ? 'external_lookup' : 'scanner_manual';

$imageUrl = is_string($data['image_url'] ?? null) ? trim($data['image_url']) : '';
$imageUrl = ($externalSource !== null && strlen($imageUrl) <= 500 && preg_match('#^https://#', $imageUrl)) ? $imageUrl : '';
$image = null;
if ($imageUrl !== '' && !empty($data['use_image'])) {
    $image = save_remote_product_image($imageUrl); // null when the host is not whitelisted or the file is not an image
}

// ---- Save ----------------------------------------------------------------------
$pdo->beginTransaction();
try {
    if ($categoryId === null && $newCategory !== '') {
        $categoryId = find_or_create_category($pdo, $newCategory);
    }

    $sku = generate_sku($pdo);
    $pdo->prepare(
        'INSERT INTO products (category_id, name, brand, sku, barcode, barcode_format, description, purchase_price, selling_price,
                               gst_percent, stock_qty, low_stock_threshold, unit, image, source, external_source, external_image_url)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $categoryId, $name, $brand !== '' ? $brand : null, $sku, $barcode, $format,
        $description !== '' ? $description : null, $purchase, $selling, $gst,
        DEFAULT_LOW_STOCK_THRESHOLD, 'pcs', $image, $source, $externalSource, $imageUrl !== '' ? $imageUrl : null,
    ]);
    $productId = (int) $pdo->lastInsertId();

    if ($stock > 0) {
        change_stock(
            $pdo, $productId, $stock, 'initial',
            'Opening stock — product created from barcode scan' . ($externalSource ? ' (' . $externalSource . ')' : ''),
            current_user_id()
        );
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    delete_product_image($image);
    if ($e instanceof PDOException && $e->getCode() === '23000') {
        json_response(['ok' => false, 'conflict' => true, 'message' => 'A product with this barcode was just saved by someone else. Scan it again.'], 409);
    }
    throw $e;
}

$cartMessage = '';
if ($addToCart) {
    $added = cart_add($pdo, $productId, 1);
    $cartMessage = $added['ok'] ? ' and added to the bill' : '';
}

$stmt = $pdo->prepare('SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?');
$stmt->execute([$productId]);

json_response([
    'ok'      => true,
    'message' => '"' . $name . '" saved' . $cartMessage . '.',
    'product' => product_public($stmt->fetch()),
    'cart'    => cart_snapshot($pdo),
]);
