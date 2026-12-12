<?php
/**
 * QuickBill POS — shared helper functions.
 * File: includes/functions.php
 *
 * Sections: output, request/response, CSRF, validation, money maths, barcodes,
 * products & images, stock ledger, cart & bill calculation.
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/* ==========================================================================
 * Output helpers
 * ========================================================================== */

/** Escape a value for safe HTML output. */
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Format an amount as currency, e.g. ₹1,250.00 */
function money($amount, bool $withSymbol = true): string
{
    $formatted = number_format((float) $amount, 2, '.', ',');
    return $withSymbol ? CURRENCY_SYMBOL . $formatted : $formatted;
}

/** Format a MySQL DATETIME string for display. */
function qb_date(?string $datetime, string $format = 'd M Y, h:i A'): string
{
    if (!$datetime) {
        return '—';
    }
    $ts = strtotime($datetime);
    return $ts ? date($format, $ts) : '—';
}

/** Trim trailing zeros from a percentage: "18.00" -> "18", "12.50" -> "12.5". */
function pct($value): string
{
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
}

/** Cache-busting URL for a local asset. */
function asset(string $path): string
{
    $file = dirname(__DIR__) . '/' . $path;
    return $path . (is_file($file) ? '?v=' . filemtime($file) : '');
}

/* ==========================================================================
 * Request / response helpers
 * ========================================================================== */

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function redirect(string $url): void
{
    $sid = session_url_param();
    if ($sid !== '') {
        $url .= (strpos($url, '?') === false ? '?' : '&') . $sid;
    }
    header('Location: ' . $url);
    exit;
}

/**
 * "NAME=id" to append to URLs, or '' (always '' unless the embedded-preview
 * fallback is on and the browser sent no session cookie with this request).
 */
function session_url_param(): string
{
    if (!SESSION_URL_FALLBACK || session_status() !== PHP_SESSION_ACTIVE || isset($_COOKIE[session_name()])) {
        return '';
    }
    return session_name() . '=' . rawurlencode(session_id());
}

/** Queue a one-time message shown on the next page load. */
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

/** Send a JSON response and stop. */
function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Decode a JSON request body (falls back to regular form fields). */
function request_data(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($type, 'application/json') !== false) {
        $decoded = json_decode((string) file_get_contents('php://input'), true);
        return is_array($decoded) ? $decoded : [];
    }
    return $_POST;
}

/* ==========================================================================
 * CSRF protection
 * ========================================================================== */

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Reject the request unless it carries the session's CSRF token, either as the
 * "csrf_token" form field or the "X-CSRF-Token" header (used by fetch calls).
 */
function csrf_verify(): void
{
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $valid = is_string($sent) && $sent !== '' && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $sent);

    if ($valid) {
        return;
    }

    if (defined('QB_API')) {
        json_response(['ok' => false, 'message' => 'Your session has expired. Please reload the page.'], 419);
    }

    flash('error', 'Your form session expired. Please try again.');
    $back = basename(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: 'index.php');
    redirect(preg_match('/^[a-z_]+\.php$/', $back) ? $back : 'index.php');
}

/* ==========================================================================
 * Validation helpers
 * ========================================================================== */

/** Trim, drop control characters, collapse whitespace and cap the length. */
function clean_text($value, int $maxLength = 255): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value) ?? '';
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    return mb_substr($text, 0, $maxLength);
}

/** Like clean_text() but keeps line breaks (for descriptions). */
function clean_multiline($value, int $maxLength = 2000): string
{
    if (!is_scalar($value)) {
        return '';
    }
    $text = str_replace(["\r\n", "\r"], "\n", (string) $value);
    $text = preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $text) ?? '';
    return mb_substr(trim($text), 0, $maxLength);
}

/**
 * Validate a non-negative money value with at most two decimals.
 * Returns a normalised string such as "149.00", or null when invalid.
 */
function parse_money($value, float $max = 99999999.99): ?string
{
    if (!is_scalar($value)) {
        return null;
    }
    $text = trim((string) $value);
    if ($text === '') {
        return null;
    }
    if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $text)) {
        return null;
    }
    if ((float) $text > $max) {
        return null;
    }
    return number_format((float) $text, 2, '.', '');
}

