<?php
namespace App\Controllers;

use Core\{TwigFactory, Security};
use Core\Request;
use App\Models\{Page, Cart};

class PageController
{
    public function show(Request $req, array $params): void
    {
        $slug = $params['slug'] ?? '';
        $page = Page::findBySlug($slug);

        if (!$page) Security::abort(404, 'Sayfa bulunamadı.');

        echo TwigFactory::make()->render('page.html.twig', [
            'page'       => $page,
            'cart_count' => Cart::count(),
        ]);
    }
}
