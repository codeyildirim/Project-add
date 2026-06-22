<?php
namespace Core;

class Security
{
    private const CSRF_KEY = '_csrf';

    public static function getCsrfToken(): string
    {
        if (!Session::has(self::CSRF_KEY)) {
            Session::set(self::CSRF_KEY, bin2hex(random_bytes(32)));
        }
        return Session::get(self::CSRF_KEY);
    }

    public static function validateCsrf(Request $request): void
    {
        $token    = $request->post('csrf_token', '');
        $expected = Session::get(self::CSRF_KEY, '');
        if (!$expected || !hash_equals($expected, $token)) {
            http_response_code(403);
            echo TwigFactory::make()->render('errors/403.html.twig', ['message' => 'CSRF token mismatch.']);
            exit;
        }
        // Rotate token after each successful validation to limit replay window
        Session::set(self::CSRF_KEY, bin2hex(random_bytes(32)));
    }

    public static function redirect(string $path, int $code = 302): never
    {
        // Reject absolute URLs and protocol-relative URLs to prevent open redirect
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            $path = '/';
        }
        header('Location: ' . $path, true, $code);
        exit;
    }

    public static function abort(int $code, string $msg = ''): never
    {
        http_response_code($code);
        $tpl = $code === 403 ? 'errors/403.html.twig' : 'errors/404.html.twig';
        echo TwigFactory::make()->render($tpl, ['message' => $msg]);
        exit;
    }

    public static function requireAuth(): void
    {
        if (!Session::isLoggedIn()) {
            Session::flash('error', 'Bu sayfaya erişmek için giriş yapmalısınız.');
            self::redirect('/auth/login');
        }
    }

    /**
     * Admin panel sayfaları için üçlü güvenlik:
     * 1. Oturum açık mı?
     * 2. Rol admin mi?
     * 3. Admin session fingerprint (IP + UA) eşleşiyor mu?
     */
    public static function requireAdmin(): void
    {
        if (!Session::isLoggedIn()) {
            self::redirect('/');
        }
        if (!Session::isAdmin()) {
            self::abort(403, 'Yönetici yetkisi gereklidir.');
        }
        // Validate IP + UA fingerprint recorded at login
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (!Session::validateAdminFingerprint($ip, $ua)) {
            \Core\AuditLog::record(
                'admin.session.fingerprint_mismatch',
                (int)(Session::getAuthUser()['id'] ?? 0),
                $ip,
                ['ua' => substr($ua, 0, 120)]
            );
            Session::destroy();
            self::abort(403, 'Oturum güvenlik doğrulaması başarısız. Lütfen tekrar giriş yapın.');
        }
    }

    /**
     * Knock yapılmamış session'ları 404 ile savar.
     * Admin panel route'larında ek guard olarak kullanılabilir.
     */
    public static function requireAdminKnock(): void
    {
        if (!\Core\AdminKnocker::hasKnocked() && !Session::isAdmin()) {
            self::abort(404);
        }
    }
}
