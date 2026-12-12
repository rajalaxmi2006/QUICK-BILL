<?php
/**
 * QuickBill POS — universal barcode lookup API.
 * File: api/barcode_lookup.php
 *
 * GET  code     the scanned / typed barcode (kept as text — leading zeros matter)
 *      format   optional symbology reported by the scanner (EAN_13, UPC_A, UPC_E,
 *               CODE_128, CODE_39, QR_CODE, ...)
 *
 * Any barcode is accepted. The lookup then runs in this order:
 *
 *   1. LOCAL     products table (all equivalent UPC/EAN spellings are tried)
 *                -> { status: "local", product }
 *   2. EXTERNAL  open product catalogs, asked from this server with timeouts:
 *                Open Food Facts, Open Products Facts, Open Beauty Facts,
 *                Open Pet Food Facts, then (optional) UPCitemdb
 *                -> { status: "external", suggestion }   (cashier must review it)
 *   3. UNKNOWN   nobody knows the code -> { status: "unknown", reason, message }
 *                The POS then shows a manual product form. Nothing is invented.
 *
 * Catalog coverage is incomplete by nature, so "unknown" is a normal answer.
 * Raw errors from the external services are logged, never sent to the browser.
 */

define('QB_APP', true);
define('QB_API', true);
require __DIR__ . '/../includes/auth.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['ok' => false, 'message' => 'Method not allowed.'], 405);
}

$pdo = db();
$code = normalize_barcode($_GET['code'] ?? '');
$format = strtoupper(clean_text($_GET['format'] ?? '', 20));
$format = preg_match('/^[A-Z0-9_]{2,20}$/', $format) ? $format : null;

if ($code === '') {
    json_response(['ok' => false, 'message' => 'No barcode was received. Scan again or type the number.'], 422);
}
if (!is_acceptable_barcode($code)) {
    json_response(['ok' => false, 'message' => 'That code is too short or too long to be used as a product barcode (3–128 characters).'], 422);
}

/* --------------------------------------------------------------------------
 * 1. Local database
 * -------------------------------------------------------------------------- */
$product = find_product_by_barcode($pdo, $code, $format);
if ($product) {
    json_response([
        'ok'      => true,
        'status'  => 'local',
        'barcode' => $code,
        'format'  => $format,
        'product' => product_public($product),
    ]);
}

/* --------------------------------------------------------------------------
 * 2. External catalogs
 * -------------------------------------------------------------------------- */
$base = ['ok' => true, 'barcode' => $code, 'format' => $format];
$gtin = external_lookup_code($code, $format);

if (!EXTERNAL_LOOKUP_ENABLED) {
    json_response($base + [
        'status'  => 'unknown',
        'reason'  => 'lookup_disabled',
        'message' => 'This barcode is not in your product list yet. Enter the product details to save it.',
    ]);
}

if ($gtin === null) {
    // 12-14 digits whose check digit is wrong: usually a misread or a typing slip.
    if (ctype_digit($code) && in_array(strlen($code), [12, 13, 14], true) && !gtin_is_valid($code)) {
        json_response($base + [
            'status'  => 'unknown',
            'reason'  => 'check_digit',
            'message' => 'The last digit of this number does not match the rest, so it may have been misread or mistyped. '
                . 'Scan it again — or, if the number is correct, save it with your own details.',
        ]);
    }

    json_response($base + [
        'status'  => 'unknown',
        'reason'  => 'not_a_retail_code',
        'message' => 'This is not a standard retail barcode number, so online catalogs cannot identify it. '
            . 'You can still save it as a product with your own details.',
    ]);
}

$lookup = external_product_lookup($pdo, $gtin);

if ($lookup['status'] === 'found') {
    $suggestion = $lookup['suggestion'];

    // Offer a matching local category when one exists; otherwise the cashier decides.
    $categoryMatch = null;
    if ($suggestion['category'] !== '') {
        $stmt = $pdo->prepare('SELECT id FROM categories WHERE name = ? LIMIT 1');
        $stmt->execute([$suggestion['category']]);
        $categoryMatch = $stmt->fetchColumn() ?: null;
    }

    json_response($base + [
        'status'            => 'external',
        'suggestion'        => $suggestion,
        'category_match_id' => $categoryMatch ? (int) $categoryMatch : null,
        'message'           => 'Found in ' . $suggestion['source'] . '. Check the details and set your own price, GST and stock.',
    ]);
}

