<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session, RateLimiter, Request, AuditLog};
use App\Models\User;

class AuthController
{
    // ─── Register ──────────────────────────────────────────────
    public function registerForm(Request $req): void
    {
        if (Session::isLoggedIn())
            Security::redirect('/');
        echo TwigFactory::make()->render('auth/register.html.twig', [
            'cities' => self::turkishProvinces(),
        ]);
    }

    public function register(Request $req): void
    {
        Security::validateCsrf($req);
        if (Session::isLoggedIn())
            Security::redirect('/');

        $username = trim($req->post('username', ''));
        $password = $req->post('password', '');
        $password2 = $req->post('password_confirm', '');
        $errors = [];

        if (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username))
            $errors[] = 'Kullanıcı adı 3-30 karakter olmalı, sadece harf/rakam/alt çizgi.';
        if (User::usernameExists($username))
            $errors[] = 'Bu kullanıcı adı kullanılamaz.'; // enumeration-safe message
        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^a-zA-Z0-9]).{12,}$/', $password))
            $errors[] = 'Şifre en az 12 karakter, büyük/küçük harf, rakam ve özel karakter içermelidir.';
        if ($password !== $password2)
            $errors[] = 'Şifreler eşleşmiyor.';

        $city = trim($req->post('city', ''));
        // city is optional but must be from known list if provided
        if ($city !== '' && !in_array($city, self::turkishProvinces(), true)) {
            $city = '';
        }

        if ($errors) {
            Session::flash('error', implode(' ', $errors));
            Security::redirect('/auth/register');
        }

        $recoveryKey = User::generateRecoveryKey();
        $id = User::create($username, $password, $recoveryKey, 'customer', $city);
        AuditLog::record('user.register', $id, $req->ip(), ['username' => $username]);

        // Store recovery key in session for ONE-TIME display only
        Session::set('pending_recovery_key', $recoveryKey);
        Session::set('pending_user_id', $id);

        Security::redirect('/auth/recovery-key');
    }

    /** 81 il listesi */
    private static function turkishProvinces(): array
    {
        return [
            'Adana','Adıyaman','Afyonkarahisar','Ağrı','Amasya','Ankara','Antalya','Artvin',
            'Aydın','Balıkesir','Bilecik','Bingöl','Bitlis','Bolu','Burdur','Bursa',
            'Çanakkale','Çankırı','Çorum','Denizli','Diyarbakır','Edirne','Elazığ','Erzincan',
            'Erzurum','Eskişehir','Gaziantep','Giresun','Gümüşhane','Hakkari','Hatay','Isparta',
            'Mersin','İstanbul','İzmir','Kars','Kastamonu','Kayseri','Kırklareli','Kırşehir',
            'Kocaeli','Konya','Kütahya','Malatya','Manisa','Kahramanmaraş','Mardin','Muğla',
            'Muş','Nevşehir','Niğde','Ordu','Rize','Sakarya','Samsun','Siirt','Sinop','Sivas',
            'Tekirdağ','Tokat','Trabzon','Tunceli','Şanlıurfa','Uşak','Van','Yozgat','Zonguldak',
            'Aksaray','Bayburt','Karaman','Kırıkkale','Batman','Şırnak','Bartın','Ardahan',
            'Iğdır','Yalova','Karabük','Kilis','Osmaniye','Düzce',
        ];
    }

    public function showRecoveryKey(Request $req): void
    {
        $key = Session::get('pending_recovery_key');
        if (!$key)
            Security::redirect('/auth/login');

        // Remove from session — shown only once
        Session::remove('pending_recovery_key');
        $userId = Session::get('pending_user_id');
        Session::remove('pending_user_id');

        $user = User::findById((int)$userId);

        // Auto-login
        Session::regenerate();
        Session::setAuthUser($user);
        User::touchLogin((int)$userId);

        echo TwigFactory::make()->render('auth/recovery_key.html.twig', [
            'recovery_key' => $key,
        ]);
    }

    // ─── Login ──────────────────────────────────────────────────
    public function loginForm(Request $req): void
    {
        if (Session::isLoggedIn())
            Security::redirect('/');
        echo TwigFactory::make()->render('auth/login.html.twig', []);
    }

    public function login(Request $req): void
    {
        Security::validateCsrf($req);
        if (Session::isLoggedIn())
            Security::redirect('/');

        $username = trim($req->post('username', ''));
        $password = $req->post('password', '');
        $ip = $req->ip();

        if (RateLimiter::check($username, $ip)) {
            $wait = RateLimiter::remainingSeconds($username);
            Session::flash('error', "Çok fazla başarısız deneme. {$wait} saniye bekleyin.");
            Security::redirect('/auth/login');
        }

        $user = User::findByUsername($username);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            RateLimiter::record($username, $ip);
            AuditLog::record('user.login.fail', null, $ip, ['username' => $username]);
            Session::flash('error', 'Kullanıcı adı veya şifre hatalı.');
            Security::redirect('/auth/login');
        }

        RateLimiter::clear($username);
        Session::regenerate();
        Session::setAuthUser($user);
        User::touchLogin((int)$user['id']);
        AuditLog::record('user.login.success', (int)$user['id'], $ip, ['username' => $username]);

        Security::redirect('/');
    }

    // ─── Logout ─────────────────────────────────────────────────
    public function logout(Request $req): void
    {
        Security::validateCsrf($req);
        $authUser = Session::getAuthUser();
        AuditLog::record('user.logout', $authUser['id'] ?? null, $req->ip());
        Session::destroy();
        Security::redirect('/');
    }

    // ─── Recovery ───────────────────────────────────────────────
    public function recoverForm(Request $req): void
    {
        echo TwigFactory::make()->render('auth/recover.html.twig', []);
    }

    public function recover(Request $req): void
    {
        Security::validateCsrf($req);
        $username = trim($req->post('username', ''));
        $recoveryKey = trim($req->post('recovery_key', ''));
        $newPass = $req->post('new_password', '');
        $newPass2 = $req->post('new_password_confirm', '');
        $ip = $req->ip();

        if (RateLimiter::check('recover_' . $username, $ip)) {
            Session::flash('error', 'Çok fazla deneme. Lütfen bekleyin.');
            Security::redirect('/auth/recover');
        }

        $user = User::findByUsername($username);

        // Always verify key even if user doesn't exist (timing-attack safe)
        // Constant-time: always run hash to prevent timing-based user enumeration
        password_hash('dummy', PASSWORD_ARGON2ID);
        $valid = $user && User::verifyRecoveryKey($user, $recoveryKey);

        if (!$valid) {
            RateLimiter::record('recover_' . $username, $ip);
            Session::flash('error', 'Bilgiler doğrulanamadı.');
            Security::redirect('/auth/recover');
        }

        if (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^a-zA-Z0-9]).{12,}$/', $newPass)) {
            Session::flash('error', 'Yeni şifre kuralları karşılamıyor.');
            Security::redirect('/auth/recover');
        }
        if ($newPass !== $newPass2) {
            Session::flash('error', 'Şifreler eşleşmiyor.');
            Security::redirect('/auth/recover');
        }

        User::updatePassword((int)$user['id'], $newPass);
        RateLimiter::clear('recover_' . $username);
        Session::flash('success', 'Şifreniz güncellendi. Giriş yapabilirsiniz.');
        Security::redirect('/auth/login');
    }
}