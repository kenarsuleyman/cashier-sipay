<?php

namespace CashierSipay\Tests\Live;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierSipay\SipayGateway;
use CashierSipay\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;

/**
 * The Sipay driver against the provisioning (test) environment, through the cashier-core engine.
 *
 *   SIPAY_SANDBOX_APP_ID=... SIPAY_SANDBOX_APP_SECRET=... SIPAY_SANDBOX_MERCHANT_KEY=... vendor/bin/phpunit --group live
 *
 * The public test merchant from apidocs.sipay.com.tr (Getting Started) works. Calls are spaced out:
 * Sipay rate-limits card storage (status 40 / HTTP 429).
 */
#[Group('live')]
class LiveTest extends TestCase
{
    protected function setUp(): void
    {
        foreach (['SIPAY_SANDBOX_APP_ID', 'SIPAY_SANDBOX_APP_SECRET', 'SIPAY_SANDBOX_MERCHANT_KEY'] as $key) {
            if (! static::env($key)) {
                $this->markTestSkipped("Set {$key} to run the live Sipay provisioning tests.");
            }
        }

        parent::setUp();

        $this->assertStringStartsWith('https://provisioning.sipay.com.tr/', config('cashier-sipay.base_url'), 'The live suite only runs against the Sipay test environment.');
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.url', 'https://cashier-sipay.test');
        $app['config']->set('cashier-sipay.sandbox', true);
        $app['config']->set('cashier-sipay.app_id', static::env('SIPAY_SANDBOX_APP_ID'));
        $app['config']->set('cashier-sipay.app_secret', static::env('SIPAY_SANDBOX_APP_SECRET'));
        $app['config']->set('cashier-sipay.merchant_key', static::env('SIPAY_SANDBOX_MERCHANT_KEY'));
        $app['config']->set('cashier-sipay.base_url', 'https://provisioning.sipay.com.tr/ccpayment');
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10050, 'currency' => 'TRY', 'interval' => 'month'],
            'pro-monthly' => ['product' => 'pro', 'name' => 'Pro', 'amount' => 30000, 'currency' => 'TRY', 'interval' => 'month'],
        ]);
    }

    protected static function env(string $key): ?string
    {
        $value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

        return $value === false || $value === '' ? null : (string) $value;
    }

    protected function gateway(): SipayGateway
    {
        return app(SipayGateway::class);
    }

    protected function liveCustomer()
    {
        // Sipay customer numbers are scoped per merchant; the public test merchant is shared, so start high and random.
        $user = $this->createCustomer(['email' => 'cashier-sipay+'.Str::lower(Str::random(8)).'@example.com']);
        \DB::table('cashier_customers')->insert([
            'id' => random_int(100000, 9999999), 'billable_type' => $user->getMorphClass(), 'billable_id' => $user->id,
            'gateway' => 'sipay', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user;
    }

    protected function pause(): void
    {
        sleep(4);
    }

    public function test_token_and_installments(): void
    {
        $this->assertContains($this->gateway()->client()->is3d(), [0, 1]);

        $options = $this->gateway()->installmentOptions(Money::of(10000, 'TRY'), '450803');
        $this->assertNotEmpty($options);
        $this->assertArrayHasKey('installments_number', $options[0]);
    }

    public function test_saved_card_charge_lookup_refund_and_delete(): void
    {
        $user = $this->liveCustomer();

        $method = $user->addPaymentMethod($this->card('4508034508034509'));
        $this->assertNotEmpty($method->token);
        $this->pause();

        $this->assertCount(1, $this->gateway()->listCards($user->cashierCustomerProfile()));
        $this->pause();

        // The response hash_key is decrypted and verified.
        $payment = $user->charge(10050, options: ['description' => 'Live test']);
        $this->assertTrue($payment->isSucceeded());
        $this->assertStringStartsWith('VP', $payment->gateway_payment_id);
        $this->pause();

        $found = $this->gateway()->findPayment(PaymentLookup::byIdempotencyKey($payment->idempotency_key, $payment->money()));
        $this->assertTrue($found->successful());
        $this->assertSame(10050, $found->charged->amount);
        $this->assertNull($this->gateway()->findPayment(PaymentLookup::byIdempotencyKey('ck_never_sent_'.uniqid())));
        $this->pause();

        $this->assertTrue($payment->refund(2500)->isSucceeded());
        $this->pause();

        $user->deletePaymentMethod($method);
        $this->assertSame([], $this->gateway()->listCards($user->cashierCustomerProfile()));
    }

    public function test_insufficient_funds_amount_is_a_soft_decline(): void
    {
        $user = $this->liveCustomer();
        $user->addPaymentMethod($this->card('4508034508034509'));
        $this->pause();

        // Sipay test amounts: 51.00 = insufficient funds.
        try {
            $user->charge(5100);
            $this->fail('Expected a decline.');
        } catch (IncompletePayment $e) {
            $this->assertSame(DeclineType::Soft, $e->payment->decline_type);
            $this->assertNotNull($e->payment->failure_code);
        }
    }

    public function test_subscription_upgrade_and_renewal_in_the_test_environment(): void
    {
        $user = $this->liveCustomer();
        $user->addPaymentMethod($this->card('5406675406675403'));
        $this->pause();

        $subscription = $user->newSubscription('default', 'basic-monthly')->create();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->pause();

        Carbon::setTestNow(now()->addDays(10));
        $subscription->swapAndInvoice('pro-monthly');
        $this->assertTrue($subscription->invoices()->first()->isPaid());
        $this->pause();

        Carbon::setTestNow($subscription->fresh()->current_period_end->copy()->addMinute());
        app(BillingRunner::class)->run();

        $renewal = $subscription->invoices()->first();
        $this->assertSame('subscription_cycle', $renewal->billing_reason);
        $this->assertTrue($renewal->isPaid());
        $this->assertSame(30000, $renewal->amount_paid);
    }

    public function test_3ds_and_payment_link_start(): void
    {
        $user = $this->liveCustomer();

        $threeds = $user->pay(5000, ['card' => $this->card('4508034508034509')]);
        $this->assertStringContainsStringIgnoringCase('<form', $threeds->toResponse(request())->getContent());
        $this->pause();

        $link = $user->pay(5000, ['description' => 'Hosted page']);
        $this->assertStringStartsWith('https://provisioning.sipay.com.tr/', $link->url());
    }
}
