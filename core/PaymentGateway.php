<?php
namespace Core;

/**
 * Demo payment gateway stub.
 * Replace createInvoice() with real BTCPay Server / RPC call when ready.
 */
class PaymentGateway
{
    public static function createInvoice(float $amountCoin, string $currency, int $orderId): array
    {
        // Demo: generate a fake-looking address
        $prefix  = $currency === 'BTC' ? 'bc1q' : '4';
        $address = $prefix . bin2hex(random_bytes(16));

        return [
            'address' => $address,
            'amount'  => $amountCoin,
            'demo'    => true,
        ];
    }

    public static function checkStatus(string $address, string $currency): string
    {
        // Demo: always pending — admin marks as paid manually
        return 'pending';
    }
}
