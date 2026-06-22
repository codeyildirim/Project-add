<?php
namespace Core;

/**
 * HTTP Security Headers Middleware
 *
 * Call SecurityHeaders::send() once per request, before any output.
 * Defends against XSS, Clickjacking, MIME-sniffing, Protocol-downgrade attacks.
 */
class SecurityHeaders
{
    public static function send(): void
    {
        $isProd = ($_ENV['APP_ENV'] ?? 'development') !== 'development';

        // ── Content-Security-Policy ──────────────────────────────────────────
        // Restricts resource loading to same origin. Adjust as needed when
        // adding external CDN fonts or analytics scripts.
        header(
            "Content-Security-Policy: " .
            "default-src 'self'; " .
            "script-src 'self'; " .
            "style-src 'self' 'unsafe-inline'; " .   // unsafe-inline kept for Twig-rendered inline styles
            "img-src 'self' data:; " .
            "font-src 'self'; " .
            "connect-src 'self'; " .
            "frame-ancestors 'none'; " .
            "base-uri 'self'; " .
            "form-action 'self';"
        );

        // ── Clickjacking ─────────────────────────────────────────────────────
        header('X-Frame-Options: DENY');

        // ── MIME-sniffing ────────────────────────────────────────────────────
        header('X-Content-Type-Options: nosniff');

        // ── Referrer leakage ─────────────────────────────────────────────────
        header('Referrer-Policy: strict-origin-when-cross-origin');

        // ── Browser feature gating ───────────────────────────────────────────
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');

        // ── HTTP Strict Transport Security (production only) ─────────────────
        // Only sent when running under HTTPS / production to avoid breaking
        // local HTTP development.
        if ($isProd || filter_var($_ENV['SESSION_SECURE_COOKIE'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        // ── Remove server fingerprint headers ────────────────────────────────
        header_remove('X-Powered-By');
        header_remove('Server');
    }
}
