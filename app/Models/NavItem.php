<?php
namespace App\Models;

use Core\Database;

class NavItem
{
    // ─── Public ───────────────────────────────────────────────
    /**
     * Returns the full menu tree for rendering:
     * [ { label, url, target, children: [...] }, ... ]
     */
    public static function menuTree(): array
    {
        // Fetch top-level items
        $tops = Database::fetchAll(
            "SELECT n.*, p.slug as page_slug
             FROM nav_items n
             LEFT JOIN pages p ON p.id = n.page_id AND p.is_active = 1
             WHERE n.parent_id IS NULL AND n.is_active = 1
             ORDER BY n.sort_order ASC, n.id ASC"
        );

        $tree = [];
        foreach ($tops as $item) {
            $item['url']      = self::resolveUrl($item);
            $item['children'] = self::childrenOf((int)$item['id']);
            $tree[]           = $item;
        }
        return $tree;
    }

    private static function childrenOf(int $parentId): array
    {
        $rows = Database::fetchAll(
            "SELECT n.*, p.slug as page_slug
             FROM nav_items n
             LEFT JOIN pages p ON p.id = n.page_id AND p.is_active = 1
             WHERE n.parent_id = ? AND n.is_active = 1
             ORDER BY n.sort_order ASC, n.id ASC",
            [$parentId]
        );
        $children = [];
        foreach ($rows as $row) {
            $row['url'] = self::resolveUrl($row);
            $children[] = $row;
        }
        return $children;
    }

    private static function resolveUrl(array $item): string
    {
        if (!empty($item['page_slug'])) {
            return '/p/' . $item['page_slug'];
        }
        return $item['url'] ?? '#';
    }

    /**
     * Sanitize a nav item URL — blocks javascript: and other dangerous schemes.
     * Only relative paths (/...) and http(s) absolute URLs are allowed.
     */
    private static function sanitizeUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') return null;
        $url = trim($url);

        // Block javascript: and any other non-http(s) scheme
        if (preg_match('/^javascript:/i', $url)) return '#';
        if (str_starts_with($url, '/') || preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }
        return '#'; // Unknown scheme → neutral fallback
    }

    /** Next sort_order value for a given parent level (auto-increment helper). */
    public static function nextSortOrder(?int $parentId = null): int
    {
        if ($parentId === null) {
            $row = Database::fetch(
                'SELECT MAX(sort_order) AS m FROM nav_items WHERE parent_id IS NULL'
            );
        } else {
            $row = Database::fetch(
                'SELECT MAX(sort_order) AS m FROM nav_items WHERE parent_id = ?',
                [$parentId]
            );
        }
        return (int)($row['m'] ?? -1) + 1;
    }

    // ─── Admin ────────────────────────────────────────────────
    /** All items with parent label and resolved URL, flat. */
    public static function allAdmin(): array
    {
        return Database::fetchAll(
            "SELECT n.*,
                    parent.label AS parent_label,
                    p.slug       AS page_slug,
                    p.title      AS page_title
             FROM nav_items n
             LEFT JOIN nav_items parent ON parent.id = n.parent_id
             LEFT JOIN pages     p      ON p.id = n.page_id
             ORDER BY COALESCE(n.parent_id, n.id), n.sort_order ASC, n.id ASC"
        );
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch(
            "SELECT n.*, p.slug as page_slug FROM nav_items n
             LEFT JOIN pages p ON p.id = n.page_id
             WHERE n.id = ?",
            [$id]
        );
    }

    /** Top-level items only — used to populate parent dropdown. */
    public static function availableParents(int $excludeId = 0): array
    {
        return Database::fetchAll(
            "SELECT id, label FROM nav_items
             WHERE parent_id IS NULL AND is_active = 1 AND id != ?
             ORDER BY sort_order ASC, id ASC",
            [$excludeId]
        );
    }

    public static function create(array $data): int
    {
        Database::run(
            "INSERT INTO nav_items (label, url, page_id, parent_id, sort_order, target)
             VALUES (?, ?, ?, ?, ?, ?)",
            [
                $data['label'],
                self::sanitizeUrl($data['url'] ?? null),
                $data['page_id']    ?: null,
                $data['parent_id']  ?: null,
                (int)($data['sort_order'] ?? 0),
                in_array($data['target'] ?? '', ['_self','_blank']) ? $data['target'] : '_self',
            ]
        );
        return (int)Database::lastId();
    }

    public static function update(int $id, array $data): void
    {
        Database::run(
            "UPDATE nav_items SET label=?, url=?, page_id=?, parent_id=?, sort_order=?, target=? WHERE id=?",
            [
                $data['label'],
                self::sanitizeUrl($data['url'] ?? null),
                $data['page_id']    ?: null,
                $data['parent_id']  ?: null,
                (int)($data['sort_order'] ?? 0),
                in_array($data['target'] ?? '', ['_self','_blank']) ? $data['target'] : '_self',
                $id,
            ]
        );
    }

    public static function toggle(int $id): void
    {
        Database::run('UPDATE nav_items SET is_active = NOT is_active WHERE id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        Database::run('DELETE FROM nav_items WHERE id = ?', [$id]);
    }
}
