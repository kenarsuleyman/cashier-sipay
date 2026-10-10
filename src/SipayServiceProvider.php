<?php

namespace CashierSipay;

use CashierCore\Cashier;
use CashierSipay\Sipay\HashKey;
use CashierSipay\Sipay\SipayClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

class SipayServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-sipay.php', 'cashier-sipay');

        $this->app->bind(SipayClient::class, function ($app) {
            $config = $app['config']['cashier-sipay'];

            return new SipayClient(
                $app->make(HttpFactory::class),
                $app['cache']->store(),
                (string) $config['app_id'],
                (string) $config['app_secret'],
                (string) $config['base_url'],
                [
                    'locale' => $config['locale'] ?? null,
                    'timeout' => $config['http']['timeout'] ?? 30,
                    'connect_timeout' => $config['http']['connect_timeout'] ?? 10,
                    'logger' => $config['logger'] ?? null,
                ],
            );
        });

        $this->app->bind(HashKey::class, fn ($app) => new HashKey((string) $app['config']['cashier-sipay.app_secret']));

        $this->app->bind(SipayGateway::class, fn ($app) => new SipayGateway(
            $app->make(SipayClient::class),
            $app->make(HashKey::class),
            (string) $app['config']['cashier-sipay.merchant_key'],
        ));
    }

    public function boot(): void
    {
        Cashier::extend('sipay', fn ($app) => $app->make(SipayGateway::class));

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier-sipay.php' => $this->app->configPath('cashier-sipay.php'),
            ], 'cashier-sipay-config');
        }
    }
}
