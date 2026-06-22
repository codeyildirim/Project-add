<?php
namespace App\Controllers;

use Core\{TwigFactory, Security};
use Core\Request;
use App\Models\{Product, Cart};

class ProductController
{
    public function index(Request $req): void
    {
        $q     = trim($req->get('q', ''));
        $catId = (int)$req->get('cat', 0);

        $products   = Product::search($q, $catId);
        $categories = \App\Models\Category::all();

        echo TwigFactory::make()->render('products.html.twig', [
            'products'   => $products,
            'categories' => $categories,
            'q'          => $q,
            'active_cat' => $catId,
            'cart_count' => Cart::count(),
        ]);
    }

    public function show(Request $req, array $params): void
    {
        $product = Product::findBySlug($params['slug'] ?? '');
        if (!$product) Security::abort(404, 'Ürün bulunamadı.');

        $packages        = Product::packages((int)$product['id']);
        $images          = Product::images((int)$product['id']);
        $deliveryOptions = Product::deliveryOptions($product['delivery_options'] ?? '');

        echo TwigFactory::make()->render('product.html.twig', [
            'product'          => $product,
            'packages'         => $packages,
            'images'           => $images,
            'delivery_options' => $deliveryOptions,
            'cart_count'       => Cart::count(),
        ]);
    }
}
