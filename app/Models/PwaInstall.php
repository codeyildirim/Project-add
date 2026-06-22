<?php
namespace App\Models;

use Core\Database;

class PwaInstall
{
    public static function create(?int $userId, string $ip, string $ua): void
    {
        Database::run(
            'INSERT INTO pwa_installs (user_id, ip, ua) VALUES (?, ?, ?)',
            [$userId, $ip, substr($ua, 0, 512)]
        );
    }

    public static function count(): int
    {
        $row = Database::fetch('SELECT COUNT(*) AS cnt FROM pwa_installs');
        return (int)($row['cnt'] ?? 0);
    }
}
