<?php
/**
 * Application bootstrap. Every entry point (pages, API, cron) requires this file.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_VERSION', '0.3.0');

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    exit('includes/config.php is missing. Copy includes/config-example.php and fill it in.');
}
$GLOBALS['config'] = require $configFile;

function config(string $key, $default = null)
{
    $value = $GLOBALS['config'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

define('IS_CLI', PHP_SAPI === 'cli');
define('IS_PROD', config('env') === 'production');

error_reporting(E_ALL);
ini_set('display_errors', IS_PROD ? '0' : '1');
ini_set('log_errors', '1');
date_default_timezone_set('UTC');

require_once __DIR__ . '/db.php';
db_connect(config('db'));

require_once __DIR__ . '/balance.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/inventory_functions.php';
require_once __DIR__ . '/gacha.php';
require_once __DIR__ . '/chat.php';
require_once __DIR__ . '/ui.php';

// ---------------------------------------------------------------------------
// Session and auth
// ---------------------------------------------------------------------------
if (!IS_CLI && session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('tradegame');
    session_start();
}

/** Logged-in player id or 0. */
function current_pid(): int
{
    return (int)($_SESSION['pid'] ?? 0);
}

function is_logged_in(): bool
{
    return current_pid() > 0;
}

/** Redirects guests to the login page. */
function require_login(): void
{
    if (!is_logged_in()) {
        flash('warning', 'You need to be logged in to do that.');
        redirect('login.php');
    }
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

// ---------------------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------------------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Validates the token on a POST request; dies with 403 on failure. */
function csrf_check(): void
{
    $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF'] ?? '');
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(403);
        exit('Invalid or expired form token. Go back, refresh the page and try again.');
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

// ---------------------------------------------------------------------------
// Flash messages (shown once on the next rendered page)
// ---------------------------------------------------------------------------
function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/**
 * Battle / action log. Game functions append lines here and pages render them.
 * Lines are HTML; use e() on any player-supplied text.
 */
function log_line(string $html, string $kind = 'info'): void
{
    $GLOBALS['game_log'][] = ['html' => $html, 'kind' => $kind];
}

function take_log(): array
{
    $l = $GLOBALS['game_log'] ?? [];
    $GLOBALS['game_log'] = [];
    return $l;
}

/** Persist the current log into the session so it survives a redirect. */
function stash_log(string $key): void
{
    $_SESSION['log_' . $key] = take_log();
}

function unstash_log(string $key): array
{
    $l = $_SESSION['log_' . $key] ?? [];
    unset($_SESSION['log_' . $key]);
    return $l;
}

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
