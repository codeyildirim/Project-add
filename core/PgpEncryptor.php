<?php
namespace Core;

/**
 * PGP encryption using PHP's gnupg extension.
 * Falls back to base64 (DEMO MODE) when gnupg is unavailable.
 *
 * GNUPGHOME is set to a dedicated, writable directory inside storage/
 * so the Docker appuser can import keys without ~/.gnupg permission issues.
 */
class PgpEncryptor
{
    private static bool $demoMode = false;

    /**
     * Ensure GNUPGHOME exists and is set.
     * Uses storage/gnupg as persistent keyring directory.
     */
    private static function ensureGnupgHome(): string
    {
        $gpgHome = BASE_PATH . '/storage/gnupg';
        if (!is_dir($gpgHome)) {
            mkdir($gpgHome, 0700, true);
        }
        putenv('GNUPGHOME=' . $gpgHome);
        return $gpgHome;
    }

    /**
     * Create a fresh gnupg instance with proper error mode.
     *
     * @return \gnupg
     */
    private static function createGpg(): object
    {
        self::ensureGnupgHome();
        /** @var \gnupg $gpg */
        $gpg = new \gnupg();
        /** @phpstan-ignore-next-line — GNUPG_ERROR_EXCEPTION is defined by the gnupg PECL extension */
        $gpg->seterrormode(defined('GNUPG_ERROR_EXCEPTION') ? \GNUPG_ERROR_EXCEPTION : 3);
        return $gpg;
    }

    /**
     * Check if PGP encryption is ready (gnupg loaded + valid key file exists).
     */
    public static function isReady(): bool
    {
        if (!extension_loaded('gnupg') || self::$demoMode) {
            return false;
        }
        $keyFile = BASE_PATH . '/config/pgp_public.key';
        if (!file_exists($keyFile) || filesize($keyFile) < 50) {
            return false;
        }
        $content = file_get_contents($keyFile);
        return str_contains($content, '-----BEGIN PGP PUBLIC KEY BLOCK-----');
    }

    /**
     * Get the fingerprint of the currently stored PGP public key.
     */
    public static function getFingerprint(): ?string
    {
        $keyFile = BASE_PATH . '/config/pgp_public.key';
        if (!extension_loaded('gnupg') || !file_exists($keyFile)) {
            return null;
        }

        try {
            $gpg = self::createGpg();
            $keyData = file_get_contents($keyFile);
            $info = $gpg->import($keyData);
            return $info['fingerprint'] ?? null;
        } catch (\Throwable $e) {
            error_log('PGP fingerprint error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Validate a PGP public key string and optionally save to file.
     *
     * @return array{valid: bool, fingerprint: string|null, error: string|null}
     */
    public static function validateAndSave(string $armoredKey, bool $save = true): array
    {
        $armoredKey = trim($armoredKey);

        // Basic format check
        if (!str_contains($armoredKey, '-----BEGIN PGP PUBLIC KEY BLOCK-----') ||
            !str_contains($armoredKey, '-----END PGP PUBLIC KEY BLOCK-----')) {
            return ['valid' => false, 'fingerprint' => null, 'error' => 'Geçersiz PGP formatı. ASCII Armored public key gereklidir.'];
        }

        if (!extension_loaded('gnupg')) {
            return ['valid' => false, 'fingerprint' => null, 'error' => 'gnupg PHP eklentisi yüklü değil.'];
        }

        try {
            $gpg = self::createGpg();
            $info = $gpg->import($armoredKey);

            $fingerprint = $info['fingerprint'] ?? null;
            if (empty($fingerprint)) {
                // Fallback: try keyinfo after import
                $keys = $gpg->keyinfo('');
                if (!empty($keys)) {
                    $lastKey = end($keys);
                    $fingerprint = $lastKey['subkeys'][0]['fingerprint'] ?? null;
                }
            }

            if (empty($fingerprint)) {
                return [
                    'valid'       => false,
                    'fingerprint' => null,
                    'error'       => 'Anahtar import edildi ama fingerprint alınamadı. '
                                   . 'Import sonucu: imported=' . ($info['imported'] ?? '?')
                                   . ', unchanged=' . ($info['unchanged'] ?? '?'),
                ];
            }

            // Test encryption
            $gpg->addencryptkey($fingerprint);
            $testEncrypt = $gpg->encrypt('PGP_KEY_VALIDATION_TEST');
            if (empty($testEncrypt)) {
                return ['valid' => false, 'fingerprint' => null, 'error' => 'Anahtar geçerli ancak şifreleme testi başarısız oldu.'];
            }

            if ($save) {
                $keyFile = BASE_PATH . '/config/pgp_public.key';
                $configDir = dirname($keyFile);
                if (!is_dir($configDir)) {
                    mkdir($configDir, 0755, true);
                }
                file_put_contents($keyFile, $armoredKey);
            }

            return ['valid' => true, 'fingerprint' => $fingerprint, 'error' => null];
        } catch (\Throwable $e) {
            error_log('PGP validate error: ' . $e->getMessage());
            return ['valid' => false, 'fingerprint' => null, 'error' => 'PGP anahtar doğrulama hatası: ' . $e->getMessage()];
        }
    }

    public static function encrypt(string $plaintext): string
    {
        if (!extension_loaded('gnupg') || self::$demoMode) {
            return self::demoEncrypt($plaintext);
        }

        $keyFile = BASE_PATH . '/config/pgp_public.key';
        if (!file_exists($keyFile)) {
            return self::demoEncrypt($plaintext);
        }

        try {
            $gpg = self::createGpg();
            $keyData = file_get_contents($keyFile);
            $info    = $gpg->import($keyData);
            $fingerprint = $info['fingerprint'] ?? null;

            if (empty($fingerprint)) {
                return self::demoEncrypt($plaintext);
            }

            $gpg->addencryptkey($fingerprint);
            $encrypted = $gpg->encrypt($plaintext);
            return $encrypted ?: self::demoEncrypt($plaintext);
        } catch (\Throwable $e) {
            error_log('PGP encrypt error: ' . $e->getMessage());
            return self::demoEncrypt($plaintext);
        }
    }

    /**
     * DEMO fallback — not real encryption; indicates demo mode.
     */
    private static function demoEncrypt(string $plaintext): string
    {
        $encoded = base64_encode($plaintext);
        return "-----BEGIN DEMO ENCRYPTED DATA-----\n"
             . chunk_split($encoded, 64)
             . "-----END DEMO ENCRYPTED DATA-----";
    }
}
