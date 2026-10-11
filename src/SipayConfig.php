<?php

namespace CashierSipay;

use CashierCore\Exceptions\GatewayMisconfigured;

/**
 * Validated configuration of one Sipay connection (config/cashier-sipay.php).
 */
final readonly class SipayConfig
{
    public const TEST_URL = 'https://provisioning.sipay.com.tr/ccpayment';

    public const LIVE_URL = 'https://app.sipay.com.tr/ccpayment';

    public function __construct(
        /** "sipay", or "sipay:connection". */
        public string $gateway,
        public bool $sandbox,
        public string $appId,
        #[\SensitiveParameter] public string $appSecret,
        #[\SensitiveParameter] public string $merchantKey,
        public string $baseUrl,
        /** Webhook key names from the Sipay panel (API & Settings > Webhook), sent with each request. */
        public ?string $saleWebhookKey = null,
        public ?string $refundWebhookKey = null,
        public string $locale = 'tr',
        public int $timeout = 30,
        public int $connectTimeout = 10,
    ) {
    }

    /**
     * @param  array  $config  the "cashier-sipay" config array
     *
     * @throws GatewayMisconfigured
     */
    public static function fromConfig(array $config, ?string $connection = null): self
    {
        $gateway = 'sipay'.($connection !== null ? ":{$connection}" : '');

        if ($connection !== null) {
            $overrides = $config['connections'][$connection] ?? throw GatewayMisconfigured::unknownConnection('sipay', $connection);
            $config = array_replace_recursive($config, $overrides);
        }

        $sandbox = filter_var($config['sandbox'] ?? false, FILTER_VALIDATE_BOOL);
        $baseUrl = rtrim((string) ($config['base_url'] ?? '') ?: ($sandbox ? self::TEST_URL : self::LIVE_URL), '/');

        foreach (['app_id' => 'SIPAY_APP_ID', 'app_secret' => 'SIPAY_APP_SECRET', 'merchant_key' => 'SIPAY_MERCHANT_KEY'] as $key => $env) {
            if ((string) ($config[$key] ?? '') === '') {
                throw GatewayMisconfigured::invalid($gateway, "set {$env}.");
            }
        }

        if ($sandbox !== str_contains($baseUrl, 'provisioning.sipay.com.tr')) {
            throw GatewayMisconfigured::invalid($gateway, $sandbox
                ? 'SIPAY_SANDBOX is true, but the base URL is not the provisioning (test) host.'
                : 'the provisioning (test) host is configured while SIPAY_SANDBOX is false.');
        }

        return new self(
            gateway: $gateway,
            sandbox: $sandbox,
            appId: (string) $config['app_id'],
            appSecret: (string) $config['app_secret'],
            merchantKey: (string) $config['merchant_key'],
            baseUrl: $baseUrl,
            saleWebhookKey: ($config['webhooks']['sale'] ?? '') ?: null,
            refundWebhookKey: ($config['webhooks']['refund'] ?? '') ?: null,
            locale: (string) ($config['locale'] ?? 'tr'),
            timeout: (int) ($config['http']['timeout'] ?? 30),
            connectTimeout: (int) ($config['http']['connect_timeout'] ?? 10),
        );
    }
}
