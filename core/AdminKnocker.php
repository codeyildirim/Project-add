<?php
namespace Core;

/**
 * Web Port Knocking — Admin erişim kapısı.
 *
 * Admin giriş sayfasına erişmeden önce gizli knock URL'si ziyaret edilmelidir.
 * Knock token SESSION'a yazılır; opsiyonel TTL ile sona erer.
 */
class AdminKnocker
{
    private const SESSION_KEY = '_admin_knocked';
    private const TTL_SECONDS = 600; // 10 dakika, 0 = kalıcı (session süresine kadar)

    /**
     * Knock işlemi başarılı — session'a yaz.
     */
    public static function knock(): void
    {
        Session::set(self::SESSION_KEY, time());
    }

    /**
     * Bu session'da geçerli bir knock var mı?
     */
    public static function hasKnocked(): bool
    {
        $ts = Session::get(self::SESSION_KEY);
        if ($ts === null) {
            return false;
        }

        // TTL kontrolü (0 ise TTL yok)
        if (self::TTL_SECONDS > 0 && (time() - (int)$ts) > self::TTL_SECONDS) {
            Session::remove(self::SESSION_KEY);
            return false;
        }

        return true;
    }

    /**
     * Knock'u sıfırla (logout sonrası çağrılır).
     */
    public static function clear(): void
    {
        Session::remove(self::SESSION_KEY);
    }
}