/** Validate an integer inside a range. Returns null when invalid. */
function parse_int_range($value, int $min, int $max): ?int
{
    if (is_int($value)) {
        return ($value >= $min && $value <= $max) ? $value : null;
    }
    if (!is_scalar($value) || !preg_match('/^-?\d{1,9}$/', trim((string) $value))) {
        return null;
    }
    $int = (int) trim((string) $value);
    return ($int >= $min && $int <= $max) ? $int : null;
}

/** Validate a GST percentage between 0 and 100. */
function parse_gst($value): ?string
{
    $gst = parse_money($value, 100.0);
    return $gst;
}

/* ==========================================================================
 * Money maths — all bill arithmetic is done in integer paise (1/100)
 * ========================================================================== */

function to_paise($amount): int
{
    return (int) round(((float) $amount) * 100);
}

function from_paise(int $paise): string
{
    return number_format($paise / 100, 2, '.', '');
}

/* ==========================================================================
 * Barcodes
 * ========================================================================== */

/**
 * Clean a scanned / typed barcode WITHOUT changing its meaning.
 * The value always stays a string, so leading zeros are never lost.
 */
function normalize_barcode($raw): string
{
    if (!is_scalar($raw)) {
        return '';
    }
    $code = preg_replace('/[\x00-\x1F\x7F]+/u', '', (string) $raw) ?? '';
    $code = trim($code);

    // Numbers printed under a barcode are often typed with gaps or dashes
    // ("8 901000 001016"). Remove them only when the rest is purely digits.
    $compact = preg_replace('/[\s\-]+/', '', $code) ?? '';
    if ($compact !== '' && ctype_digit($compact)) {
        return $compact;
    }
    return $code;
}

/** A barcode we are willing to store/look up: 3–128 characters. */
function is_acceptable_barcode(string $code): bool
{
    $length = mb_strlen($code);
    return $length >= 3 && $length <= 128;
}

/** True when $digits is an 8/12/13/14 digit GTIN with a correct check digit. */
function gtin_is_valid(string $digits): bool
{
    if (!ctype_digit($digits) || !in_array(strlen($digits), [8, 12, 13, 14], true)) {
        return false;
    }
    $sum = 0;
    $body = strrev(substr($digits, 0, -1));
    for ($i = 0, $n = strlen($body); $i < $n; $i++) {
        $sum += (int) $body[$i] * ($i % 2 === 0 ? 3 : 1);
    }
    return (10 - $sum % 10) % 10 === (int) substr($digits, -1);
}

/**
 * Expand an 8-digit UPC-E code to its 12-digit UPC-A form.
 * Returns null if the value is not a valid UPC-E code.
 */
function upce_to_upca(string $upce): ?string
{
    if (!ctype_digit($upce) || strlen($upce) !== 8 || ($upce[0] !== '0' && $upce[0] !== '1')) {
        return null;
    }
    $system = $upce[0];
    $d = substr($upce, 1, 6);
    $check = $upce[7];

    switch ($d[5]) {
        case '0':
        case '1':
        case '2':
            $body = $d[0] . $d[1] . $d[5] . '0000' . $d[2] . $d[3] . $d[4];
            break;
        case '3':
            $body = $d[0] . $d[1] . $d[2] . '00000' . $d[3] . $d[4];
            break;
        case '4':
            $body = $d[0] . $d[1] . $d[2] . $d[3] . '00000' . $d[4];
            break;
        default:
            $body = $d[0] . $d[1] . $d[2] . $d[3] . $d[4] . '0000' . $d[5];
    }

    $upca = $system . $body . $check;
    return gtin_is_valid($upca) ? $upca : null;
}

/**
 * All spellings under which the same physical barcode may be stored.
 * A UPC-A code and the EAN-13 with one extra leading zero are the same GTIN,
 * and different scanners report one or the other.
 */
function barcode_candidates(string $code, ?string $format = null): array
{
    $candidates = [$code];

    if ($code !== '' && ctype_digit($code)) {
        $length = strlen($code);

        if ($length === 8 && ($format === 'UPC_E' || $format === null || $format === '')) {
            $upca = upce_to_upca($code);
            // Without a format hint an 8-digit code may be EAN-8 or UPC-E, so the
            // expanded form is only used to match products saved under it.
            if ($upca !== null) {
                $candidates[] = $upca;
                $candidates[] = '0' . $upca;
            }
        } elseif ($length === 12) {
            $candidates[] = '0' . $code;
            $candidates[] = '00' . $code;
        } elseif ($length === 13) {
            if ($code[0] === '0') {
                $candidates[] = substr($code, 1);
            }
            $candidates[] = '0' . $code;
        } elseif ($length === 14 && $code[0] === '0') {
            $candidates[] = substr($code, 1);
            if ($code[1] === '0') {
                $candidates[] = substr($code, 2);
            }
        }
    }

    return array_values(array_unique($candidates));
}

