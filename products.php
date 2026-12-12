<?php require 'includes/header.php';
$msg = '';
if (posted()) {
  try {
    if (isset($_POST['delete'])) {
      $db->beginTransaction();
      $id = (int)$_POST['delete'];
      $db->prepare('DELETE FROM stock_history WHERE product_id=?')->execute([$id]);
      $db->prepare('DELETE FROM products WHERE id=?')->execute([$id]);
      $db->commit();
      $msg = 'Product deleted.';
    } else {
      $v = array_map('trim', $_POST);
      foreach (['name', 'sku', 'barcode', 'category'] as $k) if (($v[$k] ?? '') === '') throw new DomainException('Fill in every field.');
      foreach (['purchase_price', 'selling_price', 'gst'] as $k) if (!is_numeric($v[$k]) || $v[$k] < 0) throw new DomainException('Prices and GST must be 0 or more.');
      $db->beginTransaction();
      $db->prepare('INSERT IGNORE INTO categories(name) VALUES(?)')->execute([$v['category']]);
      $cat = all('SELECT id FROM categories WHERE name=?', [$v['category']])[0]['id'];
      $data = [$cat, $v['name'], $v['sku'], $v['barcode'], $v['purchase_price'], $v['selling_price'], $v['gst']];
      if ($v['id']) $db->prepare('UPDATE products SET category_id=?,name=?,sku=?,barcode=?,purchase_price=?,selling_price=?,gst=? WHERE id=?')->execute([...$data, $v['id']]);
      else $db->prepare('INSERT INTO products(category_id,name,sku,barcode,purchase_price,selling_price,gst) VALUES(?,?,?,?,?,?,?)')->execute($data);
      $pid = $v['id'] ?: $db->lastInsertId();
      if (!empty($_FILES['image']['tmp_name'])) {
        $info = getimagesize($_FILES['image']['tmp_name']);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png'][$info[2] ?? 0] ?? null;
        if (!$ext) throw new DomainException('Use a JPG or PNG image.');
        $path = "assets/images/p$pid.$ext";
        move_uploaded_file($_FILES['image']['tmp_name'], $path);
        $db->prepare('UPDATE products SET image=? WHERE id=?')->execute([$path, $pid]);
      }
      $db->commit();
      $msg = 'Product saved.';
    }
  } catch (Exception $x) {
    if ($db->inTransaction()) $db->rollBack();
    $msg = $x instanceof DomainException ? $x->getMessage() : ($x->getCode() == '23000' ? 'Duplicate SKU or barcode, or this product already has sales.' : 'Could not save.');
  }
}
$ed = all('SELECT p.*,c.name category FROM products p JOIN categories c ON c.id=p.category_id WHERE p.id=?', [(int)($_GET['edit'] ?? 0)])[0] ?? [];
echo '<p class=err>' . e($msg) . '</p><form method=post action=products.php class="box grid" enctype=multipart/form-data>' . csrf() . '<input type=hidden name=id value="' . e($ed['id'] ?? '') . '">';
foreach (['name' => 'Name', 'sku' => 'SKU', 'barcode' => 'Barcode', 'category' => 'Category', 'purchase_price' => 'Purchase price', 'selling_price' => 'Selling price', 'gst' => 'GST %'] as $k => $l) echo "<label>$l<input name=$k required value=\"" . e($ed[$k] ?? '') . '"></label>';
echo '<input type=file name=image accept="image/*"><button>Save product</button></form><div class=box><form><input name=q placeholder="Search name, SKU, barcode or category" value="' . e($_GET['q'] ?? '') . '"></form>';
$like = '%' . ($_GET['q'] ?? '') . '%';
table(['Name', 'SKU', 'Barcode', 'Category', 'Price', 'Stock', ''], array_map(
  fn($r) => [
    e($r['name']),
    e($r['sku']),
    e($r['barcode']),
    e($r['category']),
    $r['selling_price'],
    $r['stock'],
    "<a href='products.php?edit={$r['id']}'>Edit</a><form method=post onsubmit=\"return confirm('Delete this product?')\">" . csrf() . "<button name=delete value={$r['id']}>Delete</button></form>"
  ],
  all('SELECT p.*,c.name category FROM products p JOIN categories c ON c.id=p.category_id WHERE CONCAT_WS(" ",p.name,p.sku,p.barcode,c.name) LIKE ? ORDER BY p.name', [$like])
));
echo '</div></div>';
