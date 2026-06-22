<?php
declare(strict_types=1);
namespace Core;

/**
 * CAPTCHA — "Kırık Daire" (Broken Circle)
 *
 * Tamamen sunucu taraflı, JavaScript yok.
 * PHP GD ile resim üretir → challenge konumları session'da saklanır.
 * Doğru seçim → HMAC-SHA256 imzalı cookie (24h) yazar.
 *
 * NOT: Tüm GD fonksiyon çağrıları \\ prefix kullanıyor
 *      çünkü bu sınıf Core namespace içinde tanımlı.
 */
class Captcha
{
    // ─── Sabitler ─────────────────────────────────────────────────
    private const COOKIE_NAME   = 'captcha_pass';
    private const COOKIE_TTL    = 86400;
    private const CHALLENGE_TTL = 180;
    private const MAX_ATTEMPTS  = 5;
    private const BLOCK_TTL     = 600;
    private const CANVAS_W      = 600;
    private const CANVAS_H      = 380;
    private const MIN_CIRCLES   = 9;
    private const MAX_CIRCLES   = 12;
    private const MIN_RADIUS    = 28;
    private const MAX_RADIUS    = 46;

    // ─── Cookie ───────────────────────────────────────────────────

    public static function isValid(): bool
    {
        $raw     = $_COOKIE[self::COOKIE_NAME] ?? '';
        if ($raw === '') return false;
        $decoded = \base64_decode($raw, true);
        if ($decoded === false) return false;
        $parts = \explode(':', $decoded, 3);
        if (\count($parts) !== 3) return false;
        [$val, $ts, $sig] = $parts;
        if ((\time() - (int)$ts) > self::COOKIE_TTL) return false;
        $expected = \hash_hmac('sha256', $val . ':' . $ts, self::secret());
        return \hash_equals($expected, $sig);
    }

