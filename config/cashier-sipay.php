<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sipay Credentials
    |--------------------------------------------------------------------------
    |
    | From the merchant panel: Settings > Integration & API. Set
    | CASHIER_GATEWAY=sipay to make Sipay the default cashier-core gateway.
    |
    */

    'app_id' => env('SIPAY_APP_ID'),

    'app_secret' => env('SIPAY_APP_SECRET'),

    'merchant_key' => env('SIPAY_MERCHANT_KEY'),

    // Test: https://provisioning.sipay.com.tr/ccpayment  Live: https://app.sipay.com.tr/ccpayment
    'base_url' => env('SIPAY_BASE_URL', 'https://provisioning.sipay.com.tr/ccpayment'),

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Register https://your-app.com/cashier/webhook/sipay in the merchant panel
    | (API & Settings > Webhook) and put the key names here; they are sent with
    | every payment / refund so Sipay knows which URL to call. Optional.
    |
    */

    'webhooks' => [
        'sale' => env('SIPAY_SALE_WEBHOOK_KEY'),
        'refund' => env('SIPAY_REFUND_WEBHOOK_KEY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Defaults
    |--------------------------------------------------------------------------
    */

    'locale' => env('SIPAY_LOCALE', 'tr'),

    'http' => [
        'timeout' => env('SIPAY_HTTP_TIMEOUT', 30),
        'connect_timeout' => env('SIPAY_HTTP_CONNECT_TIMEOUT', 10),
    ],

    'logger' => env('SIPAY_LOGGER'),

];
