<?php

require_once __DIR__ . '/config/db.php';

$error = '';

/* Redirect if already logged in */
if (!empty($_SESSION['user'])) {
  header('Location: dashboard.php');
  exit;
}

/* Create default administrator if no users exist */
$stmt = $db->query("SELECT COUNT(*) FROM users");
$userCount = (int)$stmt->fetchColumn();

if ($userCount === 0) {
  $stmt = $db->prepare("
        INSERT INTO users (username, password, name)
        VALUES (?, ?, ?)
    ");

  $stmt->execute([
    'admin',
    password_hash('admin123', PASSWORD_DEFAULT),
    'Administrator'
  ]);
}

/* Handle login */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

  $token = $_POST['csrf'] ?? '';

  if (!hash_equals($_SESSION['csrf'], $token)) {

    $error = 'Invalid security token. Refresh and try again.';
  } else {

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {

      $error = 'Please enter your username and password.';
    } else {

      $stmt = $db->prepare("
                SELECT id, username, password, name
                FROM users
                WHERE username = ?
                LIMIT 1
            ");

      $stmt->execute([$username]);

      $user = $stmt->fetch();

      if ($user && password_verify($password, $user['password'])) {

        session_regenerate_id(true);

        $_SESSION['user'] = [
          'id' => $user['id'],
          'username' => $user['username'],
          'name' => $user['name']
        ];

        $_SESSION['csrf'] = bin2hex(random_bytes(32));

        header('Location: dashboard.php');
        exit;
      } else {

        $error = 'Incorrect username or password.';
      }
    }
  }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

  <meta charset="UTF-8">

  <meta name="viewport"
    content="width=device-width, initial-scale=1.0">

  <title>Login | QuickBill POS</title>

  <link rel="stylesheet"
    href="/quickbill-pos/assets/css/style.css?v=1">

  <link rel="preconnect" href="https://fonts.googleapis.com">

  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap"
    rel="stylesheet">

  <script src="https://unpkg.com/lucide@latest"></script>

</head>

<body class="login-body">

  <div class="login-container">

    <div class="login-card">

      <div class="login-logo">
        <i data-lucide="shopping-bag"></i>
      </div>

      <h1>QuickBill POS</h1>

      <p class="login-subtitle">
        Sign in to manage your store
      </p>

      <?php if ($error): ?>

        <div class="login-error">
          <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
        </div>

      <?php endif; ?>

      <form method="POST" class="login-form">

        <input
          type="hidden"
          name="csrf"
          value="<?= htmlspecialchars($_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">

        <div class="form-group">

          <label for="username">Username</label>

          <div class="login-input">
            <i data-lucide="user"></i>

            <input
              type="text"
              id="username"
              name="username"
              placeholder="Enter username"
              autocomplete="username"
              required>
          </div>

        </div>

        <div class="form-group">

          <label for="password">Password</label>

          <div class="login-input">
            <i data-lucide="lock"></i>

            <input
              type="password"
              id="password"
              name="password"
              placeholder="Enter password"
              autocomplete="current-password"
              required>
          </div>

        </div>

        <button type="submit" class="login-button">
          Sign In
          <i data-lucide="arrow-right"></i>
        </button>

      </form>

      <div class="login-footer">
        Scan. Bill. Pay. Done.
      </div>

      <div class="login-demo">
        Default login: <strong>admin</strong> /
        <strong>admin123</strong>
      </div>

    </div>

  </div>

  <script>
    if (window.lucide) {
      lucide.createIcons();
    }
  </script>

</body>

</html>