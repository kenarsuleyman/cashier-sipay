<?php

namespace CashierSipay;

use CashierCore\Cashier;
use Illuminate\Support\ServiceProvider;

class SipayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-sipay.php', 'cashier-sipay');

        // The default connection; others resolve through Cashier::gateway('sipay:name') / Sipay::gateway('name').
        $this->app->bind(SipayGateway::class, fn ($app) => SipayGateway::make(SipayConfig::fromConfig($app['config']['cashier-sipay'])));
    }

    public function boot(): void
    {
        Cashier::extend('sipay', fn ($app, ?string $connection = null) => $connection === null
            ? $app->make(SipayGateway::class)
            : SipayGateway::make(SipayConfig::fromConfig($app['config']['cashier-sipay'], $connection)));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-sipay.php' => $this->app->configPath('cashier-sipay.php'),
            ], 'cashier-sipay-config');
        }
    }
}