json_response($base + [
    'status'  => 'unknown',
    'reason'  => $lookup['status'] === 'unavailable' ? 'lookup_unavailable' : 'not_listed',
    'message' => $lookup['status'] === 'unavailable'
        ? 'The online product catalogs could not be reached right now. Enter the product details by hand to continue.'
        : 'No online catalog lists this barcode. Enter the product details to save it and add it to the bill.',
]);

/* ==========================================================================
 * Helpers
 * ========================================================================== */

/**
 * The number to send to the external catalogs, or null when the code is not a
 * globally unique retail number (GTIN) and asking would be pointless.
 */
function external_lookup_code(string $code, ?string $format): ?string
{
    if (!ctype_digit($code)) {
        return null; // Code 128 / Code 39 text, QR contents, in-house labels ...
    }

    if ($format === 'UPC_E' && strlen($code) === 8) {
        $code = upce_to_upca($code) ?? $code;
    }
    if (!gtin_is_valid($code)) {
        return null; // wrong length or failed check digit
    }

    // GS1 "restricted circulation" numbers are made up by each shop (weighed
    // goods, in-store labels) and mean something different in every store.
    $ean13 = strlen($code) === 12 ? '0' . $code : $code;
    if (strlen($ean13) === 13 && ($ean13[0] === '2' || substr($ean13, 0, 2) === '02' || substr($ean13, 0, 2) === '04')) {
        return null;
    }
    if (strlen($code) === 8 && ($code[0] === '2' || ($format === 'EAN_8' && $code[0] === '0'))) {
        return null;
    }

    return $code;
}

/**
 * Ask the external catalogs about a GTIN (answers are cached in MySQL).
 * Returns ['status' => 'found', 'suggestion' => [...]]
 *       | ['status' => 'not_found']
 *       | ['status' => 'unavailable']   (network problem / rate limit)
 */
function external_product_lookup(PDO $pdo, string $gtin): array
{
    $cacheKey = strlen($gtin) === 12 ? '0' . $gtin : $gtin;

    // ---- cache ----
    $stmt = $pdo->prepare('SELECT status, payload, fetched_at FROM barcode_lookup_cache WHERE barcode = ?');
    $stmt->execute([$cacheKey]);
    $cached = $stmt->fetch();
    if ($cached) {
        $age = time() - strtotime($cached['fetched_at']);
        if ($cached['status'] === 'found' && $age < EXTERNAL_LOOKUP_CACHE_DAYS * 86400) {
            $suggestion = json_decode((string) $cached['payload'], true);
            if (is_array($suggestion) && !empty($suggestion['name'])) {
                $suggestion['barcode'] = $gtin;
                return ['status' => 'found', 'suggestion' => $suggestion];
            }
        }
        if ($cached['status'] === 'not_found' && $age < EXTERNAL_LOOKUP_MISS_CACHE_HOURS * 3600) {
            return ['status' => 'not_found'];
        }
    }

    // ---- Open *Facts family: asked in parallel, first match in this order wins ----
    $fields = 'code,product_name,product_name_en,generic_name,generic_name_en,brands,categories,quantity,image_front_url,image_url';
    $catalogs = [
        'Open Food Facts'     => 'world.openfoodfacts.org',
        'Open Products Facts' => 'world.openproductsfacts.org',
        'Open Beauty Facts'   => 'world.openbeautyfacts.org',
        'Open Pet Food Facts' => 'world.openpetfoodfacts.org',
    ];
    $requests = [];
    foreach ($catalogs as $name => $host) {
        $requests[$name] = 'https://' . $host . '/api/v2/product/' . rawurlencode($gtin) . '.json?fields=' . $fields;
    }
    $responses = http_get_json_many($requests, EXTERNAL_LOOKUP_TIMEOUT);

    $hadError = false;
    $suggestion = null;
    foreach ($catalogs as $name => $host) {
        $response = $responses[$name];
        if ($response['failed']) {
            $hadError = true;
            continue;
        }
        $suggestion = parse_openfacts_product($response['json'], $gtin, $name, $host);
        if ($suggestion !== null) {
            break;
        }
    }

    // ---- UPCitemdb (general merchandise), only if nothing was found above ----
    if ($suggestion === null && UPCITEMDB_ENABLED && in_array(strlen($gtin), [12, 13], true)) {
        $responses = http_get_json_many(
            ['UPCitemdb' => 'https://api.upcitemdb.com/prod/trial/lookup?upc=' . rawurlencode($gtin)],
            EXTERNAL_LOOKUP_TIMEOUT
        );
        if ($responses['UPCitemdb']['failed']) {
            $hadError = true;
        } else {
            $suggestion = parse_upcitemdb_product($responses['UPCitemdb']['json'], $gtin);
        }
    }

    if ($suggestion !== null) {
        save_lookup_cache($pdo, $cacheKey, 'found', $suggestion['source'], $suggestion);
        return ['status' => 'found', 'suggestion' => $suggestion];
    }
    if ($hadError) {
        return ['status' => 'unavailable']; // not cached: try again on the next scan
    }
    save_lookup_cache($pdo, $cacheKey, 'not_found', null, null);
    return ['status' => 'not_found'];
}

