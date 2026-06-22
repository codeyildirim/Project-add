<?php
namespace App\Models;

use Core\Database;

class Page
{
    // ─── Public ───────────────────────────────────────────────
    public static function findBySlug(string $slug): ?array
    {
        return Database::fetch(
            'SELECT * FROM pages WHERE slug = ? AND is_active = 1',
            [$slug]
        );
    }

    /** Pages shown in navbar, ordered by sort_order */
    public static function navPages(): array
    {
        return Database::fetchAll(
            'SELECT id, slug, title FROM pages WHERE is_active = 1 AND show_in_nav = 1 ORDER BY sort_order ASC, id ASC'
        );
    }

    // ─── Admin ────────────────────────────────────────────────
    public static function allAdmin(): array
    {
        return Database::fetchAll(
            'SELECT * FROM pages ORDER BY sort_order ASC, id DESC'
        );
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM pages WHERE id = ?', [$id]);
    }

    public static function slugExists(string $slug, int $excludeId = 0): bool
    {
        $row = Database::fetch(
            'SELECT id FROM pages WHERE slug = ? AND id != ?',
            [$slug, $excludeId]
        );
        return (bool)$row;
    }

    public static function create(array $data): int
    {
        Database::run(
            'INSERT INTO pages (slug, title, content, meta_desc, show_in_nav, sort_order)
             VALUES (?, ?, ?, ?, ?, ?)',
            [
                $data['slug'],
                $data['title'],
                $data['content']     ?? '',
                $data['meta_desc']   ?? '',
                (int)($data['show_in_nav'] ?? 0),
                (int)($data['sort_order']  ?? 0),
            ]
        );
        return (int)Database::lastId();
    }

    public static function update(int $id, array $data): void
    {
        Database::run(
            'UPDATE pages SET slug=?, title=?, content=?, meta_desc=?, show_in_nav=?, sort_order=? WHERE id=?',
            [
                $data['slug'],
                $data['title'],
                $data['content']     ?? '',
                $data['meta_desc']   ?? '',
                (int)($data['show_in_nav'] ?? 0),
                (int)($data['sort_order']  ?? 0),
                $id,
            ]
        );
    }

    public static function toggle(int $id): void
    {
        Database::run('UPDATE pages SET is_active = NOT is_active WHERE id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM pages WHERE id = ?', [$id]);
    }
}
