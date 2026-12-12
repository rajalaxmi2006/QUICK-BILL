<?php
/**
 * QuickBill POS — inventory management.
 * File: inventory.php
 *
 *   inventory.php                         current stock overview (+ low/out filters)
 *   inventory.php?tab=history             stock ledger for every product
 *   inventory.php?product_id=5            stock movement of one product
 *   inventory.php?adjust=5                opens the adjustment dialog for a product
 *   POST action=adjust                    add / remove / set stock (always with a reason)
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();
$typeLabels = stock_type_labels();

// Reasons offered in the adjustment dialog, grouped by direction.
$adjustReasons = [
    'add'    => ['purchase' => 'New purchase / supplier delivery', 'return' => 'Customer return', 'adjustment_in' => 'Other addition'],
    'remove' => ['damage' => 'Damaged / expired', 'adjustment_out' => 'Other reduction'],
    'set'    => ['correction' => 'Physical stock count'],
];

/* --------------------------------------------------------------------------
 * POST: stock adjustment
 * -------------------------------------------------------------------------- */
if (is_post()) {
    csrf_verify();

    if (($_POST['action'] ?? '') === 'adjust') {
        $productId = parse_int_range($_POST['product_id'] ?? '', 1, PHP_INT_MAX);
        $mode = $_POST['mode'] ?? '';
        $type = $_POST['type'] ?? '';
        $note = clean_text($_POST['note'] ?? '', 180);
        $quantity = parse_int_range($_POST['quantity'] ?? '', 0, 1000000);
        $back = 'inventory.php' . (!empty($_POST['return_product']) && $productId ? '?product_id=' . $productId : '');

        $error = null;
        if (!$productId) {
            $error = 'Choose a product.';
        } elseif (!isset($adjustReasons[$mode]) || !isset($adjustReasons[$mode][$type])) {
            $error = 'Choose what kind of stock change this is.';
        } elseif ($quantity === null || ($mode !== 'set' && $quantity < 1)) {
            $error = 'Enter a whole quantity' . ($mode === 'set' ? ' (0 or more).' : ' of at least 1.');
        } elseif (mb_strlen($note) < 3) {
            $error = 'Write a short note explaining the change (at least 3 characters).';
        }

        if ($error === null) {
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('SELECT name, stock_qty FROM products WHERE id = ? FOR UPDATE');
                $stmt->execute([$productId]);
                $product = $stmt->fetch();
                if (!$product) {
                    throw new DomainException('That product no longer exists.');
                }

                $current = (int) $product['stock_qty'];
                if ($mode === 'add') {
                    $delta = $quantity;
                } elseif ($mode === 'remove') {
                    $delta = -$quantity;
                } else {
                    $delta = $quantity - $current;
                }
                if ($delta === 0) {
                    throw new DomainException('Stock is already ' . $current . ' — nothing was changed.');
                }

                $reason = $adjustReasons[$mode][$type] . ': ' . $note;
                $result = change_stock($pdo, $productId, $delta, $type, $reason, current_user_id());
                $pdo->commit();

                flash('success', 'Stock of "' . $product['name'] . '" changed from ' . $result['before'] . ' to ' . $result['after'] . '.');
            } catch (DomainException $e) {
                $pdo->rollBack();
                flash('error', $e->getMessage());
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        } else {
            flash('error', $error);
        }
        redirect($back);
    }

    redirect('inventory.php');
}

/* --------------------------------------------------------------------------
 * GET
 * -------------------------------------------------------------------------- */
$tab = ($_GET['tab'] ?? '') === 'history' ? 'history' : 'stock';
$productId = parse_int_range($_GET['product_id'] ?? '', 1, PHP_INT_MAX);
$focusProduct = null;
if ($productId) {
    $stmt = $pdo->prepare('SELECT p.*, c.name AS category_name FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = ?');
    $stmt->execute([$productId]);
    $focusProduct = $stmt->fetch() ?: null;
    if ($focusProduct) {
        $tab = 'history';
    } else {
        $productId = null;
    }
}

$summary = $pdo->query(
    'SELECT COUNT(*) AS products,
            COALESCE(SUM(stock_qty), 0) AS units,
            COALESCE(SUM(stock_qty * purchase_price), 0) AS cost_value,
            COALESCE(SUM(stock_qty <= 0), 0) AS out_count,
            COALESCE(SUM(stock_qty > 0 AND stock_qty <= low_stock_threshold), 0) AS low_count
     FROM products'
)->fetch();

