<?php
namespace App\Controllers;

use Core\{AdminKnocker, Security, Request, RateLimiter, AuditLog};

/**
 * Gizli knock endpoint.
 * Doğru token ile GET /wk/{token} isteği yapıldığında admin session kapısını açar.
 * Yanlış token → 404 (iz bırakmaz, log'a bile düşmez).
 */
class AdminKnockController
{
    public function knock(Request $req, array $params): void
    {
        $ip       = $req->ip();
        $expected = $_ENV['ADMIN_KNOCK_TOKEN'] ?? '';

        // Rate-limit knock attempts by IP (separate pool from login attempts)
        if (RateLimiter::check('knock_' . $ip, $ip)) {
            AuditLog::record('knock.rate_limited', null, $ip);
            Security::abort(404);
        }

        // Token yoksa ya da eşleşmiyorsa → sıradan 404
        if ($expected === '' || !hash_equals($expected, (string)($params['token'] ?? ''))) {
            RateLimiter::record('knock_' . $ip, $ip);
            AuditLog::record('knock.fail', null, $ip);
            Security::abort(404);
        }

        RateLimiter::clear('knock_' . $ip);
        AdminKnocker::knock();
        AuditLog::record('knock.success', null, $ip);

        // Tarayıcıya sıradan, şüphe uyandırmayan bir yanıt döner
        http_response_code(200);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'OK';
        exit;
    }
}
