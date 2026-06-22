<?php
declare(strict_types=1);
namespace App\Controllers;

use Core\{Captcha, Request, Security, Session, TwigFactory};

class CaptchaController
{
    // GET /captcha — Kapı sayfasını göster
    public function show(Request $req): void
    {
        // IP blok kontrolü
        $ip = $req->ip();
        if (!Captcha::checkRateLimit($ip) && Captcha::remainingBlockSeconds($ip) > 0) {
            $secs = Captcha::remainingBlockSeconds($ip);
            echo TwigFactory::make()->render('captcha.html.twig', [
                'circles'  => [],
                'blocked'  => true,
                'block_sec' => $secs,
                'next'     => $req->get('next', '/'),
            ]);
            return;
        }

        // Challenge üret (expire olduysa yenile)
        if (Captcha::isExpired()) {
            Captcha::clearChallenge();
        }
        $circles = Captcha::getChallenge() ? Captcha::getChallenge()['circles'] : Captcha::generateChallenge();

        echo TwigFactory::make()->render('captcha.html.twig', [
            'circles'  => $circles,
            'blocked'  => false,
            'block_sec' => 0,
            'next'     => $req->get('next', '/'),
            'expired'  => Captcha::isExpired(),
        ]);
    }

    // GET /captcha/image — PNG akışı
    public function image(Request $req): void
    {
        // Challenge yoksa veya expire geldiyse yeni üret
        if (Captcha::isExpired()) {
            Captcha::clearChallenge();
            Captcha::generateChallenge();
        }
        Captcha::streamImage();
        exit;
    }

    // POST /captcha/verify — Doğrulama
    public function verify(Request $req): void
    {
        Security::validateCsrf($req);

        $ip   = $req->ip();
        $next = $req->post('next', '/');

        // Rate limit
        if (!Captcha::checkRateLimit($ip)) {
            Session::flash('error', 'Çok fazla yanlış deneme. ' . Captcha::remainingBlockSeconds($ip) . ' saniye bekleyin.');
            Security::redirect('/captcha?next=' . urlencode($next));
            return;
        }

        // Challenge expire kontrolü
        if (Captcha::isExpired()) {
            Captcha::clearChallenge();
            Captcha::generateChallenge();
            Session::flash('error', 'Süre doldu. Lütfen tekrar deneyin.');
            Security::redirect('/captcha?next=' . urlencode($next));
            return;
        }

        $choice = (int)$req->post('choice', '-1');

        if (Captcha::verify($choice)) {
            // ✅ Doğru — cookie yaz, orijinal URL'ye yönlendir
            Captcha::setCookie();
            Captcha::resetRateLimit($ip);

            // Yalnızca kendi domain'ine yönlendir
            $safe = filter_var($next, FILTER_VALIDATE_URL) === false
                ? $next   // göreceli URL — güvenli
                : '/';    // tam URL → ana sayfaya yönlendir (open redirect önlemi)

            Security::redirect($safe ?: '/');
        } else {
            // ❌ Yanlış — yeni challenge üret
            Captcha::clearChallenge();
            Captcha::generateChallenge();
            Session::flash('error', 'Yanlış seçim — lütfen tekrar deneyin.');
            Security::redirect('/captcha?next=' . urlencode($next));
        }
    }
}
