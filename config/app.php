<?php
/**
 * QuickBill POS — application settings.
 * File: config/app.php
 *
 * Edit the values in this file to match your shop. Database credentials live
 * in config/db.php.
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

// ---- Shop details (printed on receipts) -----------------------------------
define('APP_NAME', 'QuickBill POS');
define('APP_VERSION', '1.0.0');
define('SHOP_NAME', 'QuickBill Retail Store');
define('SHOP_ADDRESS', '12 Market Road, Your City - 400001');
define('SHOP_PHONE', '+91 98765 43210');
define('SHOP_GSTIN', '');                       // e.g. 27ABCDE1234F1Z5 (leave empty to hide)
define('RECEIPT_FOOTER', 'Thank you for shopping with us!');

// ---- Regional settings ------------------------------------------------------
define('CURRENCY_SYMBOL', '₹');
define('APP_TIMEZONE', 'Asia/Kolkata');

// ---- Billing rules ----------------------------------------------------------
// false: selling prices are entered WITHOUT GST, GST is added on top at billing.
// true : selling prices already INCLUDE GST (MRP style), GST is shown as a
//        breakdown inside the price.
define('PRICES_INCLUDE_GST', false);
define('DEFAULT_GST_PERCENT', 18);
define('DEFAULT_LOW_STOCK_THRESHOLD', 5);
define('MAX_LINE_QUANTITY', 9999);

// ---- Sessions & security ----------------------------------------------------
define('SESSION_NAME', 'QBSESSID');
define('SESSION_IDLE_TIMEOUT', 4 * 60 * 60);    // seconds of inactivity before logout
define('LOGIN_MAX_ATTEMPTS', 5);
define('LOGIN_LOCK_MINUTES', 5);

// Cookie flags. Defaults are right for XAMPP and normal hosting. They can be
// overridden with environment variables when the app is served behind an HTTPS
// proxy or inside an embedded preview frame.
define('SESSION_COOKIE_SAMESITE', getenv('QB_COOKIE_SAMESITE') ?: 'Lax');
define('SESSION_COOKIE_SECURE', getenv('QB_COOKIE_SECURE') === '1'
    || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'));
define('ALLOW_FRAMING', getenv('QB_ALLOW_FRAMING') === '1');

// Embedded previews only — leave both off on XAMPP and on real hosting.
// Browsers that block third-party cookies refuse the session cookie when the
// app is shown inside a frame on another website, which makes login impossible.
//  - PARTITIONED marks the cookie as "Partitioned" (CHIPS) so such browsers
//    accept it inside the frame.
//  - URL_FALLBACK carries the session id in links and forms when the browser
//    still sends no cookie. Session ids in URLs can leak through history and
//    shared links, so never enable this on a live shop.
define('SESSION_COOKIE_PARTITIONED', getenv('QB_COOKIE_PARTITIONED') === '1');
define('SESSION_URL_FALLBACK', getenv('QB_SESSION_URL_FALLBACK') === '1');

// Show detailed PHP errors in the browser. Keep this false in production —
// errors are always written to the PHP error log.
define('APP_DEBUG', getenv('QB_DEBUG') === '1');

// ---- Product images ---------------------------------------------------------
define('PRODUCT_IMAGE_DIR', dirname(__DIR__) . '/assets/images/products');
define('PRODUCT_IMAGE_URL', 'assets/images/products');
define('PRODUCT_IMAGE_MAX_BYTES', 2 * 1024 * 1024);

// ---- External barcode lookup ------------------------------------------------
// When a scanned barcode is not in the local products table, QuickBill asks
// these open catalogs for product details. Coverage is community-maintained and
// incomplete: many barcodes are simply not listed anywhere, in which case the
// cashier fills in the product by hand.
define('EXTERNAL_LOOKUP_ENABLED', true);
define('EXTERNAL_LOOKUP_TIMEOUT', 6);           // seconds per catalog request
define('EXTERNAL_LOOKUP_CACHE_DAYS', 30);       // remember "found" answers
define('EXTERNAL_LOOKUP_MISS_CACHE_HOURS', 12); // remember "not found" answers

// The Open *Facts projects require a User-Agent that identifies the app and a
// contact address. Put your own e-mail here before going live.
define('LOOKUP_CONTACT_EMAIL', 'owner@your-shop.example');
define('LOOKUP_USER_AGENT', 'QuickBillPOS/' . APP_VERSION . ' (' . LOOKUP_CONTACT_EMAIL . ')');

// UPCitemdb free "trial" endpoint (no key, about 100 lookups/day per IP). It adds
// coverage for general merchandise such as electronics and stationery and is
// only asked when the Open *Facts catalogs have no match. Set to false to
// disable it.
define('UPCITEMDB_ENABLED', true);
