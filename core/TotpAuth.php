<?php
namespace Core;

/**
 * TOTP (Time-based One-Time Password) Auth — RFC 6238
 *
 * Pure PHP implementation, no external library required.
 * Compatible with Google Authenticator, Authy, and any TOTP app.
 */
class TotpAuth
{
    private const DIGITS    = 6;
    private const PERIOD    = 30;   // seconds
    private const ALGORITHM = 'sha1';
    private const WINDOW    = 1;    // accept ±1 period to allow clock skew

    // ── Secret generation ─────────────────────────────────────────────────────

    /**
     * Generate a new random Base32 TOTP secret (160-bit / 32 chars).
     */
    public static function generateSecret(): string
    {
        $bytes = random_bytes(20); // 160 bits
        return self::base32Encode($bytes);
    }

    // ── Verification ──────────────────────────────────────────────────────────

    /**
     * Verify a 6-digit TOTP code against the given secret.
     * Accepts codes from the previous, current, and next time window
     * to tolerate minor clock skew.
     */
    public static function verify(string $secret, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code); // strip whitespace
        if (!preg_match('/^\d{6}$/', $code)) return false;

        $secretBytes = self::base32Decode($secret);
        $timestamp   = (int)floor(time() / self::PERIOD);

        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            if (hash_equals(self::hotp($secretBytes, $timestamp + $offset), $code)) {
                return true;
            }
        }
        return false;
    }

    // ── QR Code (local SVG, no external dependency) ─────────────────────

    /**
     * Return an inline SVG data URI for the TOTP QR code.
     * Embeds in an <img src="..."> tag — no external request, no GD required.
     */
    public static function getQrSvg(string $secret, string $username): string
    {
        $appName = $_ENV['APP_NAME'] ?? 'SecureShop';
        $label   = rawurlencode($appName) . ':' . rawurlencode($username);
        $uri     = "otpauth://totp/{$label}?secret={$secret}&issuer=" . rawurlencode($appName) . "&algorithm=SHA1&digits=6&period=30";

        $options = new \chillerlan\QRCode\QROptions([
            'outputType'  => \chillerlan\QRCode\QRCode::OUTPUT_MARKUP_SVG,
            'eccLevel'    => \chillerlan\QRCode\QRCode::ECC_M,
            'imageBase64' => true,    // returns data:image/svg+xml;base64,...
            'scale'       => 6,
            'quietzoneSize' => 2,
        ]);

        $svg = (new \chillerlan\QRCode\QRCode($options))->render($uri);
        return (string)$svg;
    }

    // ── HOTP primitive ────────────────────────────────────────────────────────

    private static function hotp(string $key, int $counter): string
    {
        $data = pack('J', $counter); // big-endian int64
        $hash = hash_hmac(self::ALGORITHM, $data, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $otp = (
            ((ord($hash[$offset])     & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) <<  8) |
            ((ord($hash[$offset + 3]) & 0xFF))
        ) % (10 ** self::DIGITS);
        return str_pad((string)$otp, self::DIGITS, '0', STR_PAD_LEFT);
    }

    // ── Base32 helpers ────────────────────────────────────────────────────────

    private static function base32Encode(string $bytes): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $output   = '';
        $buffer   = 0;
        $bitsLeft = 0;
        foreach (str_split($bytes) as $char) {
            $buffer   = ($buffer << 8) | ord($char);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $output   .= $alphabet[($buffer >> ($bitsLeft - 5)) & 31];
                $bitsLeft -= 5;
            }
        }
        if ($bitsLeft > 0) {
            $output .= $alphabet[($buffer << (5 - $bitsLeft)) & 31];
        }
        return $output;
    }

    private static function base32Decode(string $encoded): string
    {
        $encoded  = strtoupper(preg_replace('/\s+/', '', $encoded));
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $output   = '';
        $buffer   = 0;
        $bitsLeft = 0;
        for ($i = 0, $len = strlen($encoded); $i < $len; $i++) {
            $val = strpos($alphabet, $encoded[$i]);
            if ($val === false) continue;
            $buffer    = ($buffer << 5) | $val;
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $output   .= chr(($buffer >> ($bitsLeft - 8)) & 0xFF);
                $bitsLeft -= 8;
            }
        }
        return $output;
    }
}
