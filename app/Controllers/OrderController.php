<?php
namespace App\Controllers;

use Core\{TwigFactory, Security, Session};
use Core\Request;
use App\Models\Order;

class OrderController
{
    public function confirm(Request $req, array $params): void
    {
        $order = Order::findByToken($params['token'] ?? '');
        if (!$order)
            Security::abort(404, 'Sipariş bulunamadı.');

        // If a user is logged in, they may only see their own orders
        $authUser = Session::getAuthUser();
        if ($authUser && $order['user_id'] !== null && (int)$order['user_id'] !== (int)$authUser['id']) {
            Security::abort(403, 'Bu siparişe erişim yetkiniz yok.');
        }

        $items = Order::itemsFor((int)$order['id']);
        echo TwigFactory::make()->render('order_confirm.html.twig', [
            'order' => $order,
            'items' => $items,
        ]);
    }

    public function status(Request $req, array $params): void
    {
        $order = Order::findByToken($params['token'] ?? '');
        if (!$order)
            Security::abort(404, 'Sipariş bulunamadı.');

        // If a user is logged in, they may only see their own orders
        $authUser = Session::getAuthUser();
        if ($authUser && $order['user_id'] !== null && (int)$order['user_id'] !== (int)$authUser['id']) {
            Security::abort(403, 'Bu siparişe erişim yetkiniz yok.');
        }

        echo TwigFactory::make()->render('order_status.html.twig', [
            'order' => $order,
        ]);
    }
}