/** Find a local product by barcode, trying every equivalent spelling. */
function find_product_by_barcode(PDO $pdo, string $code, ?string $format = null, ?int $excludeId = null): ?array
{
    $candidates = barcode_candidates($code, $format);
    $marks = implode(',', array_fill(0, count($candidates), '?'));
    $sql = "SELECT p.*, c.name AS category_name
            FROM products p
            LEFT JOIN categories c ON c.id = p.category_id
            WHERE p.barcode IN ($marks)";
    $params = $candidates;
    if ($excludeId !== null) {
        $sql .= ' AND p.id <> ?';
        $params[] = $excludeId;
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY p.id LIMIT 1');
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row ?: null;
}

/* ==========================================================================
 * Products & images
 * ========================================================================== */

function product_image_url(?string $image): ?string
{
    if (!$image || !preg_match('/^[A-Za-z0-9._-]+$/', $image)) {
        return null;
    }
    return PRODUCT_IMAGE_URL . '/' . $image;
}

/** 'out' | 'low' | 'ok' */
function stock_status(array $product): string
{
    $qty = (int) $product['stock_qty'];
    if ($qty <= 0) {
        return 'out';
    }
    return $qty <= (int) $product['low_stock_threshold'] ? 'low' : 'ok';
}

function stock_badge(array $product): string
{
    $labels = ['out' => ['Out of stock', 'badge-danger'], 'low' => ['Low stock', 'badge-warning'], 'ok' => ['In stock', 'badge-success']];
    [$label, $class] = $labels[stock_status($product)];
    return '<span class="badge ' . $class . '">' . $label . '</span>';
}

/** Product fields that are safe to send to the browser as JSON. */
function product_public(array $p): array
{
    return [
        'id'                  => (int) $p['id'],
        'name'                => $p['name'],
        'brand'               => $p['brand'],
        'sku'                 => $p['sku'],
        'barcode'             => $p['barcode'],
        'category_id'         => $p['category_id'] !== null ? (int) $p['category_id'] : null,
        'category_name'       => $p['category_name'] ?? null,
        'selling_price'       => number_format((float) $p['selling_price'], 2, '.', ''),
        'gst_percent'         => pct($p['gst_percent']),
        'stock_qty'           => (int) $p['stock_qty'],
        'low_stock_threshold' => (int) $p['low_stock_threshold'],
        'stock_status'        => stock_status($p),
        'unit'                => $p['unit'],
        'image_url'           => product_image_url($p['image']),
    ];
}

/** Next free SKU in the form SKU-000123. */
function generate_sku(PDO $pdo): string
{
    $next = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM products')->fetchColumn();
    $check = $pdo->prepare('SELECT 1 FROM products WHERE sku = ?');
    do {
        $sku = sprintf('SKU-%06d', $next++);
        $check->execute([$sku]);
    } while ($check->fetchColumn());
    return $sku;
}

/** Detect the real type of an image file. Returns the extension or null. */
function detect_image_extension(string $path): ?string
{
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $mime = null;
    if (class_exists('finfo')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;
    }
    $info = @getimagesize($path);
    if ($info === false) {
        return null; // not a readable image
    }
    $mime = $mime ?: ($info['mime'] ?? null);
    return $allowed[$mime] ?? null;
}

/**
 * Validate and store an uploaded product image.
 * Returns ['ok' => true, 'file' => 'name.jpg'] or ['ok' => false, 'error' => '...'].
 */
function save_uploaded_product_image(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $tooBig = in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        return ['ok' => false, 'error' => $tooBig ? 'The image is larger than 2 MB.' : 'The image could not be uploaded.'];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }
    if ((int) $file['size'] > PRODUCT_IMAGE_MAX_BYTES) {
        return ['ok' => false, 'error' => 'The image is larger than 2 MB.'];
    }
    $ext = detect_image_extension($file['tmp_name']);
    if ($ext === null) {
        return ['ok' => false, 'error' => 'Only JPG, PNG, WEBP or GIF images are allowed.'];
    }
    if (!is_dir(PRODUCT_IMAGE_DIR) && !@mkdir(PRODUCT_IMAGE_DIR, 0755, true)) {
        return ['ok' => false, 'error' => 'The image folder is not writable.'];
    }
    // Random name: the original file name is never used on disk.
    $name = 'p_' . bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], PRODUCT_IMAGE_DIR . '/' . $name)) {
        return ['ok' => false, 'error' => 'The image could not be saved. Check folder permissions.'];
    }
    return ['ok' => true, 'file' => $name];
}

