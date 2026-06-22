<?php
namespace Core;

class Request
{
    /** @var array<string, string> Route parameters set by the Router. */
    public array $routeParams = [];
    public function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public function uri(): string
    {
        $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return rtrim((string)($uri ?: '/'), '/') ?: '/';
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return isset($_GET[$key]) ? $this->clean($_GET[$key]) : $default;
    }

    /** Alias for get() — reads a query string parameter. */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->get($key, $default);
    }

    public function post(string $key, mixed $default = null): mixed
    {
        return isset($_POST[$key]) ? $this->clean($_POST[$key]) : $default;
    }

    /**
     * Read a POST value without strip_tags — for rich HTML content fields.
     * Still strips PHP open/close tags to prevent server-side code injection.
     */
    public function postRaw(string $key, string $default = ''): string
    {
        $val = $_POST[$key] ?? $default;
        // Remove PHP tags only; HTML is intentional and escaped at render time by Twig
        return str_replace(['<?php', '<?=', '<?', '?>'], ['', '', '', ''], (string)$val);
    }

    public function postInt(string $key, int $default = 0): int
    {
        return (int)filter_input(INPUT_POST, $key, FILTER_VALIDATE_INT) ?: $default;
    }

    public function all(): array
    {
        return array_map([$this, 'clean'], $_POST);
    }

    public function ip(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        // Only trust forwarded headers from explicitly configured trusted proxies
        $trustedProxies = array_filter(
            array_map('trim', explode(',', $_ENV['TRUSTED_PROXIES'] ?? ''))
        );

        if (!empty($trustedProxies) && in_array($remoteAddr, $trustedProxies, true)) {
            $forwarded = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')[0]);
            if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP)) {
                return $forwarded;
            }
        }

        return $remoteAddr;
    }

    private function clean(mixed $val): mixed
    {
        if (is_array($val)) return array_map([$this, 'clean'], $val);
        return strip_tags(trim((string)$val));
    }
}
