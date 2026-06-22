<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session};
use Core\Request;
use App\Models\{Cart, PromoCode, Product};

class CartController
{
    public function index(Request $req): void
    {
        $cart = Cart::get();
        $subtotal = Cart::subtotal();
        $promo = Session::get('promo');
        $discount = 0.0;
        $total = $subtotal;

        if ($promo) {
            [$discount, $total] = PromoCode::applyDiscount($promo, $subtotal);
        }

        echo TwigFactory::make()->render('cart.html.twig', [
            'cart'       => $cart,
            'subtotal'   => $subtotal,
            'discount'   => $discount,
            'total'      => $total,
            'promo'      => $promo,
            'cart_count' => Cart::count(),
        ]);
    }

    public function add(Request $req): void
    {
        Security::validateCsrf($req);

        $delivery  = trim($req->post('delivery', ''));
        $customQty = (int)trim($req->post('custom_qty', ''));
        $packageId = $req->postInt('package_id');

        // Önce özel adet kontrolü
        if ($customQty > 0) {
            $pkg = $packageId > 0 ? Product::packageById($packageId) : null;
            $productId = $pkg['product_id'] ?? 0;

            if ($productId <= 0) {
                $productId = $req->postInt('product_id');
            }

            if ($productId > 0) {
                // Delivery validation for custom qty
                $product = Product::findById($productId);
                $deliveryOptions = Product::deliveryOptions($product['delivery_options'] ?? '');
                if (!empty($deliveryOptions) && $delivery === '') {
                    Session::flash('error', 'Lütfen bir teslimat yöntemi seçin.');
                    Security::redirect($_SERVER['HTTP_REFERER'] ?? '/products');
                    return;
                }

                $ok = Cart::addCustomQty($productId, $customQty, $delivery);
                if (!$ok) {
                    Session::flash('error', 'Bu adet için özel fiyat hesaplanamadı. Lütfen standart bir paket seçin.');
                }
                Security::redirect('/cart');
                return;
            }
        }

        // Standart paket ekle
        if ($packageId > 0) {
            // Delivery validation for standard package
            $pkg = Product::packageById($packageId);
            if ($pkg) {
                $product = Product::findById((int)$pkg['product_id']);
                $deliveryOptions = Product::deliveryOptions($product['delivery_options'] ?? '');
                if (!empty($deliveryOptions) && $delivery === '') {
                    Session::flash('error', 'Lütfen bir teslimat yöntemi seçin.');
                    Security::redirect($_SERVER['HTTP_REFERER'] ?? '/products');
                    return;
                }
            }

            $qty = max(1, $req->postInt('qty', 1));
            Cart::add($packageId, $qty, $delivery);
        }

        Security::redirect('/cart');
    }

    public function remove(Request $req): void
    {
        Security::validateCsrf($req);
        Cart::remove($req->postInt('package_id'));
        Security::redirect('/cart');
    }

    public function applyPromo(Request $req): void
    {
        Security::validateCsrf($req);
        $code = $req->post('promo_code', '');
        $promo = PromoCode::findActive($code);

        if (!$promo) {
            Session::flash('error', 'Geçersiz veya süresi dolmuş promosyon kodu.');
        }
        else {
            $subtotal = Cart::subtotal();
            if ((float)$promo['min_order_usd'] > 0 && $subtotal < (float)$promo['min_order_usd']) {
                Session::flash('error', 'Minimum sipariş tutarı $' . number_format((float)$promo['min_order_usd'], 2) . ' olmalıdır.');
            }
            else {
                Session::set('promo', $promo);
                Session::flash('success', 'Promosyon kodu uygulandı!');
            }
        }
        Security::redirect('/cart');
    }

    public function removePromo(Request $req): void
    {
        Security::validateCsrf($req);
        Session::remove('promo');
        Security::redirect('/cart');
    }
}