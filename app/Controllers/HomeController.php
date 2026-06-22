<?php
namespace App\Controllers;

use Core\{TwigFactory};
use App\Models\{SiteSettings, Cart};

class HomeController
{
    public function index(): void
    {
        $s = SiteSettings::all();

        // home_boxes JSON decode
        $boxes = [];
        if (!empty($s['home_boxes'])) {
            $boxes = json_decode($s['home_boxes'], true) ?: [];
        }

        echo TwigFactory::make()->render('home.html.twig', [
            'cart_count'  => Cart::count(),
            'home_boxes'  => $boxes,
        ]);
    }

    public function about(): void
    {
        $json        = SiteSettings::get('about_boxes', '[]');
        $about_items = json_decode($json, true) ?: [];

        echo TwigFactory::make()->render('about.html.twig', [
            'cart_count'  => Cart::count(),
            'about_items' => $about_items,
        ]);
    }
}