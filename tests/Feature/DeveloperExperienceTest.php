<?php

namespace CashierSipay\Tests\Feature;

use CashierCore\Cashier;
use CashierCore\Events\GatewayCalled;
use CashierCore\Exceptions\GatewayMisconfigured;
use CashierCore\Models\Payment;
use CashierSipay\Sipay;
use CashierSipay\SipayConfig;
use CashierSipay\SipayGateway;
use CashierSipay\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class DeveloperExperienceTest extends TestCase
{
    protected const KEYS = ['app_id' => 'id', 'app_secret' => 'secret', 'merchant_key' => 'key'];

    public function test_sandbox_mode_picks_the_provisioning_host(): void
    {
        $config = SipayConfig::fromConfig(['sandbox' => true] + self::KEYS);

        $this->assertSame(SipayConfig::TEST_URL, $config->baseUrl);
        $this->assertSame(SipayConfig::LIVE_URL, SipayConfig::fromConfig(['sandbox' => false] + self::KEYS)->baseUrl);
    }

    public function test_credentials_are_required(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('set SIPAY_MERCHANT_KEY');

        SipayConfig::fromConfig(['sandbox' => true, 'app_id' => 'id', 'app_secret' => 'secret']);
    }

    public function test_the_test_host_is_refused_in_live_mode(): void
    {
        $this->expectException(GatewayMisconfigured::class);
        $this->expectExceptionMessage('while SIPAY_SANDBOX is false');

        SipayConfig::fromConfig(['sandbox' => false, 'base_url' => SipayConfig::TEST_URL] + self::KEYS);
    }

    public function test_connections_override_the_defaults_and_name_the_gateway(): void
    {
        config(['cashier-sipay.connections.storeB' => ['app_id' => 'store-b', 'merchant_key' => 'key-b']]);

        $storeB = Sipay::gateway('storeB');

        $this->assertInstanceOf(SipayGateway::class, $storeB);
        $this->assertSame('sipay:storeB', $storeB->name());
        $this->assertSame('store-b', $storeB->config()->appId);
        $this->assertSame('test-app-secret', $storeB->config()->appSecret);
        $this->assertSame(Cashier::gateway('sipay:storeB'), $storeB);
    }

    public function test_api_calls_are_reported_with_secrets_and_card_data_masked(): void
    {
        Event::fake([GatewayCalled::class]);
        $this->fakeSipay(['*/api/saveCard' => Http::response(['status_code' => 100, 'status_description' => 'Card saved successfully', 'card_token' => 'tok_1'])]);

        $this->createCustomer()->addPaymentMethod($this->card());

        Event::assertDispatched(GatewayCalled::class, fn (GatewayCalled $event) => $event->endpoint === '/api/token'
            && $event->request['app_secret'] === '***' && $event->response['data']['token'] === '***');

        Event::assertDispatched(GatewayCalled::class, fn (GatewayCalled $event) => $event->endpoint === '/api/saveCard'
            && $event->gateway === 'sipay'
            && $event->request['card_number'] === '***'
            && $event->request['merchant_key'] === '***'
            && $event->request['card_holder_name'] === 'Ahmet Yilmaz');
    }

    public function test_3ds_keeps_the_saved_card_in_the_payment_state(): void
    {
        $this->fakeSipay([
            '*/api/saveCard' => Http::response(['status_code' => 100, 'status_description' => 'Card saved successfully', 'card_token' => 'tok_1']),
            '*/api/payByCardToken' => Http::response('<html><form id="3dsForm"></form></html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $payment = $this->createCustomer()->pay(5000, ['card' => $this->card(), 'save_card' => true])->payment();
        $state = Payment::find($payment->id)->gateway_state;

        $this->assertSame('3ds', $state['flow']);
        $this->assertSame('tok_1', $state['savedCard']['token']);
        $this->assertSame('4509', $state['savedCard']['lastFour']);
        $this->assertSame($payment->idempotency_key, $payment->gateway_reference);
    }

    public function test_doctor_checks_credentials_and_allowed_flows(): void
    {
        $this->fakeSipay([]);

        $this->artisan('cashier:doctor', ['--gateway' => ['sipay']])
            ->expectsOutputToContain('API: token issued')
            ->expectsOutputToContain('payment flows: is_3d=1')
            ->assertSuccessful();
    }

    public function test_doctor_fails_for_3d_only_merchants(): void
    {
        Http::fake(['*/api/token' => Http::response(['status_code' => 100, 'data' => ['token' => 'jwt', 'is_3d' => 2]])]);

        $this->artisan('cashier:doctor', ['--gateway' => ['sipay']])
            ->expectsOutputToContain('is_3d=2: the merchant is 3D-only')
            ->assertFailed();
    }
}
