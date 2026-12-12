<?php
/**
 * QuickBill POS — category management (add, rename, delete).
 * File: categories.php
 */

define('QB_APP', true);
require __DIR__ . '/includes/auth.php';
require_login();

$pdo = db();

if (is_post()) {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id = parse_int_range($_POST['id'] ?? '', 1, PHP_INT_MAX);
        $name = clean_text($_POST['name'] ?? '', 100);
        $description = clean_text($_POST['description'] ?? '', 255);

        if (mb_strlen($name) < 2) {
            flash('error', 'A category name needs at least 2 characters.');
            redirect('categories.php');
        }

        $dupe = $pdo->prepare('SELECT id FROM categories WHERE name = ? AND id <> ?');
        $dupe->execute([$name, $id ?? 0]);
        if ($dupe->fetchColumn()) {
            flash('error', 'A category named "' . $name . '" already exists.');
            redirect('categories.php');
        }

        if ($id) {
            $pdo->prepare('UPDATE categories SET name = ?, description = ? WHERE id = ?')
                ->execute([$name, $description !== '' ? $description : null, $id]);
            flash('success', 'Category "' . $name . '" updated.');
        } else {
            $pdo->prepare('INSERT INTO categories (name, description) VALUES (?, ?)')
                ->execute([$name, $description !== '' ? $description : null]);
            flash('success', 'Category "' . $name . '" added.');
        }
        redirect('categories.php');
    }

    if ($action === 'delete') {
        $id = parse_int_range($_POST['id'] ?? '', 1, PHP_INT_MAX);
        if ($id) {
            $stmt = $pdo->prepare('SELECT name FROM categories WHERE id = ?');
            $stmt->execute([$id]);
            $name = $stmt->fetchColumn();
            if ($name !== false) {
                // Products keep existing; the foreign key sets their category to NULL.
                $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);
                flash('success', 'Category "' . $name . '" deleted. Its products are now uncategorised.');
            }
        }
        redirect('categories.php');
    }

    redirect('categories.php');
}

$categories = $pdo->query(
    'SELECT c.id, c.name, c.description, c.created_at,
            COUNT(p.id) AS product_count, COALESCE(SUM(p.stock_qty), 0) AS units
     FROM categories c LEFT JOIN products p ON p.category_id = c.id
     GROUP BY c.id, c.name, c.description, c.created_at
     ORDER BY c.name'
)->fetchAll();
$uncategorised = (int) $pdo->query('SELECT COUNT(*) FROM products WHERE category_id IS NULL')->fetchColumn();

$pageTitle = 'Categories';
$pageSubtitle = count($categories) . ' categor' . (count($categories) === 1 ? 'y' : 'ies');
$activeNav = 'categories';
require __DIR__ . '/includes/header.php';
?>

<div class="page-actions">
    <p class="muted">Group products so they are easy to find at the counter.<?php if ($uncategorised > 0): ?>
        <a href="products.php?category=none"><?= $uncategorised ?> product<?= $uncategorised === 1 ? ' has' : 's have' ?> no category.</a><?php endif; ?></p>
    <button type="button" class="btn btn-primary" data-category-new>
        <i data-lucide="plus"></i>Add category
    </button>
</div>

<div class="card">
    <?php if ($categories): ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th>Category</th>
                    <th>Description</th>
                    <th class="num">Products</th>
                    <th class="num">Units in stock</th>
                    <th class="actions-col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($categories as $category): ?>
                    <tr>
                        <td>
                            <div class="cell-main">
                                <span class="swatch" data-hue="<?= (int) $category['id'] ?>"><?= e(mb_strtoupper(mb_substr($category['name'], 0, 1))) ?></span>
                                <strong><?= e($category['name']) ?></strong>
                            </div>
                        </td>
                        <td class="muted"><?= $category['description'] ? e($category['description']) : '—' ?></td>
                        <td class="num">
                            <a href="products.php?category=<?= (int) $category['id'] ?>"><?= (int) $category['product_count'] ?></a>
                        </td>
                        <td class="num"><?= number_format((int) $category['units']) ?></td>
                        <td class="actions-col">
                            <button type="button" class="icon-btn" title="Edit"
                                    data-category-edit
                                    data-id="<?= (int) $category['id'] ?>"
                                    data-name="<?= e($category['name']) ?>"
                                    data-description="<?= e($category['description'] ?? '') ?>">
                                <i data-lucide="pencil"></i>
                            </button>
                            <form method="post" action="categories.php" class="inline-form"
                                  data-confirm="Delete the category “<?= e($category['name']) ?>”? Its <?= (int) $category['product_count'] ?> product(s) will stay, without a category."
                                  data-confirm-label="Delete category">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int) $category['id'] ?>">
                                <button type="submit" class="icon-btn danger" title="Delete"><i data-lucide="trash-2"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="empty">
            <i data-lucide="tags"></i>
            <h3>No categories yet</h3>
            <p>Create your first category to organise products.</p>
        </div>
    <?php endif; ?>
</div>

<div class="modal" id="categoryModal" hidden>
    <div class="modal-dialog modal-sm" role="dialog" aria-modal="true" aria-labelledby="categoryModalTitle">
        <form method="post" action="categories.php">
            <div class="modal-head">
                <h2 id="categoryModalTitle">Add category</h2>
                <button type="button" class="icon-btn" data-modal-close aria-label="Close"><i data-lucide="x"></i></button>
            </div>
            <div class="modal-body form-stack">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" id="categoryId" value="">
                <div class="field">
                    <label for="categoryName">Name <span class="req">*</span></label>
                    <input type="text" id="categoryName" name="name" maxlength="100" minlength="2" required>
                </div>
                <div class="field">
                    <label for="categoryDescription">Description</label>
                    <input type="text" id="categoryDescription" name="description" maxlength="255" placeholder="Optional">
                </div>
            </div>
            <div class="modal-foot">
                <button type="button" class="btn btn-ghost" data-modal-close>Cancel</button>
                <button type="submit" class="btn btn-primary"><i data-lucide="check"></i>Save category</button>
            </div>
        </form>
    </div>
</div>

<?php
$pageScripts = ['assets/js/products.js'];
require __DIR__ . '/includes/footer.php';
