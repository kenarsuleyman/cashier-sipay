<?php

namespace CashierSipay\Tests;

use CashierCore\CashierServiceProvider;
use CashierCore\Gateway\Data\CardData;
use CashierSipay\Api\HashKey;
use CashierSipay\SipayServiceProvider;
use CashierSipay\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected const MERCHANT_KEY = '$2y$10$test.merchant.key';

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class, SipayServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');
        $app['config']->set('cashier.gateway', 'sipay');
        $app['config']->set('cashier-sipay.sandbox', true);
        $app['config']->set('cashier-sipay.app_id', 'test-app-id');
        $app['config']->set('cashier-sipay.app_secret', 'test-app-secret');
        $app['config']->set('cashier-sipay.merchant_key', self::MERCHANT_KEY);
        $app['config']->set('cashier-sipay.base_url', 'https://provisioning.sipay.com.tr/ccpayment');
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10050, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/kenarsuleyman/cashier-core/database/migrations');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function createCustomer(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.com',
            'phone' => '+905350000000',
            'identity_number' => '74300864791',
            'address' => 'Altunizade Mah. No: 3',
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'zip_code' => '34742',
        ], $attributes));
    }

    protected function card(string $number = '4508034508034509'): CardData
    {
        return new CardData($number, 'Ahmet Yilmaz', '12', (string) (now()->year + 3), '000');
    }

    protected function hash(): HashKey
    {
        return new HashKey('test-app-secret');
    }

    /**
     * The token endpoint, faked for every test.
     */
    protected function fakeSipay(array $routes): void
    {
        Http::fake(array_merge([
            '*/api/token' => Http::response(['status_code' => 100, 'status_description' => 'Successfully Generated token', 'data' => ['token' => 'jwt-token', 'is_3d' => 1, 'expires_at' => '2030-01-01 00:00:00']]),
        ], $routes));
    }

    /**
     * A successful payment response with a valid hash_key, like Sipay returns.
     */
    protected function paidResponse(string $invoiceId, string $total, string $orderId = 'VP123'): array
    {
        return [
            'status_code' => 100,
            'status_description' => 'Payment process successful',
            'data' => [
                'sipay_status' => 1, 'order_id' => $orderId, 'invoice_id' => $invoiceId, 'payment_status' => 1,
                'transaction_type' => 'Auth', 'amount' => (float) $total, 'error_code' => 100, 'error' => 'Başarılı',
                'hash_key' => $this->hash()->generate(['1', $total, $invoiceId, $orderId, 'TRY']),
            ],
        ];
    }
}
