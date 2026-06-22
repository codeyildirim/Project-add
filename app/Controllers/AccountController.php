<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session, Request};
use App\Models\{Order, Cart};

class AccountController
{
    public function orders(Request $req): void
    {
        Security::requireAuth();
        $user   = Session::getAuthUser();
        $orders = Order::findByUserId((int)$user['id']);

        echo TwigFactory::make()->render('account/orders.html.twig', [
            'orders'     => $orders,
            'cart_count' => Cart::count(),
        ]);
    }

    public function profile(Request $req): void
    {
        Security::requireAuth();

        echo TwigFactory::make()->render('account/profile.html.twig', [
            'cart_count' => Cart::count(),
        ]);
    }

    public function changePasswordForm(Request $req): void
    {
        Security::requireAuth();

        echo TwigFactory::make()->render('account/change-password.html.twig', [
            'cart_count' => Cart::count(),
        ]);
    }

    public function changePassword(Request $req): void
    {
        Security::requireAuth();
        Security::validateCsrf($req);

        $user    = Session::getAuthUser();
        $fullUser = \App\Models\User::findById((int)$user['id']);

        $current = $req->post('current_password', '');
        $new     = $req->post('new_password', '');
        $confirm = $req->post('new_password_confirm', '');

        // Mevcut şifre doğrulama
        if (!password_verify($current, $fullUser['password_hash'])) {
            Session::flash('error', 'Mevcut şifreniz hatalı.');
            Security::redirect('/account/change-password');
            return;
        }

        // Uzunluk kontrolü
        if (strlen($new) < 8) {
            Session::flash('error', 'Yeni şifre en az 8 karakter olmalıdır.');
            Security::redirect('/account/change-password');
            return;
        }

        // Eşleşme kontrolü
        if ($new !== $confirm) {
            Session::flash('error', 'Yeni şifreler birbirleriyle eşleşmiyor.');
            Security::redirect('/account/change-password');
            return;
        }

        // Yeni şifre mevcut şifreyle aynı olmamalı
        if (password_verify($new, $fullUser['password_hash'])) {
            Session::flash('error', 'Yeni şifre mevcut şifrenizle aynı olamaz.');
            Security::redirect('/account/change-password');
            return;
        }

        \App\Models\User::updatePassword((int)$user['id'], $new);

        Session::flash('success', 'Şifreniz başarıyla güncellendi.');
        Security::redirect('/account/change-password');
    }
}
