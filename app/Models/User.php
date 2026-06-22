<?php
namespace App\Models;

use Core\Database;

class User
{
    public static function findByUsername(string $username): ?array
    {
        return Database::fetch('SELECT * FROM users WHERE username = ?', [$username]);
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM users WHERE id = ?', [$id]);
    }

    public static function usernameExists(string $username): bool
    {
        return (bool)Database::fetch('SELECT id FROM users WHERE username = ?', [$username]);
    }

    public static function create(string $username, string $password, string $recoveryKey, string $role = 'customer', string $city = ''): int
    {
        Database::run(
            'INSERT INTO users (username, password_hash, recovery_key_hash, role, city) VALUES (?, ?, ?, ?, ?)',
            [
                $username,
                password_hash($password, PASSWORD_ARGON2ID),
                password_hash($recoveryKey, PASSWORD_ARGON2ID),
                $role,
                $city !== '' ? $city : null,
            ]
        );
        return (int)Database::lastId();
    }

    public static function updatePassword(int $id, string $newPassword): void
    {
        Database::run(
            'UPDATE users SET password_hash = ? WHERE id = ?',
            [password_hash($newPassword, PASSWORD_ARGON2ID), $id]
        );
    }

    public static function touchLogin(int $id): void
    {
        Database::run('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$id]);
    }

    public static function generateRecoveryKey(): string
    {
        // 128-bit hex split into 8x4 groups: XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX-XXXX
        return implode('-', str_split(strtoupper(bin2hex(random_bytes(16))), 4));
    }

    public static function verifyRecoveryKey(array $user, string $key): bool
    {
        $normalized = strtoupper(str_replace([' ', '-'], '', $key));
        $formatted  = implode('-', str_split($normalized, 4));
        return password_verify($formatted, $user['recovery_key_hash']);
    }

    // ── TOTP ────────────────────────────────────────────────────────────
    public static function saveTotpSecret(int $id, string $secret): void
    {
        Database::run(
            'UPDATE users SET totp_secret = ?, totp_enabled = 1 WHERE id = ?',
            [$secret, $id]
        );
    }

    public static function disableTotp(int $id): void
    {
        Database::run(
            'UPDATE users SET totp_secret = NULL, totp_enabled = 0 WHERE id = ?',
            [$id]
        );
    }
}
