<?php
/**
 * QuickBill POS — held (parked) bills API.
 * File: api/held_bills.php
 *
 * Held bills are stored in MySQL (held_bills + held_bill_items), so they are
 * still there after a page refresh, a logout or a browser restart.
 *
 * GET                                        -> list of held bills
 * POST { action: "hold", note? }             -> park the current cart
 * POST { action: "retrieve", id, replace? }  -> load a held bill into the cart
 * POST { action: "delete", id }              -> discard a held bill
 */

define('QB_APP', true);
define('QB_API', true);
require __DIR__ . '/../includes/auth.php';
require_login();

$pdo = db();

/** All held bills with their lines and a total at current prices. */
function held_bills_list(PDO $pdo): array
{
    $bills = $pdo->query(
        'SELECT h.id, h.reference, h.customer_name, h.note, h.discount_type, h.discount_value, h.created_at, u.name AS user_name
         FROM held_bills h LEFT JOIN users u ON u.id = h.user_id
         ORDER BY h.id DESC'
    )->fetchAll();
    if (!$bills) {
        return [];
    }

    $items = $pdo->query(
        'SELECT i.held_bill_id, i.quantity, p.name, p.selling_price, p.gst_percent
         FROM held_bill_items i JOIN products p ON p.id = i.product_id
         ORDER BY i.id'
    )->fetchAll();
    $byBill = [];
    foreach ($items as $item) {
        $byBill[(int) $item['held_bill_id']][] = $item;
    }

    $out = [];
    foreach ($bills as $bill) {
        $lines = $byBill[(int) $bill['id']] ?? [];
        $calc = [];
        $names = [];
        $units = 0;
        foreach ($lines as $line) {
            $calc[] = ['unit_price' => $line['selling_price'], 'gst_percent' => $line['gst_percent'], 'quantity' => (int) $line['quantity']];
            $names[] = $line['name'] . ' × ' . (int) $line['quantity'];
            $units += (int) $line['quantity'];
        }
        $totals = calculate_bill($calc, $bill['discount_type'], $bill['discount_value'], PRICES_INCLUDE_GST)['totals'];
        $out[] = [
            'id'            => (int) $bill['id'],
            'reference'     => $bill['reference'],
            'customer_name' => $bill['customer_name'],
            'note'          => $bill['note'],
            'held_by'       => $bill['user_name'],
            'created_at'    => qb_date($bill['created_at'], 'd M, h:i A'),
            'line_count'    => count($lines),
            'total_qty'     => $units,
            'total'         => $totals['total'],
            'preview'       => implode(', ', array_slice($names, 0, 4)) . (count($names) > 4 ? ' …' : ''),
        ];
    }
    return $out;
}

if (!is_post()) {
    json_response(['ok' => true, 'bills' => held_bills_list($pdo)]);
}

csrf_verify();
$data = request_data();
$action = is_string($data['action'] ?? null) ? $data['action'] : '';

/* ---- Hold the current cart ------------------------------------------------- */
if ($action === 'hold') {
    $cart = cart_ref();
    $snapshot = cart_snapshot($pdo);
    if (!$snapshot['items']) {
        json_response(['ok' => false, 'message' => 'The bill is empty — there is nothing to hold.', 'cart' => $snapshot], 422);
    }
    $note = clean_text($data['note'] ?? '', 255);

    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            'INSERT INTO held_bills (reference, user_id, customer_name, note, discount_type, discount_value)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            'TMP-' . bin2hex(random_bytes(8)),
            current_user_id(),
            $cart['customer_name'] !== '' ? $cart['customer_name'] : null,
            $note !== '' ? $note : null,
            $cart['discount_type'],
            $cart['discount_value'],
        ]);
        $heldId = (int) $pdo->lastInsertId();
        $reference = sprintf('HOLD-%04d', $heldId);
        $pdo->prepare('UPDATE held_bills SET reference = ? WHERE id = ?')->execute([$reference, $heldId]);

        $insert = $pdo->prepare('INSERT INTO held_bill_items (held_bill_id, product_id, quantity) VALUES (?, ?, ?)');
        foreach ($snapshot['items'] as $item) {
            $insert->execute([$heldId, $item['product_id'], $item['quantity']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    cart_reset();
    json_response([
        'ok'         => true,
        'message'    => 'Bill held as ' . $reference . '.',
        'cart'       => cart_snapshot($pdo),
        'held_count' => held_bill_count($pdo),
    ]);
}

/* ---- Retrieve a held bill into the cart -------------------------------------- */
if ($action === 'retrieve') {
    $id = parse_int_range($data['id'] ?? '', 1, PHP_INT_MAX);
    $replace = !empty($data['replace']);

    $stmt = $pdo->prepare('SELECT * FROM held_bills WHERE id = ?');
    $stmt->execute([$id ?? 0]);
    $bill = $stmt->fetch();
    if (!$bill) {
        json_response(['ok' => false, 'message' => 'That held bill no longer exists.', 'bills' => held_bills_list($pdo)], 404);
    }

    $current = cart_ref();
    if ($current['items'] && !$replace) {
        json_response([
            'ok'            => false,
            'needs_confirm' => true,
            'message'       => 'The current bill has items. Retrieving ' . $bill['reference'] . ' will replace them.',
        ], 409);
    }

    $stmt = $pdo->prepare('SELECT product_id, quantity FROM held_bill_items WHERE held_bill_id = ? ORDER BY id');
    $stmt->execute([$bill['id']]);
    $lines = $stmt->fetchAll();

    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM held_bills WHERE id = ?')->execute([$bill['id']]); // items cascade
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    cart_reset();
    $cart = &cart_ref();
    foreach ($lines as $line) {
        $cart['items'][(int) $line['product_id']] = (int) $line['quantity'];
    }
    $cart['discount_type'] = $bill['discount_type'];
    $cart['discount_value'] = number_format((float) $bill['discount_value'], 2, '.', '');
    $cart['customer_name'] = (string) ($bill['customer_name'] ?? '');
    unset($cart);

    // cart_snapshot() re-checks stock, so shortages since the bill was held show up immediately.
    json_response([
        'ok'         => true,
        'message'    => $bill['reference'] . ' retrieved.',
        'cart'       => cart_snapshot($pdo),
        'held_count' => held_bill_count($pdo),
    ]);
}

/* ---- Discard a held bill ------------------------------------------------------ */
if ($action === 'delete') {
    $id = parse_int_range($data['id'] ?? '', 1, PHP_INT_MAX);
    $stmt = $pdo->prepare('DELETE FROM held_bills WHERE id = ?');
    $stmt->execute([$id ?? 0]);
    json_response([
        'ok'         => $stmt->rowCount() > 0,
        'message'    => $stmt->rowCount() > 0 ? 'Held bill discarded.' : 'That held bill no longer exists.',
        'bills'      => held_bills_list($pdo),
        'held_count' => held_bill_count($pdo),
    ]);
}

json_response(['ok' => false, 'message' => 'Unknown action.'], 400);
