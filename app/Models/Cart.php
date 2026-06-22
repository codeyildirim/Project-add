<?php
namespace App\Models;

use Core\Session;
use App\Models\Product;

class Cart
{
    private const KEY = 'cart';

    public static function get(): array
    {
        return Session::get(self::KEY, []);
    }

    public static function add(int $packageId, int $qty = 1, string $delivery = ''): void
    {
        $pkg = Product::packageById($packageId);
        if (!$pkg) return;

        $cart = Session::get(self::KEY, []);
        // Use delivery in key so same package with different delivery = separate item
        $deliveryKey = $delivery !== '' ? '_' . md5($delivery) : '';
        $key  = "pkg_{$packageId}{$deliveryKey}";

        if (isset($cart[$key])) {
            $cart[$key]['qty'] += $qty;
        } else {
            $cart[$key] = [
                'package_id'   => $packageId,
                'product_name' => $pkg['name'],
                'slug'         => $pkg['slug'],
                'package_qty'  => $pkg['quantity'],
                'price_usd'    => (float)$pkg['price_usd'],
                'qty'          => $qty,
                'custom'       => false,
                'delivery'     => $delivery,
            ];
        }
        Session::set(self::KEY, $cart);
    }

    /**
     * Add a custom quantity order (not tied to a standard package).
     * Price is calculated via Product::priceForQty().
     */
    public static function addCustomQty(int $productId, int $customQty, string $delivery = ''): bool
    {
        if ($customQty <= 0 || $customQty > 99999) return false;

        $price   = Product::priceForQty($productId, $customQty);
        if ($price === null) return false;

        $product = Product::findById($productId);
        if (!$product) return false;

        $cart = Session::get(self::KEY, []);
        $key  = "custom_{$productId}_{$customQty}";

        $cart[$key] = [
            'package_id'   => null,
            'product_id'   => $productId,
            'product_name' => $product['name'],
            'slug'         => $product['slug'],
            'package_qty'  => $customQty,
            'price_usd'    => $price,
            'qty'          => 1,
            'custom'       => true,
            'delivery'     => $delivery,
        ];
        Session::set(self::KEY, $cart);
        return true;
    }

    public static function remove(int $packageId): void
    {
        $cart = Session::get(self::KEY, []);
        // Remove all keys that start with pkg_{packageId}
        foreach (array_keys($cart) as $k) {
            if (str_starts_with($k, "pkg_{$packageId}")) {
                unset($cart[$k]);
            }
        }
        Session::set(self::KEY, $cart);
    }

    public static function removeByKey(string $key): void
    {
        $cart = Session::get(self::KEY, []);
        unset($cart[$key]);
        Session::set(self::KEY, $cart);
    }

    public static function clear(): void
    {
        Session::remove(self::KEY);
    }

    public static function subtotal(): float
    {
        return array_reduce(
            Session::get(self::KEY, []),
            fn($carry, $item) => $carry + ($item['price_usd'] * $item['qty']),
            0.0
        );
    }

    public static function count(): int
    {
        return array_sum(array_column(Session::get(self::KEY, []), 'qty'));
    }

    public static function isEmpty(): bool
    {
        return empty(Session::get(self::KEY, []));
    }
}
