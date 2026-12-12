<?php require 'config/db.php';
if (!$db->query('SELECT COUNT(*) FROM users')->fetchColumn())
  $db->prepare('INSERT INTO users(username,password,name) VALUES(?,?,?)')->execute(['admin', password_hash('admin123', PASSWORD_DEFAULT), 'Admin']);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
  $q = $db->prepare('SELECT * FROM users WHERE username=?');
  $q->execute([$_POST['username'] ?? '']);
  $u = $q->fetch();
  if ($u && password_verify($_POST['password'] ?? '', $u['password'])) {
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => $u['id'], 'name' => $u['name']];
    header('Location: dashboard.php');
    exit;
  }
  $error = 'Wrong username or password.';
} ?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>QuickBill POS</title>
<link rel="stylesheet" href="assets/css/style.css">
<form method="post" class="box login">
  <h1>QuickBill POS</h1>
  <p>Scan. Bill. Pay. Done.</p>
  <input type="hidden" name="csrf" value="<?= $_SESSION['csrf'] ?>">
  <input name="username" placeholder="Username" required autofocus><input type="password" name="password" placeholder="Password" required>
  <p class="err"><?= e($error) ?></p><button>Log in</button>
</form>