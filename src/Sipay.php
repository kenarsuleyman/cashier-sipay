<?php

namespace CashierSipay;

use CashierCore\Cashier;
use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Typed access to the Sipay driver and its extras:
 *
 *     Sipay::gateway()->installmentOptions(Money::of(10000, 'TRY'), '450803');
 *     Sipay::gateway('storeB')->client()->is3d();
 */
final class Sipay
{
    /**
     * @param  string|null  $connection  a connection from config('cashier-sipay.connections')
     */
    public static function gateway(?string $connection = null): SipayGateway
    {
        $gateway = Cashier::gateway('sipay'.($connection !== null ? ":{$connection}" : ''));

        return $gateway instanceof SipayGateway
            ? $gateway
            : throw GatewayMisconfigured::invalid('sipay', 'the registered "sipay" driver is not '.SipayGateway::class.'.');
    }
}
