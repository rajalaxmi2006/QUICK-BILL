<?php
/**
 * QuickBill POS — bootstrap, secure session and authentication.
 * File: includes/auth.php
 *
 * Every entry script starts with:
 *     define('QB_APP', true);
 *     require __DIR__ . '/includes/auth.php';
 *     require_login();
 * API scripts additionally define('QB_API', true) so errors are sent as JSON.
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once dirname(__DIR__) . '/config/app.php';
require_once dirname(__DIR__) . '/config/db.php';
require_once __DIR__ . '/functions.php';

date_default_timezone_set(APP_TIMEZONE);
mb_internal_encoding('UTF-8');

// ---- Error handling: log everything, show nothing sensitive ----------------
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

set_exception_handler(function (Throwable $e): void {
    error_log('QuickBill error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

    if (!headers_sent()) {
        http_response_code(500);
    }
    $detail = APP_DEBUG ? $e->getMessage() : null;

    if (defined('QB_API')) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['ok' => false, 'message' => 'Something went wrong. Please try again.', 'debug' => $detail]);
        exit;
    }

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Something went wrong</title></head>'
        . '<body style="font-family:Inter,system-ui,sans-serif;background:#090E1F;color:#F8FAFC;display:grid;place-items:center;min-height:100vh;margin:0">'
        . '<div style="max-width:460px;padding:32px;text-align:center">'
        . '<h1 style="font-size:22px;margin:0 0 12px">Something went wrong</h1>'
        . '<p style="color:#A78BFA;line-height:1.6;margin:0 0 8px">QuickBill could not complete that request. '
        . 'Please check that MySQL is running and the database has been imported, then try again.</p>'
        . ($detail ? '<pre style="text-align:left;white-space:pre-wrap;background:#25215B;padding:12px;border-radius:8px;font-size:12px">' . e($detail) . '</pre>' : '')
        . '<p><a href="index.php" style="color:#22D3EE">Back to QuickBill</a></p></div></body></html>';
    exit;
});

// ---- Security headers --------------------------------------------------------
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    if (!ALLOW_FRAMING) {
        header('X-Frame-Options: SAMEORIGIN');
    }
}

// ---- Secure session ------------------------------------------------------------
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    // Cookies only, except in the embedded-preview fallback (see config/app.php).
    // API responses are JSON, so links are never rewritten there.
    ini_set('session.use_only_cookies', SESSION_URL_FALLBACK ? '0' : '1');
    ini_set('session.use_trans_sid', SESSION_URL_FALLBACK && !defined('QB_API') ? '1' : '0');
    ini_set('session.gc_maxlifetime', (string) max(SESSION_IDLE_TIMEOUT, 1440));

    $sameSite = in_array(SESSION_COOKIE_SAMESITE, ['Lax', 'Strict', 'None'], true) ? SESSION_COOKIE_SAMESITE : 'Lax';
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,                                   // cookie dies with the browser
        'path'     => '/',
        'secure'   => SESSION_COOKIE_SECURE || $sameSite === 'None',
        'httponly' => true,                                // not readable from JavaScript
        // PHP < 8.5 has no "partitioned" option; the attribute rides on SameSite.
        'samesite' => $sameSite . (SESSION_COOKIE_PARTITIONED && $sameSite === 'None' ? '; Partitioned' : ''),
    ]);
    session_start();
}

// Log out sessions that have been idle for too long.
if (isset($_SESSION['user_id'], $_SESSION['last_activity'])
    && time() - (int) $_SESSION['last_activity'] > SESSION_IDLE_TIMEOUT) {
    $_SESSION = [];
    session_regenerate_id(true);
    flash('info', 'You were signed out after a period of inactivity.');
}
$_SESSION['last_activity'] = time();

/* ==========================================================================
 * Authentication
 * ========================================================================== */

/** The signed-in user (fresh from the database), or null. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $stmt = db()->prepare('SELECT id, name, username, email, role, is_active, must_change_password FROM users WHERE id = ?');
        $stmt->execute([(int) $_SESSION['user_id']]);
        $row = $stmt->fetch();
        if ($row && (int) $row['is_active'] === 1) {
            $user = $row;
        } else {
            unset($_SESSION['user_id']); // account removed or disabled
        }
    }
    return $user;
}

function current_user_id(): ?int
{
    $user = current_user();
    return $user ? (int) $user['id'] : null;
}

/** Block the request unless a user is signed in. */
function require_login(): void
{
    if (current_user() !== null) {
        return;
    }
    if (defined('QB_API')) {
        json_response(['ok' => false, 'login_required' => true, 'message' => 'Please sign in again.'], 401);
    }
    redirect('login.php');
}

/**
 * Check credentials and start an authenticated session.
 * Returns ['ok' => bool, 'message' => string].
 */
function attempt_login(string $username, string $password): array
{
    $generic = 'Incorrect username or password.';
    $pdo = db();

    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    if (!$user) {
        // Spend the same time as a real check so usernames cannot be probed.
        password_verify($password, '$2y$10$YPAtNsic5zL.FKpZ0HMeleMYZLEtcuBqt8457W2PKzldCV8ZU3Wqa');
        return ['ok' => false, 'message' => $generic];
    }

    if ($user['locked_until'] !== null && strtotime($user['locked_until']) > time()) {
        $minutes = max(1, (int) ceil((strtotime($user['locked_until']) - time()) / 60));
        return ['ok' => false, 'message' => 'Too many failed attempts. Try again in ' . $minutes . ' minute' . ($minutes > 1 ? 's' : '') . '.'];
    }

    if ((int) $user['is_active'] !== 1 || !password_verify($password, $user['password_hash'])) {
        $attempts = (int) $user['failed_attempts'] + 1;
        if ($attempts >= LOGIN_MAX_ATTEMPTS) {
            $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?')
                ->execute([LOGIN_LOCK_MINUTES, $user['id']]);
            return ['ok' => false, 'message' => 'Too many failed attempts. Try again in ' . LOGIN_LOCK_MINUTES . ' minutes.'];
        }
        $pdo->prepare('UPDATE users SET failed_attempts = ? WHERE id = ?')->execute([$attempts, $user['id']]);
        return ['ok' => false, 'message' => $generic];
    }

    // Upgrade the hash transparently if PHP's default algorithm/cost changed.
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
    }

    $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')
        ->execute([$user['id']]);

    // New session id on privilege change (prevents session fixation).
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['last_activity'] = time();
    unset($_SESSION['csrf_token']);

    return ['ok' => true, 'message' => 'Welcome back, ' . $user['name'] . '.'];
}

/** End the session completely. */
function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    session_destroy();
}
