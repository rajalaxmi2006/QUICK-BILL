<?php
/**
 * QuickBill POS — cart API.
 * File: api/cart.php
 *
 * The cart lives in the PHP session and stores only product ids and quantities.
 * Prices, GST and totals are recalculated from the database on every request,
 * so nothing the browser sends can change what a product costs.
 *
 * GET                                   -> current cart
 * POST { action: "add",      product_id, quantity? }
 * POST { action: "update",   product_id, quantity }      (0 removes the line)
 * POST { action: "remove",   product_id }
 * POST { action: "clear" }
 * POST { action: "discount", type: none|percent|flat, value }
 * POST { action: "customer", name }
 *
 * Response: { ok, message, cart: { items, totals, issues, can_checkout, ... } }
 */

define('QB_APP', true);
define('QB_API', true);
require __DIR__ . '/../includes/auth.php';
require_login();

$pdo = db();

if (!is_post()) {
    json_response(['ok' => true, 'cart' => cart_snapshot($pdo), 'held_count' => held_bill_count($pdo)]);
}

csrf_verify();
$data = request_data();
$action = is_string($data['action'] ?? null) ? $data['action'] : '';
$productId = parse_int_range($data['product_id'] ?? '', 1, PHP_INT_MAX);
$result = ['ok' => false, 'message' => 'Unknown cart action.'];

switch ($action) {
    case 'add':
        $quantity = parse_int_range($data['quantity'] ?? 1, 1, MAX_LINE_QUANTITY);
        if (!$productId || $quantity === null) {
            $result = ['ok' => false, 'message' => 'Choose a product and a valid quantity.'];
            break;
        }
        $result = cart_add($pdo, $productId, $quantity);
        break;

    case 'update':
        $quantity = parse_int_range($data['quantity'] ?? '', 0, MAX_LINE_QUANTITY);
        if (!$productId || $quantity === null) {
            $result = ['ok' => false, 'message' => 'Enter a whole quantity.'];
            break;
        }
        $result = cart_set_quantity($pdo, $productId, $quantity);
        break;

    case 'remove':
        if ($productId) {
            $result = cart_set_quantity($pdo, $productId, 0);
        }
        break;

    case 'clear':
        cart_reset();
        $result = ['ok' => true, 'message' => 'Bill cleared.'];
        break;

    case 'discount':
        $result = cart_set_discount(is_string($data['type'] ?? null) ? $data['type'] : '', $data['value'] ?? '0');
        break;

    case 'customer':
        $cart = &cart_ref();
        $cart['customer_name'] = clean_text($data['name'] ?? '', 120);
        unset($cart);
        $result = ['ok' => true, 'message' => 'Customer saved.'];
        break;
}

json_response([
    'ok'         => $result['ok'],
    'message'    => $result['message'],
    'cart'       => cart_snapshot($pdo),
    'held_count' => held_bill_count($pdo),
], $result['ok'] ? 200 : 422);