function save_lookup_cache(PDO $pdo, string $barcode, string $status, ?string $source, ?array $payload): void
{
    if (strlen($barcode) > 64) {
        return;
    }
    $pdo->prepare(
        'REPLACE INTO barcode_lookup_cache (barcode, status, source, payload, fetched_at) VALUES (?, ?, ?, ?, NOW())'
    )->execute([$barcode, $status, $source, $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
}

/**
 * GET several JSON documents at once, each with a hard timeout.
 * Result per key: ['failed' => bool, 'json' => array|null]
 *   failed = true  -> we could not get a usable answer (timeout, DNS, 5xx, 429 ...)
 *   failed = false -> the service answered; json holds the decoded body
 *                     (a 404 "product not found" is a valid answer, not a failure)
 */
function http_get_json_many(array $urls, int $timeout): array
{
    $results = [];
    $headers = ['Accept: application/json'];

    if (function_exists('curl_multi_init')) {
        $multi = curl_multi_init();
        $handles = [];
        foreach ($urls as $key => $url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 2,
                CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_USERAGENT      => LOOKUP_USER_AGENT,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_ENCODING       => '',
            ]);
            curl_multi_add_handle($multi, $ch);
            $handles[$key] = $ch;
        }

        $deadline = microtime(true) + $timeout + 1;
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 0.2);
            }
        } while ($running && $status === CURLM_OK && microtime(true) < $deadline);

        foreach ($handles as $key => $ch) {
            $body = curl_multi_getcontent($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            $results[$key] = interpret_http_json($key, $http, is_string($body) ? $body : '', $error);
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
        return $results;
    }

    // Fallback without the cURL extension: one request after another.
    foreach ($urls as $key => $url) {
        $context = stream_context_create(['http' => [
            'method'        => 'GET',
            'timeout'       => $timeout,
            'ignore_errors' => true,
            'header'        => implode("\r\n", array_merge($headers, ['User-Agent: ' . LOOKUP_USER_AGENT])),
        ]]);
        $body = @file_get_contents($url, false, $context);
        $http = 0;
        if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $http = (int) $m[1];
        }
        $results[$key] = interpret_http_json($key, $http, is_string($body) ? $body : '', $body === false ? 'request failed' : '');
    }
    return $results;
}

function interpret_http_json(string $service, int $http, string $body, string $error): array
{
    $json = $body !== '' ? json_decode($body, true) : null;
    $answered = ($http === 200 || $http === 404) && is_array($json);
    if (!$answered) {
        // Kept in the server log for the shop owner; the cashier only sees a friendly message.
        error_log(sprintf('QuickBill barcode lookup: %s did not answer (HTTP %d%s)', $service, $http, $error !== '' ? ', ' . $error : ''));
        return ['failed' => true, 'json' => null];
    }
    return ['failed' => false, 'json' => $json];
}

