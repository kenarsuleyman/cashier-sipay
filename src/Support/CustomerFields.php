<?php

namespace CashierSipay\Support;

use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CustomerProfile;

/**
 * Sipay's formats for customers and cards.
 */
final class CustomerFields
{
    /**
     * Sipay customer_number must be an integer: the local cashier_customers id.
     */
    public static function customerNumber(CustomerProfile $customer): string
    {
        return (string) ($customer->gatewayReference ?? $customer->customerId
            ?? throw new InvalidGatewayRequest('Sipay needs a customer number (cashier customer id).'));
    }

    /**
     * Sipay expects the national number without "+90" (e.g. 5350000000).
     */
    public static function phone(CustomerProfile $customer): string
    {
        $digits = preg_replace('/\D/', '', (string) $customer->phone);

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    public static function brand(string $number): ?string
    {
        return match (true) {
            str_starts_with($number, '4') => 'VISA',
            preg_match('/^(5[1-5]|2[2-7])/', $number) === 1 => 'MASTER_CARD',
            preg_match('/^(9792|65)/', $number) === 1 => 'TROY',
            preg_match('/^3[47]/', $number) === 1 => 'AMERICAN_EXPRESS',
            default => null,
        };
    }
}
