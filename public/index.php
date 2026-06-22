<?php
declare(strict_types=1);

const BASE_PATH = __DIR__ . '/..';

require_once BASE_PATH . '/vendor/autoload.php';

// Load .env manually (no external lib)
if (file_exists(BASE_PATH . '/.env')) {
    foreach (file(BASE_PATH . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $_ENV[trim($k)] = trim($v, " \"\t\n\r\0\x0B");
        putenv(trim($k) . '=' . trim($v, " \"\t\n\r\0\x0B"));
    }
}

// Error display: never show raw PHP errors to the browser in production
if (filter_var($_ENV['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    error_reporting(E_ALL);
    ini_set('log_errors', '1');
}

// Start session
\Core\Session::start();

// Send HTTP security headers (CSP, X-Frame-Options, HSTS, etc.)
\Core\SecurityHeaders::send();

// ── CAPTCHA Middleware ───────────────────────────────────────────
// Herkese açık sayfalar için cookie doğrulaması.
// Admin paneli kendi auth ile korunuyor — CAPTCHA'ya gerek yok.
$_captchaUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$_captchaBypass = [
    '/captcha', '/assets', '/manage', '/auth/login', '/auth/register',
    '/admin-knock',
];
$_skipCaptcha = false;
foreach ($_captchaBypass as $_prefix) {
    if (str_starts_with((string)$_captchaUri, $_prefix)) { $_skipCaptcha = true; break; }
}
if (!$_skipCaptcha && !\Core\Captcha::isValid()) {
    \Core\Security::redirect('/captcha?next=' . urlencode((string)$_captchaUri));
}
// ─────────────────────────────────────────────────────────────────

// Route
$request = new \Core\Request();
$router  = new \Core\Router();

(require BASE_PATH . '/config/routes.php')($router);

$router->dispatch($request);
