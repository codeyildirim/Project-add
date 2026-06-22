<?php
namespace App\Controllers;

use Core\{Request, Session};
use App\Models\{PwaInstall, PwaSubscription, SiteSettings};

class PwaController
{
    /**
     * GET /manifest.webmanifest
     * Serves the dynamic PWA manifest JSON
     */
    public function manifest(Request $req): void
    {
        $settings = SiteSettings::all();
        $cfg      = require BASE_PATH . '/config/app.php';

        $appName = $settings['app_name']        ?? $cfg['name'] ?? 'Shop';
        $theme   = $settings['pwa_theme_color'] ?? '#0088ff';
        $bg      = $settings['pwa_bg_color']    ?? '#0a0a0a';
        $icon    = $settings['pwa_icon_path']   ?? '/assets/img/pwa-icon-512.png';
        $icon192 = str_replace('-512', '-192', $icon);

        $manifest = [
            'name'             => $appName,
            'short_name'       => mb_substr($appName, 0, 12),
            'description'      => 'Güvenli, gizlilik odaklı alışveriş platformu.',
            'start_url'        => '/',
            'scope'            => '/',
            'display'          => 'standalone',
            'orientation'      => 'portrait-primary',
            'background_color' => $bg,
            'theme_color'      => $theme,
            'lang'             => 'tr',
            'icons'            => [
                ['src' => $icon192, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
                ['src' => $icon,    'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
            ],
            'prefer_related_applications' => false,
        ];

        header('Content-Type: application/manifest+json; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        echo json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * POST /pwa/install-track
     * Logs a PWA install event
     */
    public function trackInstall(Request $req): void
    {
        // CSRF not required for this async endpoint — rate-limit via IP is sufficient
        $user   = Session::getAuthUser();
        $userId = $user ? (int)$user['id'] : null;
        $ip     = $req->ip();
        $ua     = $_SERVER['HTTP_USER_AGENT'] ?? '';

        PwaInstall::create($userId, $ip, $ua);

        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
    }

    /**
     * POST /pwa/subscribe
     * Saves a push notification subscription
     */
    public function subscribe(Request $req): void
    {
        $endpoint = trim($req->post('endpoint', ''));
        $p256dh   = trim($req->post('p256dh', ''));
        $auth     = trim($req->post('auth', ''));

        if ($endpoint === '' || $p256dh === '' || $auth === '') {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Missing fields']);
            return;
        }

        $user   = Session::getAuthUser();
        $userId = $user ? (int)$user['id'] : null;

        PwaSubscription::save($userId, $endpoint, $p256dh, $auth);

        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
    }

    /**
     * GET /pwa/close-banner
     * Sets a 90-day cookie so the PWA modal never shows again
     */
    public function closeBanner(Request $req): void
    {
        setcookie('pwa_closed', '1', [
            'expires'  => time() + 60 * 60 * 24 * 90,
            'path'     => '/',
            'httponly' => false,
            'samesite' => 'Lax',
        ]);

        $referer = $_SERVER['HTTP_REFERER'] ?? '/';
        $parsed  = parse_url($referer);
        $host    = $parsed['host'] ?? '';
        $myHost  = $_SERVER['HTTP_HOST'] ?? '';
        header('Location: ' . ($host === $myHost || $host === '' ? $referer : '/'));
        exit;
    }
}
