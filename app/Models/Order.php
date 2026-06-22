<?php
namespace App\Models;

use Core\Database;
use Core\PgpEncryptor;
use Core\PriceConverter;
use Core\PaymentGateway;
use Core\SecureOrderFormatter;

class Order
{
    public static function create(array $data): array
    {
        $token = bin2hex(random_bytes(32));
        $currency = $data['currency'];
        $rate = PriceConverter::getRate($currency);
        $coinAmt = PriceConverter::convert($data['total_usd'], $currency);

        // Format + PGP-encrypt sensitive customer data
        $payload = SecureOrderFormatter::generateSecureOrderNote([
            'delivery_type' => $data['delivery_type'] ?? 'cargo',
            'first_name'    => $data['first_name'] ?? '',
            'last_name'     => $data['last_name'] ?? '',
            'phone'         => $data['phone'] ?? '',
            'address'       => $data['address'] ?? '',
            'courier_city'  => $data['courier_city'] ?? '',
            'currency'      => $currency,
            'amount_usd'    => $data['total_usd'],
            'amount_coin'   => $coinAmt,
            'rate'          => $rate,
        ]);
        $encrypted = PgpEncryptor::encrypt($payload);

        // Demo payment invoice
        $invoice = PaymentGateway::createInvoice($coinAmt, $currency, 0);

        Database::run(
            'INSERT INTO orders
                (user_id, session_order_token, encrypted_customer_data,
                 promo_code_id, discount_usd, subtotal_usd, total_usd,
                 payment_currency, payment_address, amount_coin, rate_at_purchase,
                 delivery_type, courier_city)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            $data['user_id'] ?? null,
            $token,
            $encrypted,
            $data['promo_id'] ?? null,
            $data['discount_usd'] ?? 0,
            $data['subtotal_usd'],
            $data['total_usd'],
            $currency,
            $invoice['address'],
            $coinAmt,
            $rate,
            $data['delivery_type'] ?? 'cargo',
            $data['courier_city'] ?? null,
        ]
        );
        $orderId = (int)Database::lastId();

        // Save order items
        foreach ($data['items'] as $item) {
            Database::run(
                'INSERT INTO order_items (order_id, product_package_id, product_name, package_quantity, qty, unit_price_usd)
                 VALUES (?,?,?,?,?,?)',
            [$orderId, $item['package_id'], $item['name'], $item['package_qty'], $item['qty'], $item['price_usd']]
            );
        }

        // Increment promo usage
        if (!empty($data['promo_id'])) {
            PromoCode::incrementUsage((int)$data['promo_id']);
        }

