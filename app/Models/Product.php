<?php
namespace App\Models;

use Core\Database;

class Product
{
    // ─── Storefront ───────────────────────────────────────────
    public static function all(): array
    {
        return Database::fetchAll(
            'SELECT p.*, MIN(pp.price_usd) as min_price,
                    c.name as category_name, c.slug as category_slug,
                    (
                        SELECT pi.filename FROM product_images pi
                        WHERE pi.product_id = p.id AND pi.media_type = \'image\'
                        ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1
                    ) as cover_image
             FROM products p
             LEFT JOIN product_packages pp ON pp.product_id = p.id AND pp.is_active = 1
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.is_active = 1
             GROUP BY p.id
             ORDER BY p.id ASC'
        );
    }

    /**
     * Search/filter products for storefront.
     * @param string $q         — search term (name/description LIKE)
     * @param int    $catId     — 0 = all categories
     */
    public static function search(string $q = '', int $catId = 0): array
    {
        $where = ['p.is_active = 1'];
        $params = [];

        if ($q !== '') {
            $where[] = '(p.name LIKE ? OR p.description LIKE ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        if ($catId > 0) {
            $where[] = 'p.category_id = ?';
            $params[] = $catId;
        }

        $sql = 'SELECT p.*, MIN(pp.price_usd) as min_price,
                       c.name as category_name, c.slug as category_slug,
                       (
                           SELECT pi.filename FROM product_images pi
                           WHERE pi.product_id = p.id AND pi.media_type = \'image\'
                           ORDER BY pi.sort_order ASC, pi.id ASC LIMIT 1
                       ) as cover_image
                FROM products p
                LEFT JOIN product_packages pp ON pp.product_id = p.id AND pp.is_active = 1
                LEFT JOIN categories c ON c.id = p.category_id
                WHERE ' . implode(' AND ', $where) . '
                GROUP BY p.id
                ORDER BY p.id ASC';

        return Database::fetchAll($sql, $params);
    }

    public static function findBySlug(string $slug): ?array
    {
        return Database::fetch('SELECT * FROM products WHERE slug = ? AND is_active = 1', [$slug]);
    }

