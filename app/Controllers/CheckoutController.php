<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session};
use Core\Request;
use App\Models\{Cart, Order, PromoCode, SiteSettings};

class CheckoutController
{
    private const VALID_CURRENCIES = ['BTC', 'ETH', 'USDT', 'TRX', 'XMR'];

    public function index(Request $req): void
    {
        if (Cart::isEmpty())
            Security::redirect('/cart');

        $subtotal = Cart::subtotal();
        $promo = Session::get('promo');
        $discount = 0.0;
        $total = $subtotal;
        if ($promo)
            [$discount, $total] = PromoCode::applyDiscount($promo, $subtotal);

        // Kurye şehirleri
        $citiesRaw = SiteSettings::get('courier_cities', 'İstanbul,Ankara,İzmir');
        $cities = array_filter(array_map('trim', explode(',', $citiesRaw)));

        // Simplex bilgisi
        $simplexUsername = SiteSettings::get('simplex_username', '');
        $simplexInfo     = SiteSettings::get('simplex_info', '');

        // Derive courier/cargo presence from cart
        // Rule: delivery === 'Kargo' → cargo; anything else (city name etc.) → courier
        $hasCourier = false;
        $hasCargo   = false;
        foreach (Cart::get() as $item) {
            $d = trim($item['delivery'] ?? '');
            if ($d !== '') {
                if (strtolower($d) === 'kargo') {
                    $hasCargo = true;
                } else {
                    $hasCourier = true;
                }
            }
        }

        echo TwigFactory::make()->render('checkout.html.twig', [
            'cart'            => Cart::get(),
            'subtotal'        => $subtotal,
            'discount'        => $discount,
            'total'           => $total,
            'promo'           => $promo,
            'cart_count'      => Cart::count(),
            'courier_cities'  => array_values($cities),
            'simplex_username'=> $simplexUsername,
            'simplex_info'    => $simplexInfo,
            'has_courier'     => $hasCourier,
            'has_cargo'       => $hasCargo,
            'pgp_ready'       => \Core\PgpEncryptor::isReady(),
        ]);
    }

    public function process(Request $req): void
    {
        Security::validateCsrf($req);
        if (Cart::isEmpty())
            Security::redirect('/cart');

        $errors = $this->validate($req);

        // PGP check: block cargo orders without valid PGP key
        if (empty($errors)) {
            $hasCargo = false;
            foreach (Cart::get() as $item) {
                $d = trim($item['delivery'] ?? '');
                if ($d !== '' && strtolower($d) === 'kargo') {
                    $hasCargo = true;
                    break;
                }
            }
            if ($hasCargo && !\Core\PgpEncryptor::isReady()) {
                Session::flash('error', '🔐 Kargo siparişleri için PGP şifreleme yapılandırılmamış. Lütfen yönetici ile iletişime geçin.');
                Security::redirect('/checkout');
            }
        }

        if ($errors) {
            Session::flash('error', implode(' ', $errors));
            Security::redirect('/checkout');
        }

        $subtotal = Cart::subtotal();
        $promo = Session::get('promo');
        $discount = 0.0;
        $total = $subtotal;
        if ($promo)
            [$discount, $total] = PromoCode::applyDiscount($promo, $subtotal);

        // Rule: delivery === 'Kargo' → cargo; anything else → courier
        $deliveryType = 'cargo';
        $courierCity  = '';
        foreach (Cart::get() as $item) {
            $d = trim($item['delivery'] ?? '');
            if ($d !== '' && strtolower($d) !== 'kargo') {
                $deliveryType = 'courier';
                $courierCity  = $d;   // city name as-is (e.g. "İstanbul", "Ankara")
                break;
            }
        }

        $items = [];
        foreach (Cart::get() as $item) {
            $items[] = [
                'package_id'  => $item['package_id'],
                'name'        => $item['product_name'],
                'package_qty' => $item['package_qty'],
                'qty'         => $item['qty'],
                'price_usd'   => $item['price_usd'],
                'delivery'    => $item['delivery'] ?? '',
            ];
        }

        $result = Order::create([
            'user_id'       => Session::getAuthUser()['id'] ?? null,
            'delivery_type' => $deliveryType,
            'first_name'    => $req->post('first_name', ''),
            'last_name'     => $req->post('last_name', ''),
            'phone'         => $req->post('phone', ''),
            'address'       => $req->post('address', ''),
            'courier_city'  => $courierCity !== '' ? $courierCity : $req->post('courier_city', ''),
            'currency'      => $req->post('currency'),
            'subtotal_usd'  => $subtotal,
            'discount_usd'  => $discount,
            'total_usd'     => $total,
            'promo_id'      => $promo['id'] ?? null,
            'items'         => $items,
        ]);

        Cart::clear();
        Session::remove('promo');
        Security::redirect('/order/confirm/' . $result['token']);
    }

    private function validate(Request $req): array
    {
        $errors = [];

        // Rule: delivery === 'Kargo' → validate address; anything else → no address needed
        $deliveryType = 'cargo';
        foreach (Cart::get() as $item) {
            $d = trim($item['delivery'] ?? '');
            if ($d !== '' && strtolower($d) !== 'kargo') {
                $deliveryType = 'courier';
                break;
            }
        }

        if ($deliveryType === 'cargo') {
            if (strlen(trim($req->post('first_name', ''))) < 2)
                $errors[] = 'Ad gereklidir.';
            if (strlen(trim($req->post('last_name', ''))) < 2)
                $errors[] = 'Soyad gereklidir.';
            if (strlen(trim($req->post('address', ''))) < 5)
                $errors[] = 'Adres gereklidir.';
            if (strlen(trim($req->post('phone', ''))) < 7)
                $errors[] = 'Cep numarası gereklidir.';
        }
        // Courier: city derived from cart delivery string — no additional POST validation needed

        $currency = $req->post('currency', '');
        if ($currency === '') {
            $errors[] = 'Lütfen bir ödeme yöntemi seçin.';
        } elseif (!in_array($currency, self::VALID_CURRENCIES, true)) {
            $errors[] = 'Geçersiz ödeme birimi.';
        }

        return $errors;
    }
}