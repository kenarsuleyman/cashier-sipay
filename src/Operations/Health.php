<?php

namespace CashierSipay\Operations;

use CashierCore\Gateway\Data\HealthCheck;
use CashierSipay\Api\SipayClient;
use CashierSipay\SipayConfig;
use Throwable;

/**
 * cashier:doctor checks: configuration, credentials and which payment flows the merchant may use.
 */
final class Health
{
    public function __construct(private SipayConfig $config, private SipayClient $client)
    {
    }

    /**
     * @return list<HealthCheck>
     */
    public function check(): array
    {
        $checks = [HealthCheck::pass('configuration', ($this->config->sandbox ? 'sandbox' : 'live').", {$this->config->baseUrl}")];

        if ($this->config->sandbox) {
            $checks[] = HealthCheck::warn('environment', 'SIPAY_SANDBOX is on: payments go to the Sipay provisioning (test) environment.');
        }

        try {
            $this->client->forgetToken();
            $is3d = $this->client->is3d();
        } catch (Throwable $e) {
            return [...$checks, HealthCheck::fail('API', $e->getMessage())];
        }

        $checks[] = HealthCheck::pass('API', 'token issued, app id and secret accepted');

        // Renewals charge stored cards without 3D Secure (payByCardTokenNonSecure).
        $checks[] = match ($is3d) {
            0, 1 => HealthCheck::pass('payment flows', "is_3d={$is3d}: renewals without 3D Secure are allowed"),
            2 => HealthCheck::fail('payment flows', 'is_3d=2: the merchant is 3D-only, so renewals need the customer (ask Sipay to allow non-3D token payments)'),
            default => HealthCheck::fail('payment flows', "is_3d={$is3d}: only the hosted page is allowed; stored-card payments will fail"),
        };

        return $checks;
    }
}
