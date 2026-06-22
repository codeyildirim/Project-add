<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session, RateLimiter, AdminKnocker, Request, AuditLog, TotpAuth};
use App\Models\User;

/**
 * Admin'e özel giriş / çıkış controller'ı.
 * Sayfaya erişmek için önce knock yapılmış olmalı.
 */
class AdminAuthController
{
    private function adminPath(): string
    {
        return '/' . trim($_ENV['ADMIN_PATH_PREFIX'] ?? 'secret-panel', '/');
    }

    // ─── Login Form ────────────────────────────────────────────
    public function loginForm(Request $req): void
    {
        // Knock yapılmamışsa → 404 (sayfa var bile değil)
        if (!AdminKnocker::hasKnocked()) {
            Security::abort(404);
        }

        // Zaten admin olarak giriş yapmışsa → panel'e yönlendir
        if (Session::isAdmin()) {
            Security::redirect($this->adminPath());
        }

        // Normal kullanıcı girişi yapmışsa → önce logout etsin
        if (Session::isLoggedIn()) {
            Security::abort(403, 'Bu sayfaya erişmek için mevcut oturumunuzu kapatın.');
        }

        echo TwigFactory::make()->render('admin/login.html.twig', [
            'admin_path' => $this->adminPath(),
        ]);
    }