/** Hosts we are willing to download catalog product photos from. */
function external_image_host_allowed(string $url): bool
{
    $parts = parse_url($url);
    if (!$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
        return false;
    }
    $allowed = [
        'images.openfoodfacts.org', 'static.openfoodfacts.org',
        'images.openproductsfacts.org', 'static.openproductsfacts.org',
        'images.openbeautyfacts.org', 'static.openbeautyfacts.org',
        'images.openpetfoodfacts.org', 'static.openpetfoodfacts.org',
    ];
    return in_array(strtolower($parts['host']), $allowed, true);
}

/**
 * Download a catalog product photo into the local image folder.
 * Only whitelisted HTTPS hosts are fetched, with a size cap and type check.
 * Returns the stored file name, or null when anything is not right.
 */
function save_remote_product_image(string $url): ?string
{
    if (!external_image_host_allowed($url) || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_USERAGENT      => LOOKUP_USER_AGENT,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_MAXFILESIZE    => PRODUCT_IMAGE_MAX_BYTES,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($body) || $status !== 200 || $body === '' || strlen($body) > PRODUCT_IMAGE_MAX_BYTES) {
        return null;
    }

    $tmp = tempnam(sys_get_temp_dir(), 'qbimg');
    if ($tmp === false) {
        return null;
    }
    file_put_contents($tmp, $body);
    $ext = detect_image_extension($tmp);
    $name = null;
    if ($ext !== null && (is_dir(PRODUCT_IMAGE_DIR) || @mkdir(PRODUCT_IMAGE_DIR, 0755, true))) {
        $name = 'p_' . bin2hex(random_bytes(10)) . '.' . $ext;
        if (!@rename($tmp, PRODUCT_IMAGE_DIR . '/' . $name)) {
            $name = @copy($tmp, PRODUCT_IMAGE_DIR . '/' . $name) ? $name : null;
        } else {
            @chmod(PRODUCT_IMAGE_DIR . '/' . $name, 0644);
        }
    }
    if (is_file($tmp)) {
        @unlink($tmp);
    }
    return $name;
}

function delete_product_image(?string $image): void
{
    if ($image && preg_match('/^[A-Za-z0-9._-]+$/', $image)) {
        $path = PRODUCT_IMAGE_DIR . '/' . $image;
        if (is_file($path)) {
            @unlink($path);
        }
    }
}

/** Find a category by name or create it. Returns its id. */
function find_or_create_category(PDO $pdo, string $name): int
{
    $stmt = $pdo->prepare('SELECT id FROM categories WHERE name = ?');
    $stmt->execute([$name]);
    $id = $stmt->fetchColumn();
    if ($id) {
        return (int) $id;
    }
    $pdo->prepare('INSERT INTO categories (name) VALUES (?)')->execute([$name]);
    return (int) $pdo->lastInsertId();
}

/* ==========================================================================
 * Stock ledger
 * ========================================================================== */

/** Human labels for stock_history.type */
function stock_type_labels(): array
{
    return [
        'initial'        => 'Opening stock',
        'purchase'       => 'Purchase / delivery',
        'sale'           => 'Sale',
        'adjustment_in'  => 'Manual addition',
        'adjustment_out' => 'Manual reduction',
        'damage'         => 'Damaged / expired',
        'return'         => 'Customer return',
        'correction'     => 'Stock count correction',
    ];
}

/**
 * The ONLY way stock is changed in QuickBill.
 * Locks the product row, applies the change and writes a stock_history row.
 * Must be called inside a database transaction.
 *
 * @throws DomainException when the product is missing or stock would go negative
 */
