<?php
namespace App\Models;

use Core\Database;

class PwaSubscription
{
    public static function save(?int $userId, string $endpoint, string $p256dh, string $auth): void
    {
        // Upsert: endpoint varsa güncelle, yoksa ekle
        Database::run(
            'INSERT INTO pwa_subscriptions (user_id, endpoint, p256dh, auth)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), p256dh=VALUES(p256dh), auth=VALUES(auth)',
            [$userId, $endpoint, $p256dh, $auth]
        );
    }

    public static function all(): array
    {
        return Database::fetchAll('SELECT * FROM pwa_subscriptions ORDER BY id DESC');
    }

    public static function count(): int
    {
        $row = Database::fetch('SELECT COUNT(*) AS cnt FROM pwa_subscriptions');
        return (int)($row['cnt'] ?? 0);
    }

    public static function delete(string $endpoint): void
    {
        Database::run('DELETE FROM pwa_subscriptions WHERE endpoint = ?', [$endpoint]);
    }
}