    /**
     * Parse delivery_options TEXT column into a clean array.
     * Returns [] if no options defined (no delivery selection required).
     */
    public static function deliveryOptions(string $deliveryText): array
    {
        if (trim($deliveryText) === '') return [];
        $lines = explode("\n", str_replace("\r\n", "\n", $deliveryText));
        $out   = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '' && !in_array($line, $out, true)) {
                $out[] = $line;
            }
        }
        return $out;
    }

    public static function packages(int $productId): array
    {
        return Database::fetchAll(
            'SELECT * FROM product_packages WHERE product_id = ? AND is_active = 1 ORDER BY quantity ASC',
            [$productId]
        );
    }

    public static function packageById(int $packageId): ?array
    {
        return Database::fetch(
            'SELECT pp.*, p.name, p.slug FROM product_packages pp
             JOIN products p ON p.id = pp.product_id
             WHERE pp.id = ? AND pp.is_active = 1 AND p.is_active = 1',
            [$packageId]
        );
    }

    // ─── Admin ────────────────────────────────────────────────
    public static function allAdmin(): array
    {
        return Database::fetchAll(
            'SELECT p.*,
                    COUNT(DISTINCT pp.id) as package_count,
                    MIN(pp.price_usd) as min_price,
                    c.name as category_name,
                    COALESCE(SUM(oi.qty),0) as total_sold,
                    COALESCE(SUM(oi.qty * oi.unit_price_usd),0) as total_revenue
             FROM products p
             LEFT JOIN product_packages pp ON pp.product_id = p.id AND pp.is_active = 1
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN order_items oi ON oi.product_package_id = pp.id
             GROUP BY p.id
             ORDER BY p.created_at DESC'
        );
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM products WHERE id = ?', [$id]);
    }

    public static function create(string $name, string $slug, string $description, ?int $categoryId = null, string $deliveryOptions = ''): int
    {
        Database::run(
            'INSERT INTO products (name, slug, description, category_id, delivery_options) VALUES (?, ?, ?, ?, ?)',
            [$name, $slug, $description, $categoryId, $deliveryOptions !== '' ? $deliveryOptions : null]
        );
        return (int)Database::lastId();
    }

    public static function update(int $id, string $name, string $slug, string $description, ?int $categoryId = null, string $deliveryOptions = ''): void
    {
        Database::run(
            'UPDATE products SET name = ?, slug = ?, description = ?, category_id = ?, delivery_options = ? WHERE id = ?',
            [$name, $slug, $description, $categoryId, $deliveryOptions !== '' ? $deliveryOptions : null, $id]
        );
    }

    public static function toggle(int $id): void
    {
        Database::run(
            'UPDATE products SET is_active = NOT is_active WHERE id = ?',
            [$id]
        );
    }

    /**
     * Fully delete a product + all its images and packages.
     * Returns list of image filenames so the caller can unlink physical files.
     */
    public static function delete(int $id): array
    {
        $images = Database::fetchAll(
            'SELECT filename FROM product_images WHERE product_id = ?',
            [$id]
        );
        Database::run('DELETE FROM product_images WHERE product_id = ?', [$id]);
        Database::run('DELETE FROM product_packages WHERE product_id = ?', [$id]);
        Database::run('DELETE FROM products WHERE id = ?', [$id]);
        return array_column($images, 'filename');
    }

    public static function slugExists(string $slug, int $excludeId = 0): bool
    {
        $row = Database::fetch(
            'SELECT id FROM products WHERE slug = ? AND id != ?',
            [$slug, $excludeId]
        );
        return (bool)$row;
    }

    /** Replace all packages for a product.
     * $packages = [[qty, price_usd, allow_custom_qty], ...]
     */
    public static function upsertPackages(int $productId, array $packages): void
    {
        Database::run('DELETE FROM product_packages WHERE product_id = ?', [$productId]);
        foreach ($packages as $pkg) {
            $qty        = (int)($pkg['qty'] ?? 0);
            $price      = (float)($pkg['price'] ?? 0);
            $customQty  = (int)($pkg['allow_custom_qty'] ?? 0) ? 1 : 0;
            if ($qty > 0 && $price > 0) {
                Database::run(
                    'INSERT INTO product_packages (product_id, quantity, price_usd, allow_custom_qty) VALUES (?, ?, ?, ?)',
                    [$productId, $qty, $price, $customQty]
                );
            }
        }
    }

    /**
     * Calculate price for a custom quantity.
     * Uses the highest tier whose quantity <= $qty to compute a per-unit rate.
     * Returns null if no suitable tier exists.
     */
    public static function priceForQty(int $productId, int $qty): ?float
    {
        if ($qty <= 0) return null;
        // Find best tier: largest standard quantity that is <= requested qty
        $tier = Database::fetch(
            'SELECT quantity, price_usd FROM product_packages
             WHERE product_id = ? AND is_active = 1 AND allow_custom_qty = 1
               AND quantity <= ?
             ORDER BY quantity DESC LIMIT 1',
            [$productId, $qty]
        );
        if (!$tier) {
            // Fall back to cheapest tier (smallest quantity)
            $tier = Database::fetch(
                'SELECT quantity, price_usd FROM product_packages
                 WHERE product_id = ? AND is_active = 1 AND allow_custom_qty = 1
                 ORDER BY quantity ASC LIMIT 1',
                [$productId]
            );
        }
        if (!$tier) return null;
        $unitPrice = $tier['price_usd'] / $tier['quantity'];
        return round($unitPrice * $qty, 2);
    }

    public static function allPackagesAdmin(int $productId): array
    {
        return Database::fetchAll(
            'SELECT * FROM product_packages WHERE product_id = ? ORDER BY quantity ASC',
            [$productId]
        );
    }

    // ─── Media (Images + Videos) ───────────────────────────────
    public static function images(int $productId): array
    {
        return Database::fetchAll(
            'SELECT * FROM product_images WHERE product_id = ? ORDER BY sort_order ASC, id ASC',
            [$productId]
        );
    }

    /** @deprecated Use addMedia() */
    public static function addImage(int $productId, string $filename, int $sortOrder = 0): void
    {
        self::addMedia($productId, $filename, 'image', $sortOrder);
    }

    public static function addMedia(int $productId, string $filename, string $mediaType = 'image', int $sortOrder = 0): void
    {
        Database::run(
            'INSERT INTO product_images (product_id, filename, media_type, sort_order) VALUES (?, ?, ?, ?)',
            [$productId, $filename, $mediaType, $sortOrder]
        );
    }

    public static function deleteImage(int $imageId, int $productId): ?string
    {
        $img = Database::fetch(
            'SELECT * FROM product_images WHERE id = ? AND product_id = ?',
            [$imageId, $productId]
        );
        if ($img) {
            Database::run('DELETE FROM product_images WHERE id = ?', [$imageId]);
        }
        return $img['filename'] ?? null;
    }

    public static function imageById(int $imageId): ?array
    {
        return Database::fetch('SELECT * FROM product_images WHERE id = ?', [$imageId]);
    }
}