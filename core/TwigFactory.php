<?php
namespace Core;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

class TwigFactory
{
    private static ?Environment $twig = null;

    public static function make(): Environment
    {
        if (self::$twig !== null)
            return self::$twig;

        $loader = new FilesystemLoader(BASE_PATH . '/app/templates');
        self::$twig = new Environment($loader, [
            'cache' => BASE_PATH . '/storage/twig_cache',
            'auto_reload' => true,
            'autoescape' => 'html',
        ]);

        $cfg = require BASE_PATH . '/config/app.php';

        // Globals
        self::$twig->addGlobal('csrf_token', Security::getCsrfToken());
        self::$twig->addGlobal('auth_user', Session::getAuthUser());
        self::$twig->addGlobal('app_name', $cfg['name']);
        self::$twig->addGlobal('flash_error', Session::getFlash('error'));
        self::$twig->addGlobal('flash_success', Session::getFlash('success'));
        self::$twig->addGlobal('nav_menu', \App\Models\NavItem::menuTree());
        self::$twig->addGlobal('site_settings', \App\Models\SiteSettings::all());
        self::$twig->addGlobal('footer_links', \App\Models\FooterLink::active());

        // Device detection for PWA banners
        $ua       = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $isIos    = (bool)preg_match('/iPhone|iPad|iPod/i', $ua);
        $isMobile = $isIos || (bool)preg_match('/Android|Mobile|webOS|BlackBerry/i', $ua);
        self::$twig->addGlobal('is_ios',             $isIos);
        self::$twig->addGlobal('is_mobile',          $isMobile);
        self::$twig->addGlobal('pwa_banner_closed',  !empty($_COOKIE['pwa_closed']));

        self::$twig->addGlobal('current_path', strtok($_SERVER['REQUEST_URI'] ?? '/', '?'));

        // Helpers
        self::$twig->addFunction(new TwigFunction('asset', fn(string $p) => '/assets/' . ltrim($p, '/')));
        self::$twig->addFunction(new TwigFunction('url', fn(string $p) => $p));
        self::$twig->addFunction(new TwigFunction('format_usd', fn(float $v) => '$' . number_format($v, 2)));

        return self::$twig;
    }
}