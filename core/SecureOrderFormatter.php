<?php
namespace Core;

/**
 * Formats order data into a standardized, human-readable plaintext receipt
 * suitable for PGP encryption. The output uses only ASCII-safe structure
 * while preserving UTF-8 content in value fields.
 *
 * No emoji or graphical characters are used — only standard ASCII
 * separators and hierarchical text layout.
 */
class SecureOrderFormatter
{
    private const LINE = '==========================================';
    private const SUB  = '--- %s ---';

    /**
     * Generate a structured plaintext order note from order data.
     *
     * @param array $data Order data array with keys:
     *   delivery_type, first_name, last_name, phone, address,
     *   courier_city, currency, amount_usd, amount_coin, rate
     * @return string UTF-8 encoded plaintext receipt
     */
    public static function generateSecureOrderNote(array $data): string
    {
        $deliveryType = $data['delivery_type'] ?? 'cargo';
        $isCargo      = strtolower($deliveryType) === 'cargo';
        $deliveryLabel = $isCargo ? 'KARGO' : 'KURYE';

        $lines = [];

        // Header
        $lines[] = self::LINE;
        $lines[] = self::center('SECURE SHOP - SIPARIS FISI');
        $lines[] = self::LINE;

        // Meta
        $lines[] = 'FIS TARIHI: ' . date('Y-m-d H:i');
        $lines[] = 'TESLIMAT YONTEMI: ' . $deliveryLabel;

        // Customer info
        $lines[] = '';
        $lines[] = sprintf(self::SUB, 'MUSTERI BILGILERI');

        $firstName = trim($data['first_name'] ?? '');
        $lastName  = trim($data['last_name'] ?? '');
        $phone     = trim($data['phone'] ?? '');
        $address   = trim($data['address'] ?? '');
        $city      = trim($data['courier_city'] ?? '');

        $lines[] = 'AD SOYAD: ' . $firstName . ' ' . $lastName;
        $lines[] = 'TELEFON: ' . $phone;

        if ($isCargo) {
            // Cargo: full address, no city field
            $lines[] = 'ADRES: ' . $address;
        } else {
            // Courier: city is primary, address may be empty
            if ($address !== '') {
                $lines[] = 'ADRES: ' . $address;
            }
            if ($city !== '') {
                $lines[] = 'BOLGE/SEHIR: ' . $city;
            }
        }

        // Payment details
        $lines[] = '';
        $lines[] = sprintf(self::SUB, 'ODEME VE TUTAR DETAYLARI');

        $currency  = $data['currency'] ?? 'BTC';
        $amountUsd = $data['amount_usd'] ?? 0;
        $amountCoin = $data['amount_coin'] ?? 0;
        $rate      = $data['rate'] ?? 0;

        $lines[] = 'TOPLAM TUTAR: ' . number_format((float)$amountUsd, 2, '.', '') . ' USD';
        $lines[] = 'ODEME BIRIMI: ' . $currency;
        $lines[] = 'ODENEN MIKTAR: ' . self::formatCoin((float)$amountCoin) . ' ' . $currency;
        $lines[] = 'DOVIZ KURU: 1 ' . $currency . ' = ' . number_format((float)$rate, 2, '.', '') . ' USD';
        $lines[] = self::LINE;

        return implode("\n", $lines) . "\n";
    }

    /**
     * Center text within the LINE width (42 chars).
     */
    private static function center(string $text): string
    {
        $width = mb_strlen(self::LINE);
        $textLen = mb_strlen($text);
        if ($textLen >= $width) {
            return $text;
        }
        $pad = (int)(($width - $textLen) / 2);
        return str_repeat(' ', max(0, $pad)) . $text;
    }

    /**
     * Format coin amount with appropriate precision.
     */
    private static function formatCoin(float $amount): string
    {
        if ($amount < 0.001) {
            return number_format($amount, 10, '.', '');
        }
        if ($amount < 1) {
            return number_format($amount, 8, '.', '');
        }
        return number_format($amount, 6, '.', '');
    }
}
