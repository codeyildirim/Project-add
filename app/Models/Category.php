<?php
namespace App\Models;

use Core\Database;

class Category
{
    // ─── Storefront ───────────────────────────────────────────
    public static function all(): array
    {
        return Database::fetchAll(
            'SELECT * FROM categories WHERE is_active = 1 ORDER BY sort_order ASC, name ASC'
        );
    }

    public static function findBySlug(string $slug): ?array
    {
        return Database::fetch(
            'SELECT * FROM categories WHERE slug = ? AND is_active = 1',
            [$slug]
        );
    }

    // ─── Admin ────────────────────────────────────────────────
    public static function allAdmin(): array
    {
        return Database::fetchAll(
            'SELECT c.*, COUNT(p.id) AS product_count
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id
             GROUP BY c.id
             ORDER BY c.sort_order ASC, c.name ASC'
        );
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM categories WHERE id = ?', [$id]);
    }

    public static function slugExists(string $slug, int $excludeId = 0): bool
    {
        return (bool)Database::fetch(
            'SELECT id FROM categories WHERE slug = ? AND id != ?',
            [$slug, $excludeId]
        );
    }

    public static function create(array $data): int
    {
        Database::run(
            'INSERT INTO categories (name, slug, description, sort_order) VALUES (?, ?, ?, ?)',
            [
                $data['name'],
                $data['slug'],
                $data['description'] ?? '',
                (int)($data['sort_order'] ?? 0),
            ]
        );
        return (int)Database::lastId();
    }

    public static function update(int $id, array $data): void
    {
        Database::run(
            'UPDATE categories SET name=?, slug=?, description=?, sort_order=? WHERE id=?',
            [
                $data['name'],
                $data['slug'],
                $data['description'] ?? '',
                (int)($data['sort_order'] ?? 0),
                $id,
            ]
        );
    }

    public static function toggle(int $id): void
    {
        Database::run('UPDATE categories SET is_active = NOT is_active WHERE id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM categories WHERE id = ?', [$id]);
    }
}
