<?php
namespace Core;

class RateLimiter
{
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_SEC  = 900; // 15 min

    public static function check(string $identifier, string $ip): bool
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::LOCKOUT_SEC);
        $count  = Database::fetch(
            'SELECT COUNT(*) as c FROM login_attempts WHERE identifier = ? AND attempted_at > ?',
            [$identifier, $cutoff]
        );
        return ($count['c'] ?? 0) >= self::MAX_ATTEMPTS;
    }

    public static function record(string $identifier, string $ip): void
    {
        Database::run(
            'INSERT INTO login_attempts (identifier, ip_address) VALUES (?, ?)',
            [$identifier, $ip]
        );
    }

    public static function clear(string $identifier): void
    {
        Database::run('DELETE FROM login_attempts WHERE identifier = ?', [$identifier]);
    }

    public static function remainingSeconds(string $identifier): int
    {
        $first = Database::fetch(
            'SELECT attempted_at FROM login_attempts WHERE identifier = ? ORDER BY attempted_at DESC LIMIT 1 OFFSET ' . (self::MAX_ATTEMPTS - 1),
            [$identifier]
        );
        if (!$first) return 0;
        $elapsed = time() - strtotime($first['attempted_at']);
        return max(0, self::LOCKOUT_SEC - $elapsed);
    }
}
