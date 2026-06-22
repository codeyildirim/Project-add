<?php
namespace App\Models;

use Core\Database;

class PromoCode
{
    public static function findActive(string $code): ?array
    {
        return Database::fetch(
            "SELECT * FROM promo_codes
             WHERE code = ?
               AND is_active = 1
               AND (expires_at IS NULL OR expires_at > NOW())
               AND used_count < max_uses",
            [strtoupper(trim($code))]
        );
    }

    /**
     * Apply discount to a USD total. Returns [discount_usd, final_total].
     */
    public static function applyDiscount(array $promo, float $total): array
    {
        if ($promo['type'] === 'percentage') {
            $discount = round($total * ((float)$promo['value'] / 100), 2);
        } else {
            $discount = min((float)$promo['value'], $total);
        }
        return [round($discount, 2), round(max(0, $total - $discount), 2)];
    }

    public static function incrementUsage(int $id): void
    {
        Database::run('UPDATE promo_codes SET used_count = used_count + 1 WHERE id = ?', [$id]);
    }

    // ─── Admin ────────────────────────────────────────────────
    public static function all(): array
    {
        return Database::fetchAll(
            'SELECT * FROM promo_codes ORDER BY id DESC'
        );
    }

    public static function create(array $data): void
    {
        $expiresAt = !empty($data['expires_at']) ? $data['expires_at'] : null;
        Database::run(
            'INSERT INTO promo_codes (code, type, value, min_order_usd, max_uses, expires_at, is_active)
             VALUES (?, ?, ?, ?, ?, ?, 1)',
            [
                strtoupper(trim($data['code'])),
                $data['type'],
                (float)$data['value'],
                (float)($data['min_order_usd'] ?? 0),
                (int)($data['max_uses'] ?? 1),
                $expiresAt,
            ]
        );
    }

    public static function toggle(int $id): void
    {
        Database::run('UPDATE promo_codes SET is_active = NOT is_active WHERE id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM promo_codes WHERE id = ?', [$id]);
    }
}