    // ─── Login POST ────────────────────────────────────────────
    public function login(Request $req): void
    {
        // Knock kontrolü
        if (!AdminKnocker::hasKnocked()) {
            Security::abort(404);
        }

        Security::validateCsrf($req);

        $username = trim($req->post('username', ''));
        $password = $req->post('password', '');
        $ip       = $req->ip();

        // Rate limiting (admin için ayrı prefix)
        if (RateLimiter::check('adm_' . $username, $ip)) {
            $wait = RateLimiter::remainingSeconds('adm_' . $username);
            Session::flash('error', "Çok fazla başarısız deneme. {$wait} saniye bekleyin.");
            Security::redirect($this->adminPath() . '/login');
        }

        $user = User::findByUsername($username);

        // Hem kullanıcı var mı hem şifre doğru mu hem de admin mi kontrol et
        if (!$user || !password_verify($password, $user['password_hash']) || $user['role'] !== 'admin') {
            RateLimiter::record('adm_' . $username, $ip);
            AuditLog::record('admin.login.fail', null, $ip, ['username' => $username]);
            // Enumeration-safe: her durumda aynı hata mesajı
            Session::flash('error', 'Kimlik bilgileri doğrulanamadı.');
            Security::redirect($this->adminPath() . '/login');
        }

        RateLimiter::clear('adm_' . $username);

        // ── TOTP check ──────────────────────────────────────────────────────
        if (!empty($user['totp_enabled']) && !empty($user['totp_secret'])) {
            // Store pending auth in session; do NOT log the user in yet
            Session::set('_totp_pending_id', (int)$user['id']);
            AuditLog::record('admin.login.totp_required', (int)$user['id'], $ip, ['username' => $username]);
            AdminKnocker::clear();
            Security::redirect($this->adminPath() . '/login/totp');
        }

        // ── Full session setup (no 2FA or 2FA not enabled) ──────────────────
        Session::regenerate();
        Session::setAuthUser($user);
        Session::setAdminFingerprint($ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
        User::touchLogin((int)$user['id']);
        AuditLog::record('admin.login.success', (int)$user['id'], $ip, ['username' => $username]);

        // Başarılı girişten sonra knock'u temizle (tek kullanım gibi davranır)
        AdminKnocker::clear();

        Security::redirect($this->adminPath());
    }

    // ─── Logout ───────────────────────────────────────────────
    public function logout(Request $req): void
    {
        Security::validateCsrf($req);
        $authUser = Session::getAuthUser();
        $ip       = $req->ip();
        AuditLog::record('admin.logout', $authUser['id'] ?? null, $ip);
        AdminKnocker::clear();
        Session::destroy();
        Security::redirect('/');
    }

    // ─── TOTP Verification ───────────────────────────────────────────────
    public function totpForm(Request $req): void
    {
        if (!Session::get('_totp_pending_id')) Security::abort(403);
        echo TwigFactory::make()->render('admin/login_totp.html.twig', [
            'admin_path' => $this->adminPath(),
        ]);
    }

    public function totpVerify(Request $req): void
    {
        Security::validateCsrf($req);
        $pendingId = (int)Session::get('_totp_pending_id');
        if (!$pendingId) Security::abort(403);

        $ip   = $req->ip();
        $user = User::findById($pendingId);
        if (!$user) Security::abort(403);

        // Rate-limit TOTP brute force
        if (RateLimiter::check('totp_' . $pendingId, $ip)) {
            AuditLog::record('admin.totp.rate_limited', $pendingId, $ip);
            Session::flash('error', 'Çok fazla deneme. Lütfen bekleyin.');
            Security::redirect($this->adminPath() . '/login/totp');
        }

        $code = trim($req->post('totp_code', ''));
        if (!TotpAuth::verify((string)$user['totp_secret'], $code)) {
            RateLimiter::record('totp_' . $pendingId, $ip);
            AuditLog::record('admin.totp.fail', $pendingId, $ip);
            Session::flash('error', 'Doğrulama kodu hatalı.');
            Security::redirect($this->adminPath() . '/login/totp');
        }

        // TOTP OK — complete login
        RateLimiter::clear('totp_' . $pendingId);
        Session::remove('_totp_pending_id');
        Session::regenerate();
        Session::setAuthUser($user);
        Session::setAdminFingerprint($ip, $_SERVER['HTTP_USER_AGENT'] ?? '');
        User::touchLogin($pendingId);
        AuditLog::record('admin.totp.success', $pendingId, $ip);

        Security::redirect($this->adminPath());
    }

    // ─── 2FA Setup ───────────────────────────────────────────────────────
    public function totpSetupForm(Request $req): void
    {
        Security::requireAdmin();
        $user   = User::findById((int)(Session::getAuthUser()['id'] ?? 0));
        $secret = TotpAuth::generateSecret();
        Session::set('_totp_setup_secret', $secret);
        $qrSvg  = TotpAuth::getQrSvg($secret, $user['username'] ?? 'admin');

        echo TwigFactory::make()->render('admin/2fa_setup.html.twig', [
            'secret' => $secret,
            'qr_svg' => $qrSvg,
        ]);
    }

    public function totpSetupSave(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);

        $secret = Session::get('_totp_setup_secret');
        if (!$secret) {
            Session::flash('error', 'Kurulum oturumu geçersiz. Tekrar deneyin.');
            Security::redirect($this->adminPath() . '/profile/2fa-setup');
        }

        $code = trim($req->post('totp_code', ''));
        if (!TotpAuth::verify($secret, $code)) {
            Session::flash('error', 'Doğrulama kodu hatalı. Lütfen tekrar deneyin.');
            Security::redirect($this->adminPath() . '/profile/2fa-setup');
        }

        $userId = (int)(Session::getAuthUser()['id'] ?? 0);
        User::saveTotpSecret($userId, $secret);
        Session::remove('_totp_setup_secret');
        AuditLog::record('admin.totp.enabled', $userId, $req->ip());

        Session::flash('success', '2FA başarıyla etkinleştirildi.');
        Security::redirect($this->adminPath());
    }

    public function totpDisable(Request $req): void
    {
        Security::requireAdmin();
        Security::validateCsrf($req);
        $userId = (int)(Session::getAuthUser()['id'] ?? 0);
        User::disableTotp($userId);
        AuditLog::record('admin.totp.disabled', $userId, $req->ip());
        Session::flash('success', '2FA devre dışı bırakıldı.');
        Security::redirect($this->adminPath());
    }
}
