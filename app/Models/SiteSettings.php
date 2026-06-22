<?php
namespace App\Models;

use Core\Database;

/**
 * Anahtar-değer site ayarları.
 * Anasayfa içeriği ve diğer yapılandırılabilir değerler burada saklanır.
 */
class SiteSettings
{
    /** Tüm ayarları key => value array olarak döndürür */
    public static function all(): array
    {
        $rows = Database::fetchAll('SELECT `key`, `value` FROM site_settings');
        $map  = [];
        foreach ($rows as $row) {
            $map[$row['key']] = $row['value'];
        }
        return $map;
    }

    /** Tek bir ayarı döndürür */
    public static function get(string $key, string $default = ''): string
    {
        $row = Database::fetch('SELECT `value` FROM site_settings WHERE `key` = ?', [$key]);
        return $row['value'] ?? $default;
    }

    /** Tek veya birden fazla ayarı kaydeder */
    public static function set(string $key, string $value): void
    {
        Database::run(
            'INSERT INTO site_settings (`key`, `value`) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
            [$key, $value]
        );
    }

    /** Birden fazla ayarı toplu kaydeder ['key' => 'value', ...] */
    public static function setMany(array $data): void
    {
        foreach ($data as $key => $value) {
            self::set($key, (string)$value);
        }
    }
}
