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
    | SIPAY_SANDBOX=true uses the provisioning (test) environment. Configuration
    | is validated when the gateway is first used; run "php artisan cashier:doctor"
    | to check it. Merchant keys contain "$": single-quote them in .env.
    |
    */

    'sandbox' => env('SIPAY_SANDBOX', false),

    'app_id' => env('SIPAY_APP_ID'),

    'app_secret' => env('SIPAY_APP_SECRET'),

    'merchant_key' => env('SIPAY_MERCHANT_KEY'),

    // Leave empty: the provisioning or live host is picked from "sandbox".
    'base_url' => env('SIPAY_BASE_URL'),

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

    /*
    |--------------------------------------------------------------------------
    | Connections (several merchant accounts)
    |--------------------------------------------------------------------------
    |
    | Each connection overrides the settings above. Use it as "sipay:name":
    |
    |     $user->newSubscription('default', 'pro')->gateway('sipay:storeB')->create($method);
    |     Sipay::gateway('storeB')->installmentOptions(...);
    |
    | API calls are logged through cashier-core: set CASHIER_LOGGER to a log channel.
    |
    */

    'connections' => [
        // 'storeB' => [
        //     'app_id' => env('SIPAY_STOREB_APP_ID'),
        //     'app_secret' => env('SIPAY_STOREB_APP_SECRET'),
        //     'merchant_key' => env('SIPAY_STOREB_MERCHANT_KEY'),
        // ],
    ],

];