        return [
            'token'       => $token,
            'id'          => $orderId,
            'address'     => $invoice['address'],
            'amount_coin' => $coinAmt,
            'currency'    => $currency,
            'delivery_type' => $data['delivery_type'] ?? 'cargo',
            'demo'        => true,
        ];
    }

    public static function findByToken(string $token): ?array
    {
        return Database::fetch('SELECT * FROM orders WHERE session_order_token = ?', [$token]);
    }

    public static function findById(int $id): ?array
    {
        return Database::fetch('SELECT * FROM orders WHERE id = ?', [$id]);
    }

    public static function itemsFor(int $orderId): array
    {
        return Database::fetchAll('SELECT * FROM order_items WHERE order_id = ?', [$orderId]);
    }

    public static function findByUserId(int $userId): array
    {
        return Database::fetchAll(
            'SELECT o.*, COUNT(oi.id) as item_count
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.id
             WHERE o.user_id = ?
             GROUP BY o.id
             ORDER BY o.created_at DESC',
        [$userId]
        );
    }

    public static function all(int $limit = 50): array
    {
        return Database::fetchAll(
            'SELECT o.*, COUNT(oi.id) as item_count, u.username
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.id
             LEFT JOIN users u ON u.id = o.user_id
             GROUP BY o.id
             ORDER BY o.created_at DESC LIMIT ?',
        [$limit]
        );
    }

    /** Filtered + paginated order list for admin. */
    public static function allFiltered(string $payStatus, string $fulfillStatus, string $q, int $page, int $perPage = 30): array
    {
        [$where, $params] = self::buildFilters($payStatus, $fulfillStatus, $q);
        $offset = ($page - 1) * $perPage;
        $params[] = $perPage;
        $params[] = $offset;
        return Database::fetchAll(
            'SELECT o.*, COUNT(oi.id) as item_count, u.username
             FROM orders o
             LEFT JOIN order_items oi ON oi.order_id = o.id
             LEFT JOIN users u ON u.id = o.user_id
             ' . ($where ? 'WHERE ' . $where : '') . '
             GROUP BY o.id
             ORDER BY o.created_at DESC
             LIMIT ? OFFSET ?',
            $params
        );
    }

    public static function countFiltered(string $payStatus, string $fulfillStatus, string $q): int
    {
        [$where, $params] = self::buildFilters($payStatus, $fulfillStatus, $q);
        $row = Database::fetch(
            'SELECT COUNT(*) as c FROM orders o ' . ($where ? 'WHERE ' . $where : ''),
            $params
        );
        return (int)($row['c'] ?? 0);
    }

    private static function buildFilters(string $payStatus, string $fulfillStatus, string $q): array
    {
        $where = [];
        $params = [];
        $validPay = ['pending', 'paid', 'expired', 'failed'];
        $validFulfill = ['unfulfilled', 'processing', 'shipped', 'delivered'];
        if (in_array($payStatus, $validPay, true)) {
            $where[] = 'o.payment_status = ?';
            $params[] = $payStatus;
        }
        if (in_array($fulfillStatus, $validFulfill, true)) {
            $where[] = 'o.fulfillment_status = ?';
            $params[] = $fulfillStatus;
        }
        if ($q !== '') {
            $where[] = '(o.id = ? OR o.session_order_token LIKE ?)';
            $params[] = is_numeric($q) ? (int)$q : 0;
            $params[] = '%' . $q . '%';
        }
        return [implode(' AND ', $where), $params];
    }

    public static function markPaid(int $id): void
    {
        Database::run(
            "UPDATE orders SET payment_status = 'paid', paid_at = NOW() WHERE id = ?",
        [$id]
        );
    }

    public static function cancel(int $id): void
    {
        Database::run(
            "UPDATE orders SET payment_status = 'failed' WHERE id = ? AND payment_status = 'pending'",
        [$id]
        );
    }

    public static function updateStatus(int $id, string $payStatus, string $fulfillStatus): void
    {
        $validPay = ['pending', 'paid', 'expired', 'failed'];
        $validFulfill = ['unfulfilled', 'processing', 'shipped', 'delivered'];
        if (!in_array($payStatus, $validPay, true) || !in_array($fulfillStatus, $validFulfill, true))
            return;

        Database::run(
            "UPDATE orders SET
                payment_status     = ?,
                fulfillment_status = ?,
                paid_at       = CASE WHEN ? = 'paid'      AND paid_at IS NULL THEN NOW() ELSE paid_at END,
                shipped_at    = CASE WHEN ? = 'shipped'   AND shipped_at IS NULL THEN NOW() ELSE shipped_at END,
                delivered_at  = CASE WHEN ? = 'delivered' AND delivered_at IS NULL THEN NOW() ELSE delivered_at END
             WHERE id = ?",
        [$payStatus, $fulfillStatus, $payStatus, $fulfillStatus, $fulfillStatus, $id]
        );
    }

    public static function setAdminNote(int $id, string $note): void
    {
        Database::run('UPDATE orders SET admin_note = ? WHERE id = ?', [trim($note), $id]);
    }

    // ─── Dashboard Stats ─────────────────────────────────────────────────────

    public static function statsToday(): array
    {
        return Database::fetch(
            "SELECT COUNT(*) as count, COALESCE(SUM(total_usd),0) as revenue
             FROM orders WHERE DATE(created_at) = CURDATE()"
        ) ?? ['count' => 0, 'revenue' => 0];
    }

    public static function statsThisMonth(): array
    {
        return Database::fetch(
            "SELECT COUNT(*) as count, COALESCE(SUM(total_usd),0) as revenue
             FROM orders WHERE YEAR(created_at)=YEAR(CURDATE()) AND MONTH(created_at)=MONTH(CURDATE())"
        ) ?? ['count' => 0, 'revenue' => 0];
    }

    public static function statsTotalRevenue(): string
    {
        $row = Database::fetch("SELECT COALESCE(SUM(total_usd),0) as r FROM orders WHERE payment_status='paid'");
        return number_format((float)($row['r'] ?? 0), 2);
    }

    /** Returns daily order count + revenue for the last N days (newest first). */
    public static function dailyStats(int $days = 7): array
    {
        return Database::fetchAll(
            "SELECT DATE(created_at) as day,
                    COUNT(*) as order_count,
                    COALESCE(SUM(total_usd),0) as revenue
             FROM orders
             WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
             GROUP BY DATE(created_at)
             ORDER BY day DESC",
        [$days]
        );
    }

    /** Top N selling packages by qty in paid orders. */
    public static function topProducts(int $limit = 5): array
    {
        return Database::fetchAll(
            'SELECT oi.product_name,
                    SUM(oi.qty) as total_qty,
                    SUM(oi.qty * oi.unit_price_usd) as total_revenue
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             WHERE o.payment_status = ?
             GROUP BY oi.product_name
             ORDER BY total_qty DESC
             LIMIT ?',
        ['paid', $limit]
        );
    }

    // ─── CSV Export ───────────────────────────────────────────────────────────

    /** Stream orders as CSV rows. Returns array of rows (header first). */
    public static function exportRows(string $payStatus = '', string $fulfillStatus = '', string $q = ''): \Generator
    {
        [$where, $params] = self::buildFilters($payStatus, $fulfillStatus, $q);
        $rows = Database::fetchAll(
            'SELECT o.id, o.session_order_token, o.total_usd, o.payment_currency,
                    o.amount_coin, o.payment_status, o.fulfillment_status,
                    o.delivery_type, o.courier_city,
                    o.admin_note, o.created_at, o.paid_at, u.username
             FROM orders o
             LEFT JOIN users u ON u.id = o.user_id
             ' . ($where ? 'WHERE ' . $where : '') . '
             ORDER BY o.created_at DESC',
            $params
        );
        yield ['ID', 'Token', 'Kullanıcı', 'Tutar USD', 'Kripto Para', 'Kripto Miktar', 'Ödeme Durumu', 'Kargo Durumu', 'Teslimat Tipi', 'Kurye Şehir', 'Admin Notu', 'Tarih', 'Ödeme Tarihi'];
        foreach ($rows as $r) {
            yield [
                $r['id'], $r['session_order_token'], $r['username'] ?? 'Misafir',
                $r['total_usd'], $r['payment_currency'], $r['amount_coin'],
                $r['payment_status'], $r['fulfillment_status'],
                $r['delivery_type'] ?? 'cargo', $r['courier_city'] ?? '',
                str_replace(["\r", "\n"], ' ', $r['admin_note'] ?? ''),
                $r['created_at'], $r['paid_at'] ?? '',
            ];
        }
    }
}