function change_stock(PDO $pdo, int $productId, int $delta, string $type, string $reason, ?int $userId, ?int $saleId = null): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('change_stock() must run inside a transaction.');
    }
    if ($delta === 0) {
        throw new DomainException('The stock quantity did not change.');
    }
    $reason = clean_text($reason, 255);
    if ($reason === '') {
        throw new DomainException('A reason is required for every stock change.');
    }

    $stmt = $pdo->prepare('SELECT name, stock_qty FROM products WHERE id = ? FOR UPDATE');
    $stmt->execute([$productId]);
    $product = $stmt->fetch();
    if (!$product) {
        throw new DomainException('The product no longer exists.');
    }

    $before = (int) $product['stock_qty'];
    $after = $before + $delta;
    if ($after < 0) {
        throw new DomainException('Not enough stock for "' . $product['name'] . '" (available: ' . $before . ').');
    }

    $pdo->prepare('UPDATE products SET stock_qty = ? WHERE id = ?')->execute([$after, $productId]);
    $pdo->prepare(
        'INSERT INTO stock_history (product_id, change_qty, stock_before, stock_after, type, reason, sale_id, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$productId, $delta, $before, $after, $type, $reason, $saleId, $userId]);

    return ['before' => $before, 'after' => $after];
}

/* ==========================================================================
 * Cart (kept in the PHP session) & bill calculation
 * ========================================================================== */

function cart_defaults(): array
{
    return ['items' => [], 'discount_type' => 'none', 'discount_value' => '0.00', 'customer_name' => ''];
}

/** Reference to the session cart, created on first use. */
function &cart_ref(): array
{
    if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart']) || !isset($_SESSION['cart']['items'])) {
        $_SESSION['cart'] = cart_defaults();
    }
    return $_SESSION['cart'];
}

function cart_reset(): void
{
    $_SESSION['cart'] = cart_defaults();
}

/**
 * Add units of a product to the cart. If the product is already in the cart
 * its quantity is increased (never a duplicate row).
 * Returns ['ok' => bool, 'message' => string].
 */
function cart_add(PDO $pdo, int $productId, int $quantity = 1): array
{
    $stmt = $pdo->prepare('SELECT id, name, stock_qty FROM products WHERE id = ?');
    $stmt->execute([$productId]);
    $product = $stmt->fetch();
    if (!$product) {
        return ['ok' => false, 'message' => 'Product not found.'];
    }

    $cart = &cart_ref();
    $current = (int) ($cart['items'][$productId] ?? 0);
    $wanted = $current + $quantity;
    $stock = (int) $product['stock_qty'];

    if ($stock <= 0) {
        return ['ok' => false, 'message' => '"' . $product['name'] . '" is out of stock.'];
    }
    if ($wanted > $stock) {
        return ['ok' => false, 'message' => 'Only ' . $stock . ' of "' . $product['name'] . '" in stock'
            . ($current > 0 ? ' (' . $current . ' already in the bill).' : '.')];
    }
    if ($wanted > MAX_LINE_QUANTITY) {
        return ['ok' => false, 'message' => 'Quantity is too large.'];
    }

    $cart['items'][$productId] = $wanted;
    return ['ok' => true, 'message' => $product['name'] . ' added to the bill.'];
}

/** Set the exact quantity of a cart line (0 removes it). */
function cart_set_quantity(PDO $pdo, int $productId, int $quantity): array
{
    $cart = &cart_ref();
    if (!isset($cart['items'][$productId])) {
        return ['ok' => false, 'message' => 'That item is not in the bill.'];
    }
    if ($quantity <= 0) {
        unset($cart['items'][$productId]);
        return ['ok' => true, 'message' => 'Item removed.'];
    }

    $stmt = $pdo->prepare('SELECT name, stock_qty FROM products WHERE id = ?');
    $stmt->execute([$productId]);
    $product = $stmt->fetch();
    if (!$product) {
        unset($cart['items'][$productId]);
        return ['ok' => false, 'message' => 'That product no longer exists and was removed.'];
    }
    $stock = (int) $product['stock_qty'];
    if ($quantity > $stock) {
        return ['ok' => false, 'message' => 'Only ' . $stock . ' of "' . $product['name'] . '" in stock.'];
    }
    if ($quantity > MAX_LINE_QUANTITY) {
        return ['ok' => false, 'message' => 'Quantity is too large.'];
    }

    $cart['items'][$productId] = $quantity;
    return ['ok' => true, 'message' => 'Quantity updated.'];
}