$allProducts = $pdo->query('SELECT id, name, sku, stock_qty, unit FROM products ORDER BY name')->fetchAll();
$adjustId = parse_int_range($_GET['adjust'] ?? '', 1, PHP_INT_MAX);

$activeNav = 'inventory';
$pageTitle = 'Inventory';
$pageSubtitle = $focusProduct ? 'Stock movement · ' . $focusProduct['name'] : 'Stock levels, adjustments and history';
require __DIR__ . '/includes/header.php';
?>

<section class="stat-grid stat-grid-4">
    <article class="stat-card">
        <div class="stat-icon tone-purple"><i data-lucide="boxes"></i></div>
        <div class="stat-body"><p class="stat-label">Units on hand</p><p class="stat-value"><?= number_format((int) $summary['units']) ?></p>
            <p class="stat-meta">across <?= (int) $summary['products'] ?> products</p></div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-cyan"><i data-lucide="wallet"></i></div>
        <div class="stat-body"><p class="stat-label">Stock value (cost)</p><p class="stat-value"><?= e(money($summary['cost_value'])) ?></p>
            <p class="stat-meta">at purchase price</p></div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-amber"><i data-lucide="triangle-alert"></i></div>
        <div class="stat-body"><p class="stat-label">Low stock</p><p class="stat-value"><?= (int) $summary['low_count'] ?></p>
            <p class="stat-meta"><a href="inventory.php?filter=low">Review items</a></p></div>
    </article>
    <article class="stat-card">
        <div class="stat-icon tone-red"><i data-lucide="package-x"></i></div>
        <div class="stat-body"><p class="stat-label">Out of stock</p><p class="stat-value"><?= (int) $summary['out_count'] ?></p>
            <p class="stat-meta"><a href="inventory.php?filter=out">Review items</a></p></div>
    </article>
</section>

<div class="toolbar">
    <div class="tabs" role="tablist">
        <a href="inventory.php" class="tab<?= $tab === 'stock' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $tab === 'stock' ? 'true' : 'false' ?>">
            <i data-lucide="layers"></i>Current stock</a>
        <a href="inventory.php?tab=history" class="tab<?= $tab === 'history' ? ' is-active' : '' ?>" role="tab" aria-selected="<?= $tab === 'history' ? 'true' : 'false' ?>">
            <i data-lucide="history"></i>Stock history</a>
    </div>
    <button type="button" class="btn btn-primary" data-adjust-open data-product-id="<?= $focusProduct ? (int) $focusProduct['id'] : '' ?>">
        <i data-lucide="arrow-up-down"></i>Adjust stock
    </button>
</div>

