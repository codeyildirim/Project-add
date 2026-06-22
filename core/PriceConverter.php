<?php
namespace Core;

/**
 * PriceConverter — fetches live USD/crypto rates from CoinGecko,
 * caches results in exchange_rates table for TTL minutes.
 */
class PriceConverter
{
    private static array $ids = ['BTC' => 'bitcoin', 'XMR' => 'monero'];

    public static function convert(float $usdAmount, string $coin): float
    {
        $rate = self::getRate($coin);
        return round($usdAmount / $rate, 8);
    }

    public static function getRate(string $coin): float
    {
        $ttl = (int)($_ENV['COINGECKO_CACHE_TTL'] ?? 300);
        $row = Database::fetch('SELECT usd_price, fetched_at FROM exchange_rates WHERE coin = ?', [$coin]);

        if ($row && (time() - strtotime($row['fetched_at'])) < $ttl) {
            return (float)$row['usd_price'];
        }

        // Fetch from CoinGecko
        $id  = self::$ids[$coin] ?? strtolower($coin);
        $url = "https://api.coingecko.com/api/v3/simple/price?ids={$id}&vs_currencies=usd";

        $ctx  = stream_context_create(['http' => ['timeout' => 5, 'header' => "User-Agent: SecureShop/1.0\r\n"]]);
        $json = @file_get_contents($url, false, $ctx);

        if ($json) {
            $data  = json_decode($json, true);
            $price = (float)($data[$id]['usd'] ?? 0);
            if ($price > 0) {
                Database::run(
                    'INSERT INTO exchange_rates (coin, usd_price) VALUES (?, ?) ON DUPLICATE KEY UPDATE usd_price=?, fetched_at=NOW()',
                    [$coin, $price, $price]
                );
                return $price;
            }
        }

        // Fallback to cached value
        if ($row) return (float)$row['usd_price'];

        // Hard fallback
        return match($coin) { 'BTC' => 88000.0, 'XMR' => 180.0, default => 1.0 };
    }
}