/** Validate an Open *Facts API v2 answer and turn it into a suggestion. */
function parse_openfacts_product(?array $json, string $gtin, string $source, string $host): ?array
{
    if (!$json || (int) ($json['status'] ?? 0) !== 1 || !isset($json['product']) || !is_array($json['product'])) {
        return null;
    }
    $p = $json['product'];

    $text = static function ($value, int $max): string {
        return is_string($value) ? clean_text(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $max) : '';
    };

    $name = $text($p['product_name'] ?? '', 150) ?: $text($p['product_name_en'] ?? '', 150);
    $generic = $text($p['generic_name'] ?? '', 200) ?: $text($p['generic_name_en'] ?? '', 200);
    $brand = $text(explode(',', is_string($p['brands'] ?? null) ? $p['brands'] : '')[0], 120);
    $quantity = trim(preg_replace('/\s*[e℮]$/u', '', $text($p['quantity'] ?? '', 40)) ?? '');

    if ($name === '') {
        $name = $generic; // some records only carry a generic name
    }
    if ($name === '') {
        return null;      // a record without any name is of no use at the counter
    }
    if ($quantity !== '' && mb_stripos($name, $quantity) === false) {
        $name = clean_text($name . ' ' . $quantity, 190);
    }

    // "Desserts, Cocoa and hazelnuts spreads" -> take the broadest readable entry.
    $category = '';
    foreach (explode(',', is_string($p['categories'] ?? null) ? $p['categories'] : '') as $entry) {
        $entry = $text(preg_replace('/^[a-z]{2,3}:/i', '', trim($entry)), 100);
        if ($entry !== '') {
            $category = mb_convert_case(str_replace('-', ' ', $entry), MB_CASE_TITLE, 'UTF-8');
            break;
        }
    }

    $image = '';
    foreach (['image_front_url', 'image_url'] as $key) {
        if (is_string($p[$key] ?? null) && external_image_host_allowed($p[$key])) {
            $image = $p[$key];
            break;
        }
    }

    return [
        'barcode'     => $gtin,
        'name'        => $name,
        'brand'       => $brand,
        'category'    => $category,
        'description' => $generic !== '' && mb_strtolower($generic) !== mb_strtolower($name) ? $generic : '',
        'image_url'   => $image,
        'image_savable' => $image !== '',
        'source'      => $source,
        'source_url'  => 'https://' . $host . '/product/' . rawurlencode($gtin),
    ];
}

/** Validate a UPCitemdb answer and turn it into a suggestion. */
function parse_upcitemdb_product(?array $json, string $gtin): ?array
{
    if (!$json || ($json['code'] ?? '') !== 'OK' || empty($json['items'][0]) || !is_array($json['items'][0])) {
        return null;
    }
    $item = $json['items'][0];
    $name = is_string($item['title'] ?? null) ? clean_text(strip_tags($item['title']), 190) : '';
    if ($name === '') {
        return null;
    }

    $category = '';
    if (is_string($item['category'] ?? null) && $item['category'] !== '') {
        $category = clean_text(explode('>', $item['category'])[0], 100);
    }
    $description = is_string($item['description'] ?? null) ? clean_text(strip_tags($item['description']), 400) : '';

    // Photos here are hosted by third-party retailers, so they are only shown as
    // a preview in the review form and are never downloaded to this server.
    $image = '';
    foreach ((array) ($item['images'] ?? []) as $candidate) {
        if (is_string($candidate) && preg_match('#^https://[^\s"\'<>]{4,480}$#', $candidate)) {
            $image = $candidate;
            break;
        }
    }

    return [
        'barcode'     => $gtin,
        'name'        => $name,
        'brand'       => is_string($item['brand'] ?? null) ? clean_text($item['brand'], 120) : '',
        'category'    => $category,
        'description' => $description,
        'image_url'   => $image,
        'image_savable' => false,
        'source'      => 'UPCitemdb',
        'source_url'  => 'https://www.upcitemdb.com/upc/' . rawurlencode($gtin),
    ];
}
