<?php
namespace App\Models;

use Core\Database;

class FooterLink
{
    /** Aktif linkleri sıra numarasına göre getir */
    public static function active(): array
    {
        return Database::fetchAll(
            'SELECT * FROM footer_links WHERE is_active = 1 ORDER BY sort_order ASC, id ASC'
        );
    }

    /** Tüm linkleri getir (admin için) */
    public static function all(): array
    {
        return Database::fetchAll(
            'SELECT * FROM footer_links ORDER BY sort_order ASC, id ASC'
        );
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM footer_links WHERE id = ?', [$id]);
    }

    public static function create(string $label, string $url, string $icon, int $sortOrder): int
    {
        Database::run(
            'INSERT INTO footer_links (label, url, icon, sort_order) VALUES (?, ?, ?, ?)',
            [$label, $url, $icon, $sortOrder]
        );
        return (int)Database::lastId();
    }

    public static function update(int $id, string $label, string $url, string $icon, int $sortOrder): void
    {
        Database::run(
            'UPDATE footer_links SET label=?, url=?, icon=?, sort_order=? WHERE id=?',
            [$label, $url, $icon, $sortOrder, $id]
        );
    }

    public static function toggle(int $id): void
    {
        Database::run(
            'UPDATE footer_links SET is_active = 1 - is_active WHERE id = ?',
            [$id]
        );
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM footer_links WHERE id = ?', [$id]);
    }
}