    public static function setCookie(): void
    {
        $ts  = (string)\time();
        $val = '1';
        $sig = \hash_hmac('sha256', $val . ':' . $ts, self::secret());
        $raw = \base64_encode($val . ':' . $ts . ':' . $sig);
        \setcookie(self::COOKIE_NAME, $raw, [
            'expires'  => \time() + self::COOKIE_TTL,
            'path'     => '/',
            'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    // ─── Challenge ────────────────────────────────────────────────

    public static function generateChallenge(): array
    {
        $count   = \random_int(self::MIN_CIRCLES, self::MAX_CIRCLES);
        $broken  = \random_int(0, $count - 1);
        $circles = [];
        for ($i = 0; $i < $count; $i++) {
            $circles[] = [
                'x' => \random_int(self::MAX_RADIUS + 10, self::CANVAS_W - self::MAX_RADIUS - 10),
                'y' => \random_int(self::MAX_RADIUS + 10, self::CANVAS_H - self::MAX_RADIUS - 10),
                'r' => \random_int(self::MIN_RADIUS, self::MAX_RADIUS),
            ];
        }
        $_SESSION['captcha'] = [
            'circles' => $circles,
            'broken'  => $broken,
            'created' => \time(),
        ];
        return $circles;
    }

    public static function getChallenge(): ?array
    {
        return $_SESSION['captcha'] ?? null;
    }

    public static function isExpired(): bool
    {
        $c = self::getChallenge();
        if (!$c) return true;
        return (\time() - $c['created']) > self::CHALLENGE_TTL;
    }

    public static function clearChallenge(): void
    {
        unset($_SESSION['captcha']);
    }

    // ─── Doğrulama ───────────────────────────────────────────────

    public static function verify(int $choice): bool
    {
        $c = self::getChallenge();
        if (!$c || self::isExpired()) {
            self::clearChallenge();
            return false;
        }
        $correct = ($choice === (int)$c['broken']);
        if ($correct) self::clearChallenge();
        return $correct;
    }

    // ─── Rate Limiting ────────────────────────────────────────────

    public static function checkRateLimit(string $ip): bool
    {
        $key  = 'captcha_rl_' . \md5($ip);
        $data = $_SESSION[$key] ?? ['count' => 0, 'blocked_at' => 0];
        if ($data['blocked_at'] > 0) {
            if ((\time() - $data['blocked_at']) < self::BLOCK_TTL) return false;
            $data = ['count' => 0, 'blocked_at' => 0];
        }
        $data['count']++;
        if ($data['count'] > self::MAX_ATTEMPTS) {
            $data['blocked_at'] = \time();
            $_SESSION[$key] = $data;
            return false;
        }
        $_SESSION[$key] = $data;
        return true;
    }

    public static function resetRateLimit(string $ip): void
    {
        unset($_SESSION['captcha_rl_' . \md5($ip)]);
    }

    public static function remainingBlockSeconds(string $ip): int
    {
        $key  = 'captcha_rl_' . \md5($ip);
        $data = $_SESSION[$key] ?? ['blocked_at' => 0];
        if ($data['blocked_at'] === 0) return 0;
        return \max(0, self::BLOCK_TTL - (\time() - $data['blocked_at']));
    }

    // ─── GD Image Üretimi ─────────────────────────────────────────

    public static function streamImage(): void
    {
        // Content-Type ilk olarak ayarlanmalı
        \header('Content-Type: image/png');
        \header('Cache-Control: no-store, no-cache, must-revalidate');
        \header('Pragma: no-cache');

        $challenge = self::getChallenge();

        if (!$challenge) {
            $img = \imagecreatetruecolor(self::CANVAS_W, self::CANVAS_H);
            if ($img === false) return;
            $bg = \imagecolorallocate($img, 20, 20, 30);
            if ($bg !== false) \imagefill($img, 0, 0, $bg);
            \imagepng($img);
            \imagedestroy($img);
            return;
        }

        $img = \imagecreatetruecolor(self::CANVAS_W, self::CANVAS_H);
        if ($img === false) return;

        // ── Arka plan gradyanı ─────────────────────────────────
        $r1 = \random_int(10, 30); $g1 = \random_int(10, 40); $b1 = \random_int(20, 60);
        $r2 = \random_int(30, 60); $g2 = \random_int(20, 50); $b2 = \random_int(40, 90);
        for ($py = 0; $py < self::CANVAS_H; $py++) {
            $t   = $py / self::CANVAS_H;
            $col = \imagecolorallocate($img,
                (int)($r1 + ($r2 - $r1) * $t),
                (int)($g1 + ($g2 - $g1) * $t),
                (int)($b1 + ($b2 - $b1) * $t)
            );
            if ($col !== false) \imagefilledrectangle($img, 0, $py, self::CANVAS_W, $py, $col);
        }

        // ── Piksel gürültüsü ─────────────────────────────────
        for ($n = 0; $n < 1200; $n++) {
            $nc = \imagecolorallocatealpha($img,
                \random_int(80, 200), \random_int(80, 200), \random_int(80, 200),
                \random_int(60, 110)
            );
            if ($nc !== false) \imagesetpixel(
                $img,
                \random_int(0, self::CANVAS_W - 1),
                \random_int(0, self::CANVAS_H - 1),
                $nc
            );
        }

        // ── Daireleri çiz ────────────────────────────────────
        $circles = $challenge['circles'];
        $broken  = $challenge['broken'];

        foreach ($circles as $i => $circle) {
            [$cr, $cg, $cb] = self::hslToRgb(
                \random_int(0, 359) / 360.0,
                0.7 + \lcg_value() * 0.3,
                0.55
            );
            $col = \imagecolorallocate($img, $cr, $cg, $cb);
            if ($col === false) continue;
            \imagesetthickness($img, \random_int(2, 4));

            $diam = (int)($circle['r'] * 2);

            if ($i === $broken) {
                $rot    = \random_int(0, 359);
                $gapDeg = \random_int(35, 50);
                $halfGap = intdiv($gapDeg, 2);
                $start   = ($rot + $halfGap) % 360;
                $end     = ($rot + 360 - $halfGap) % 360;
                \imagearc($img, $circle['x'], $circle['y'], $diam, $diam, $start, $end, $col);
            } else {
                \imageellipse($img, $circle['x'], $circle['y'], $diam, $diam, $col);
            }
        }

        \imagesetthickness($img, 1);
        \imagepng($img);
        \imagedestroy($img);
    }

    // ─── Yardımcılar ──────────────────────────────────────────────

    private static function secret(): string
    {
        return $_ENV['APP_KEY'] ?? 'insecure-default-change-this';
    }

    /** @return array{int,int,int} */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        if ($s === 0.0) {
            $v = (int)($l * 255);
            return [$v, $v, $v];
        }
        $q = $l < 0.5 ? $l * (1.0 + $s) : $l + $s - $l * $s;
        $p = 2.0 * $l - $q;
        return [
            (int)(self::hueToRgb($p, $q, $h + 1.0 / 3.0) * 255),
            (int)(self::hueToRgb($p, $q, $h) * 255),
            (int)(self::hueToRgb($p, $q, $h - 1.0 / 3.0) * 255),
        ];
    }

    private static function hueToRgb(float $p, float $q, float $t): float
    {
        if ($t < 0.0) $t += 1.0;
        if ($t > 1.0) $t -= 1.0;
        if ($t < 1.0 / 6.0) return $p + ($q - $p) * 6.0 * $t;
        if ($t < 0.5)       return $q;
        if ($t < 2.0 / 3.0) return $p + ($q - $p) * (2.0 / 3.0 - $t) * 6.0;
        return $p;
    }
}