<?php if ($tab === 'stock'): ?>
    <?php
    $filter = $_GET['filter'] ?? '';
    $search = clean_text($_GET['q'] ?? '', 100);
    $where = [];
    $params = [];
    if ($filter === 'low') {
        $where[] = 'p.stock_qty > 0 AND p.stock_qty <= p.low_stock_threshold';
    } elseif ($filter === 'out') {
        $where[] = 'p.stock_qty <= 0';
    } elseif ($filter === 'alerts') {
        $where[] = 'p.stock_qty <= p.low_stock_threshold';
    } else {
        $filter = '';
    }
    if ($search !== '') {
        $like = '%' . addcslashes($search, '\\%_') . '%';
        $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $page = parse_int_range($_GET['page'] ?? '1', 1, 100000) ?? 1;
    $perPage = 15;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM products p $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT p.id, p.name, p.sku, p.stock_qty, p.low_stock_threshold, p.unit, p.purchase_price, p.category_id, c.name AS category_name,
                (SELECT MAX(h.created_at) FROM stock_history h WHERE h.product_id = p.id) AS last_movement
         FROM products p LEFT JOIN categories c ON c.id = p.category_id
         $whereSql
         ORDER BY (p.stock_qty <= p.low_stock_threshold) DESC, p.stock_qty ASC, p.name ASC
         LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $queryBase = array_filter(['filter' => $filter, 'q' => $search], 'strlen');
    ?>
    <form method="get" action="inventory.php" class="filters filters-bar" role="search">
        <div class="input-icon filter-search">
            <i data-lucide="search"></i>
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name, SKU or barcode" aria-label="Search stock" maxlength="100">
        </div>
        <select name="filter" aria-label="Stock level" data-autosubmit>
            <option value="">All stock levels</option>
            <option value="alerts" <?= $filter === 'alerts' ? 'selected' : '' ?>>Low + out of stock</option>
            <option value="low" <?= $filter === 'low' ? 'selected' : '' ?>>Low stock</option>
            <option value="out" <?= $filter === 'out' ? 'selected' : '' ?>>Out of stock</option>
        </select>
        <button type="submit" class="btn btn-secondary"><i data-lucide="filter"></i>Apply</button>
        <?php if ($queryBase): ?><a href="inventory.php" class="btn btn-ghost">Clear</a><?php endif; ?>
    </form>

    <div class="card">
        <?php if ($rows): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Product</th>
                        <th>Category</th>
                        <th class="num">In stock</th>
                        <th class="num">Alert at</th>
                        <th>Status</th>
                        <th class="num">Stock value</th>
                        <th>Last movement</th>
                        <th class="actions-col">Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <td>
                                <a class="link-strong" href="inventory.php?product_id=<?= (int) $row['id'] ?>"><?= e($row['name']) ?></a>
                                <small class="mono muted block"><?= e($row['sku']) ?></small>
                            </td>
                            <td><?= $row['category_name'] ? e($row['category_name']) : '<span class="muted">—</span>' ?></td>
                            <td class="num strong"><?= (int) $row['stock_qty'] ?> <small class="muted"><?= e($row['unit']) ?></small></td>
                            <td class="num"><?= (int) $row['low_stock_threshold'] ?></td>
                            <td><?= stock_badge($row) ?></td>
                            <td class="num"><?= e(money((int) $row['stock_qty'] * (float) $row['purchase_price'])) ?></td>
                            <td class="nowrap muted"><?= e(qb_date($row['last_movement'], 'd M Y')) ?></td>
                            <td class="actions-col">
                                <button type="button" class="btn btn-secondary btn-sm" data-adjust-open data-product-id="<?= (int) $row['id'] ?>">
                                    <i data-lucide="arrow-up-down"></i>Adjust
                                </button>
                                <a class="icon-btn" href="inventory.php?product_id=<?= (int) $row['id'] ?>" title="Stock movement"><i data-lucide="history"></i></a>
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
                            <a class="btn btn-ghost btn-sm" href="inventory.php?<?= e(http_build_query($queryBase + ['page' => $page - 1])) ?>"><i data-lucide="chevron-left"></i>Prev</a>
                        <?php endif; ?>
                        <span class="page-now">Page <?= $page ?> of <?= $pages ?></span>
                        <?php if ($page < $pages): ?>
                            <a class="btn btn-ghost btn-sm" href="inventory.php?<?= e(http_build_query($queryBase + ['page' => $page + 1])) ?>">Next<i data-lucide="chevron-right"></i></a>
                        <?php endif; ?>
                    </div>
                </nav>
            <?php endif; ?>
        <?php else: ?>
            <div class="empty">
                <i data-lucide="package-search"></i>
                <h3>Nothing to show</h3>
                <p><?= $where ? 'No products match this filter.' : 'Add products to start tracking stock.' ?></p>
            </div>
        <?php endif; ?>
    </div>

<?php else: ?>
    <?php
    $typeFilter = $_GET['type'] ?? '';
    $where = [];
    $params = [];
    if ($focusProduct) {
        $where[] = 'h.product_id = ?';
        $params[] = (int) $focusProduct['id'];
    }
    if (isset($typeLabels[$typeFilter])) {
        $where[] = 'h.type = ?';
        $params[] = $typeFilter;
    } else {
        $typeFilter = '';
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    $page = parse_int_range($_GET['page'] ?? '1', 1, 100000) ?? 1;
    $perPage = 20;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM stock_history h $whereSql");
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $offset = ($page - 1) * $perPage;

    $stmt = $pdo->prepare(
        "SELECT h.*, p.name AS product_name, p.sku, u.name AS user_name, s.invoice_no
         FROM stock_history h
         JOIN products p ON p.id = h.product_id
         LEFT JOIN users u ON u.id = h.user_id
         LEFT JOIN sales s ON s.id = h.sale_id
         $whereSql
         ORDER BY h.id DESC LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute($params);
    $history = $stmt->fetchAll();
    $queryBase = array_filter(['tab' => 'history', 'product_id' => $focusProduct ? (string) $focusProduct['id'] : '', 'type' => $typeFilter], 'strlen');
    ?>

    <?php if ($focusProduct): ?>
        <?php
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(CASE WHEN change_qty > 0 THEN change_qty ELSE 0 END), 0) AS total_in,
                    COALESCE(SUM(CASE WHEN change_qty < 0 THEN -change_qty ELSE 0 END), 0) AS total_out,
                    COALESCE(SUM(CASE WHEN type = \'sale\' THEN -change_qty ELSE 0 END), 0) AS sold
             FROM stock_history WHERE product_id = ?'
        );
        $stmt->execute([$focusProduct['id']]);
        $movement = $stmt->fetch();
        ?>
        <div class="card focus-card">
            <div class="focus-main">
                <span class="thumb thumb-fallback" data-hue="<?= (int) ($focusProduct['category_id'] ?? 0) ?>"><?= e(mb_strtoupper(mb_substr($focusProduct['name'], 0, 1))) ?></span>
                <div>
                    <h2><?= e($focusProduct['name']) ?></h2>
                    <p class="muted"><span class="mono"><?= e($focusProduct['sku']) ?></span> · <?= e($focusProduct['category_name'] ?? 'Uncategorised') ?> · <?= stock_badge($focusProduct) ?></p>
                </div>
            </div>
            <div class="focus-stats">
                <div><span>In stock</span><strong><?= (int) $focusProduct['stock_qty'] ?></strong></div>
                <div><span>Total in</span><strong class="text-success">+<?= (int) $movement['total_in'] ?></strong></div>
                <div><span>Total out</span><strong class="text-danger">−<?= (int) $movement['total_out'] ?></strong></div>
                <div><span>Sold</span><strong><?= (int) $movement['sold'] ?></strong></div>
            </div>
            <a href="inventory.php?tab=history" class="btn btn-ghost btn-sm"><i data-lucide="x"></i>Show all products</a>
        </div>
    <?php endif; ?>

    <form method="get" action="inventory.php" class="filters filters-bar">
        <input type="hidden" name="tab" value="history">
        <select name="product_id" aria-label="Product" data-autosubmit>
            <option value="">All products</option>
            <?php foreach ($allProducts as $option): ?>
                <option value="<?= (int) $option['id'] ?>" <?= $focusProduct && (int) $focusProduct['id'] === (int) $option['id'] ? 'selected' : '' ?>><?= e($option['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="type" aria-label="Movement type" data-autosubmit>
            <option value="">All movement types</option>
            <?php foreach ($typeLabels as $key => $label): ?>
                <option value="<?= e($key) ?>" <?= $typeFilter === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-secondary"><i data-lucide="filter"></i>Apply</button>
    </form>

    <div class="card">
        <?php if ($history): ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th>Date</th>
                        <?php if (!$focusProduct): ?><th>Product</th><?php endif; ?>
                        <th>Type</th>
                        <th>Reason</th>
                        <th class="num">Before</th>
                        <th class="num">Change</th>
                        <th class="num">After</th>
                        <th>By</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($history as $row): ?>
                        <tr>
                            <td class="nowrap"><?= e(qb_date($row['created_at'], 'd M Y, h:i A')) ?></td>
                            <?php if (!$focusProduct): ?>
                                <td>
                                    <a class="link-strong" href="inventory.php?product_id=<?= (int) $row['product_id'] ?>"><?= e($row['product_name']) ?></a>
                                    <small class="mono muted block"><?= e($row['sku']) ?></small>
                                </td>
                            <?php endif; ?>
                            <td><span class="chip chip-move-<?= (int) $row['change_qty'] >= 0 ? 'in' : 'out' ?>"><?= e($typeLabels[$row['type']] ?? $row['type']) ?></span></td>
                            <td>
                                <?php if ($row['sale_id'] && $row['invoice_no']): ?>
                                    <a href="sales.php?id=<?= (int) $row['sale_id'] ?>"><?= e($row['reason']) ?></a>
                                <?php else: ?>
                                    <?= e($row['reason']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="num muted"><?= (int) $row['stock_before'] ?></td>
                            <td class="num strong <?= (int) $row['change_qty'] >= 0 ? 'text-success' : 'text-danger' ?>">
                                <?= ((int) $row['change_qty'] > 0 ? '+' : '') . (int) $row['change_qty'] ?></td>
                            <td class="num strong"><?= (int) $row['stock_after'] ?></td>
                            <td><?= e($row['user_name'] ?? '—') ?></td>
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
                            <a class="btn btn-ghost btn-sm" href="inventory.php?<?= e(http_build_query($queryBase + ['page' => $page - 1])) ?>"><i data-lucide="chevron-left"></i>Prev</a>
                        <?php endif; ?>
                        <span class="page-now">Page <?= $page ?> of <?= $pages ?></span>
                        <?php if ($page < $pages): ?>
                            <a class="btn btn-ghost btn-sm" href="inventory.php?<?= e(http_build_query($queryBase + ['page' => $page + 1])) ?>">Next<i data-lucide="chevron-right"></i></a>
                        <?php endif; ?>
                    </div>
                </nav>
            <?php endif; ?>
        <?php else: ?>
            <div class="empty">
                <i data-lucide="history"></i>
                <h3>No stock movement found</h3>
                <p>Sales, deliveries and adjustments are recorded here automatically.</p>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- Stock adjustment dialog -->
<div class="modal" id="adjustModal" hidden>
    <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="adjustModalTitle">
        <form method="post" action="inventory.php" id="adjustForm">
            <div class="modal-head">
                <h2 id="adjustModalTitle">Adjust stock</h2>
                <button type="button" class="icon-btn" data-modal-close aria-label="Close"><i data-lucide="x"></i></button>
            </div>
            <div class="modal-body form-stack">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="adjust">
                <input type="hidden" name="return_product" value="<?= $focusProduct ? '1' : '' ?>">

                <div class="field">
                    <label for="adjustProduct">Product <span class="req">*</span></label>
                    <select id="adjustProduct" name="product_id" required>
                        <option value="">Choose a product…</option>
                        <?php foreach ($allProducts as $option): ?>
                            <option value="<?= (int) $option['id'] ?>" data-stock="<?= (int) $option['stock_qty'] ?>" data-unit="<?= e($option['unit']) ?>">
                                <?= e($option['name']) ?> (<?= e($option['sku']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="hint" id="adjustCurrent">Current stock: —</small>
                </div>

                <div class="field">
                    <label>What happened?</label>
                    <div class="segmented" role="radiogroup">
                        <label><input type="radio" name="mode" value="add" checked><span><i data-lucide="plus"></i>Add stock</span></label>
                        <label><input type="radio" name="mode" value="remove"><span><i data-lucide="minus"></i>Remove stock</span></label>
                        <label><input type="radio" name="mode" value="set"><span><i data-lucide="equal"></i>Set count</span></label>
                    </div>
                </div>

                <div class="field-row">
                    <div class="field">
                        <label for="adjustQty" id="adjustQtyLabel">Quantity to add <span class="req">*</span></label>
                        <input type="number" id="adjustQty" name="quantity" min="0" max="1000000" step="1" inputmode="numeric" required>
                        <small class="hint" id="adjustResult">New stock: —</small>
                    </div>
                    <div class="field">
                        <label for="adjustType">Reason <span class="req">*</span></label>
                        <select id="adjustType" name="type" required></select>
                    </div>
                </div>

                <div class="field">
                    <label for="adjustNote">Note <span class="req">*</span></label>
                    <input type="text" id="adjustNote" name="note" maxlength="180" minlength="3" required
                           placeholder="e.g. Supplier invoice 4521, damaged in transit…">
                    <small class="hint">Saved in the stock history with your name, the date and the quantity change.</small>
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-ghost" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i data-lucide="check"></i>Save adjustment</button>
            </div>
        </form>
    </div>
</div>

<?php
$pageData = ['view' => 'inventory', 'adjustReasons' => $adjustReasons, 'adjustProductId' => $adjustId];
$pageScripts = ['assets/js/products.js'];
require __DIR__ . '/includes/footer.php';