/** Store a bill-level discount. Type is none | percent | flat. */
function cart_set_discount(string $type, $value): array
{
    $cart = &cart_ref();
    if ($type === 'none') {
        $cart['discount_type'] = 'none';
        $cart['discount_value'] = '0.00';
        return ['ok' => true, 'message' => 'Discount removed.'];
    }
    if (!in_array($type, ['percent', 'flat'], true)) {
        return ['ok' => false, 'message' => 'Unknown discount type.'];
    }
    $amount = parse_money($value);
    if ($amount === null) {
        return ['ok' => false, 'message' => 'Enter a valid discount value.'];
    }
    if ($type === 'percent' && (float) $amount > 100) {
        return ['ok' => false, 'message' => 'A percentage discount cannot be more than 100%.'];
    }
    if ((float) $amount == 0.0) {
        $type = 'none';
    }
    $cart['discount_type'] = $type;
    $cart['discount_value'] = $amount;
    return ['ok' => true, 'message' => 'Discount applied.'];
}

/**
 * Bill arithmetic. Every amount is computed on the server from database
 * prices — nothing sent by the browser is trusted.
 *
 * $lines: [['unit_price' => '120.00', 'gst_percent' => '5.00', 'quantity' => 2], ...]
 *
 * 1. line subtotal  = unit price × quantity
 * 2. bill discount  = % of subtotal, or a flat amount (capped at the subtotal),
 *                     shared between the lines in proportion to their value
 * 3. GST            = exclusive pricing: added on top of the discounted value
 *                     inclusive pricing: extracted from the discounted value
 * 4. payable total  = sum of the line totals
 */
function calculate_bill(array $lines, string $discountType, $discountValue, bool $pricesIncludeGst): array
{
    $gross = [];
    $subtotal = 0;
    foreach ($lines as $i => $line) {
        $gross[$i] = to_paise($line['unit_price']) * (int) $line['quantity'];
        $subtotal += $gross[$i];
    }

    $discount = 0;
    if ($subtotal > 0) {
        if ($discountType === 'percent') {
            $discount = (int) round($subtotal * min(100.0, max(0.0, (float) $discountValue)) / 100);
        } elseif ($discountType === 'flat') {
            $discount = min($subtotal, max(0, to_paise($discountValue)));
        }
    }

    // Share the discount: round every share down, then give the few paise that
    // are left over to the largest line so the shares add up exactly.
    $shares = array_fill_keys(array_keys($gross), 0);
    if ($discount > 0) {
        $allocated = 0;
        $largest = null;
        foreach ($gross as $i => $amount) {
            $shares[$i] = intdiv($discount * $amount, $subtotal);
            $allocated += $shares[$i];
            if ($largest === null || $amount > $gross[$largest]) {
                $largest = $i;
            }
        }
        $shares[$largest] += $discount - $allocated;
    }

    $outLines = [];
    $taxableTotal = 0;
    $gstTotal = 0;
    $grandTotal = 0;
    $taxByRate = [];

    foreach ($lines as $i => $line) {
        $rate = (float) $line['gst_percent'];
        $net = $gross[$i] - $shares[$i];

        if ($pricesIncludeGst) {
            $total = $net;
            $taxable = (int) round($net * 100 / (100 + $rate));
            $gst = $total - $taxable;
        } else {
            $taxable = $net;
            $gst = (int) round($net * $rate / 100);
            $total = $taxable + $gst;
        }

        $taxableTotal += $taxable;
        $gstTotal += $gst;
        $grandTotal += $total;

        $rateKey = pct($rate);
        $taxByRate[$rateKey]['taxable'] = ($taxByRate[$rateKey]['taxable'] ?? 0) + $taxable;
        $taxByRate[$rateKey]['gst'] = ($taxByRate[$rateKey]['gst'] ?? 0) + $gst;

        $outLines[$i] = [
            'line_subtotal'   => from_paise($gross[$i]),
            'discount_amount' => from_paise($shares[$i]),
            'taxable_amount'  => from_paise($taxable),
            'gst_amount'      => from_paise($gst),
            'line_total'      => from_paise($total),
        ];
    }

    ksort($taxByRate, SORT_NUMERIC);
    $taxSummary = [];
    foreach ($taxByRate as $rateKey => $row) {
        $taxSummary[] = ['rate' => (string) $rateKey, 'taxable' => from_paise($row['taxable']), 'gst' => from_paise($row['gst'])];
    }

    return [
        'lines'  => $outLines,
        'totals' => [
            'subtotal'        => from_paise($subtotal),
            'discount_type'   => $discount > 0 ? $discountType : 'none',
            'discount_value'  => number_format((float) $discountValue, 2, '.', ''),
            'discount_amount' => from_paise($discount),
            'taxable_amount'  => from_paise($taxableTotal),
            'gst_amount'      => from_paise($gstTotal),
            'total'           => from_paise($grandTotal),
            'tax_summary'     => $taxSummary,
        ],
    ];
}

