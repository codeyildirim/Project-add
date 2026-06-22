<?php
namespace Core;

class Session
{
    private static bool $started = false;

    public static function start(): void
    {
        if (self::$started || session_status() === PHP_SESSION_ACTIVE) return;

        $lifetime = (int)($_ENV['SESSION_LIFETIME'] ?? 1800);

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => filter_var($_ENV['SESSION_SECURE_COOKIE'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        session_name('SHOP_SID');
        session_start();
        self::$started = true;

        // Inactivity timeout
        if (isset($_SESSION['_last_act']) && time() - $_SESSION['_last_act'] > $lifetime) {
            self::destroy();
            self::start();
            return;
        }
        $_SESSION['_last_act'] = time();
    }

    public static function set(string $key, mixed $value): void   { $_SESSION[$key] = $value; }
    public static function get(string $key, mixed $def = null): mixed { return $_SESSION[$key] ?? $def; }
    public static function has(string $key): bool   { return isset($_SESSION[$key]); }
    public static function remove(string $key): void { unset($_SESSION[$key]); }

    public static function flash(string $key, mixed $value): void { $_SESSION['_flash'][$key] = $value; }

    public static function getFlash(string $key, mixed $def = null): mixed
    {
        $v = $_SESSION['_flash'][$key] ?? $def;
        unset($_SESSION['_flash'][$key]);
        return $v;
    }

    public static function regenerate(): void { session_regenerate_id(true); }

    public static function destroy(): void
    {
        $_SESSION   = [];
        session_destroy();
        self::$started = false;
    }

    // Auth helpers
    public static function setAuthUser(array $user): void
    {
        $_SESSION['auth_user'] = ['id' => $user['id'], 'username' => $user['username'], 'role' => $user['role']];
    }
    public static function getAuthUser(): ?array { return $_SESSION['auth_user'] ?? null; }
    public static function isLoggedIn(): bool    { return isset($_SESSION['auth_user']); }
    public static function isAdmin(): bool       { return ($_SESSION['auth_user']['role'] ?? '') === 'admin'; }

    // Admin session fingerprint — binds the admin session to IP + User-Agent
    public static function setAdminFingerprint(string $ip, string $ua): void
    {
        $_SESSION['_admin_fp'] = [
            'ip' => hash('sha256', $ip),
            'ua' => hash('sha256', $ua),
        ];
    }

    /**
     * Returns true if the current request matches the recorded fingerprint.
     * Returns true (no-op) when no fingerprint is stored (non-admin sessions).
     */
    public static function validateAdminFingerprint(string $ip, string $ua): bool
    {
        $fp = $_SESSION['_admin_fp'] ?? null;
        if ($fp === null) return true; // fingerprint not set — skipped
        return hash_equals($fp['ip'], hash('sha256', $ip))
            && hash_equals($fp['ua'], hash('sha256', $ua));
    }
}