/**
 * Build the complete, server-calculated view of the current cart.
 * With $lock = true the product rows are locked (SELECT … FOR UPDATE) — used by
 * checkout inside its transaction.
 */
function cart_snapshot(PDO $pdo, bool $lock = false): array
{
    $cart = &cart_ref();
    $issues = [];
    $items = [];
    $calcLines = [];

    $ids = array_map('intval', array_keys($cart['items']));
    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT id, name, sku, barcode, selling_price, purchase_price, gst_percent, stock_qty, unit, image
             FROM products WHERE id IN ($marks) ORDER BY id" . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute($ids);
        $products = [];
        foreach ($stmt->fetchAll() as $row) {
            $products[(int) $row['id']] = $row;
        }

        foreach ($cart['items'] as $productId => $quantity) {
            $productId = (int) $productId;
            $quantity = (int) $quantity;
            if (!isset($products[$productId]) || $quantity < 1) {
                unset($cart['items'][$productId]);
                if (!isset($products[$productId])) {
                    $issues[] = 'A product in the bill was deleted and has been removed.';
                }
                continue;
            }
            $p = $products[$productId];
            $stock = (int) $p['stock_qty'];
            $exceeds = $quantity > $stock;
            if ($exceeds) {
                $issues[] = $stock > 0
                    ? 'Only ' . $stock . ' of "' . $p['name'] . '" in stock (bill has ' . $quantity . ').'
                    : '"' . $p['name'] . '" is out of stock.';
            }
            $calcLines[$productId] = ['unit_price' => $p['selling_price'], 'gst_percent' => $p['gst_percent'], 'quantity' => $quantity];
            $items[$productId] = [
                'product_id'     => $productId,
                'name'           => $p['name'],
                'sku'            => $p['sku'],
                'barcode'        => $p['barcode'],
                'unit'           => $p['unit'],
                'unit_price'     => number_format((float) $p['selling_price'], 2, '.', ''),
                'purchase_price' => number_format((float) $p['purchase_price'], 2, '.', ''),
                'gst_percent'    => pct($p['gst_percent']),
                'quantity'       => $quantity,
                'stock_qty'      => $stock,
                'exceeds_stock'  => $exceeds,
                'image_url'      => product_image_url($p['image']),
            ];
        }
    }

    $bill = calculate_bill($calcLines, $cart['discount_type'], $cart['discount_value'], PRICES_INCLUDE_GST);
    foreach ($bill['lines'] as $productId => $amounts) {
        $items[$productId] += $amounts;
    }

    $totalQty = 0;
    foreach ($items as $item) {
        $totalQty += $item['quantity'];
    }

    return [
        'items'              => array_values($items),
        'totals'             => $bill['totals'] + [
            'line_count' => count($items),
            'total_qty'  => $totalQty,
            // What the cashier typed, even when it currently yields no discount.
            'discount_input_type'  => $cart['discount_type'],
            'discount_input_value' => $cart['discount_value'],
        ],
        'customer_name'      => $cart['customer_name'],
        'issues'             => array_values(array_unique($issues)),
        'can_checkout'       => count($items) > 0 && !$issues,
        'prices_include_gst' => PRICES_INCLUDE_GST,
    ];
}

/** Number of parked bills (shown as a badge in the POS). */
function held_bill_count(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM held_bills')->fetchColumn();
}
