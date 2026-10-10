<?php

namespace CashierSipay\Tests\Feature;

use CashierCore\Billing\BillingRunner;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Models\Payment;
use CashierSipay\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

class SipayGatewayTest extends TestCase
{
    protected function savedCard(): array
    {
        return ['*/api/saveCard' => Http::response(['status_code' => 100, 'status_description' => 'Card saved successfully', 'card_token' => 'tok_1'])];
    }

    public function test_save_card_with_the_verified_hash_order_and_charge_renewals(): void
    {
        $this->fakeSipay($this->savedCard() + [
            '*/api/payByCardTokenNonSecure' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
        ]);

        $user = $this->createCustomer();
        $method = $user->addPaymentMethod($this->card());

        $this->assertSame('tok_1', $method->token);
        $this->assertSame('VISA', $method->brand);
        $this->assertSame((string) $user->cashierCustomer()->id, $user->cashierCustomer()->reference);

        $subscription = $user->newSubscription('default', 'basic-monthly')->create();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);

        Http::assertSent(function (Request $request) use ($user) {
            if (! str_ends_with($request->url(), '/api/saveCard')) {
                return false;
            }

            $this->assertSame('Bearer jwt-token', $request->header('Authorization')[0]);
            $this->assertSame('5350000000', $request['customer_phone']);
            $this->assertSame(
                implode('|', [self::MERCHANT_KEY, $user->cashierCustomer()->id, 'Ahmet Yilmaz', '4508034508034509', '12', $request['expiry_year']]),
                $this->hash()->decrypt($request['hash_key']),
            );

            return true;
        });

        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/api/payByCardTokenNonSecure')) {
                return false;
            }

            $invoiceId = Payment::first()->idempotency_key;
            $this->assertSame($invoiceId, $request['invoice_id']);
            $this->assertSame('100.50', $request['total']);
            $this->assertIsArray($request['items']);
            $this->assertSame('100.50', $request['items'][0]['price']);
            $this->assertSame('tok_1', $request['card_token']);
            $this->assertSame("100.50|1|TRY|".self::MERCHANT_KEY."|{$invoiceId}", $this->hash()->decrypt($request['hash_key']));

            return true;
        });

        // The token is fetched once and cached.
        Http::assertSentCount(3);
    }

    public static function declines(): array
    {
        return [
            'insufficient funds (bank 51)' => [41, '51', DeclineType::Soft],
            'expired card (bank 54)' => [41, '54', DeclineType::Hard],
            'blocked card' => [44, null, DeclineType::Hard],
        ];
    }

    #[DataProvider('declines')]
    public function test_declines(int $status, ?string $bankCode, DeclineType $type): void
    {
        $this->fakeSipay($this->savedCard() + [
            '*/api/payByCardTokenNonSecure' => Http::response(['status_code' => $status, 'status_description' => 'Payment failed', 'data' => [
                'payment_status' => 0, 'original_bank_error_code' => $bankCode, 'original_bank_error_description' => 'Declined',
            ]]),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame($type, $e->payment->decline_type);
        }
    }

    public function test_a_tampered_success_is_reconciled_through_checkstatus(): void
    {
        $this->fakeSipay($this->savedCard() + [
            '*/api/payByCardTokenNonSecure' => function (Request $request) {
                $response = $this->paidResponse($request['invoice_id'], $request['total']);
                $response['data']['hash_key'] = $this->hash()->generate(['1', '1.00', 'someone-else', 'VP9', 'TRY']);

                return Http::response($response);
            },
            '*/api/checkstatus' => fn (Request $request) => Http::response([
                'status_code' => 100, 'transaction_status' => 'Completed', 'order_id' => 'VP123', 'transaction_amount' => 50, 'invoice_id' => $request['invoice_id'],
            ]),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(3));
        app(BillingRunner::class)->run();

        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame('VP123', $payment->fresh()->gateway_payment_id);
    }

    public function test_timeouts_are_unknown_and_unknown_invoices_are_not_found(): void
    {
        $this->fakeSipay($this->savedCard() + [
            '*/api/payByCardTokenNonSecure' => Http::response('<html>Gateway Timeout</html>', 504),
            '*/api/checkstatus' => Http::response(['status_code' => 32, 'status_description' => 'Geçersiz fatura kimliği', 'transaction_status' => 'Failed']),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());

        try {
            $user->charge(5000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        Carbon::setTestNow(now()->addMinutes(16));
        app(BillingRunner::class)->run();

        $this->assertSame('no_record', $payment->fresh()->failure_code);
    }

    public function test_rejected_requests_throw(): void
    {
        $this->fakeSipay(['*/api/saveCard' => Http::response(['status_code' => 94, 'status_description' => 'Hash key does not match card number', 'card_token' => ''])]);

        $this->expectException(InvalidGatewayRequest::class);

        $this->createCustomer()->addPaymentMethod($this->card());
    }

    public function test_3ds_subscription_checkout_saves_the_card_first_and_confirms_with_checkstatus(): void
    {
        $this->fakeSipay($this->savedCard() + [
            '*/api/payByCardToken' => Http::response('<html><form id="3dsForm" action="https://bank.test"></form><script>document.getElementById("3dsForm").submit()</script></html>', 200, ['Content-Type' => 'text/html']),
            '*/api/checkstatus' => fn (Request $request) => Http::response([
                'status_code' => 100, 'transaction_status' => 'Completed', 'order_id' => 'VP3D', 'transaction_amount' => 100.5, 'invoice_id' => $request['invoice_id'],
            ]),
            '*/api/payByCardTokenNonSecure' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
        ]);

        $user = $this->createCustomer();
        $checkout = $user->newSubscription('default', 'basic-monthly')->checkout(['card' => $this->card(), 'success_url' => 'https://shop.test/welcome']);

        $this->assertStringContainsString('3dsForm', $checkout->toResponse(request())->getContent());
        $payment = $checkout->payment();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/payByCardToken')
            && $request['card_token'] === 'tok_1'
            && is_string($request['items']) && json_decode($request['items'], true)[0]['price'] === '100.50'
            && $request['return_url'] === route('cashier.callback', ['sipay', $payment->id])
            && $request['response_method'] === 'POST');

        // Sipay posts the result to the return URL.
        $this->post(route('cashier.callback', ['sipay', $payment->id]), [
            'status' => 1, 'invoice_id' => $payment->idempotency_key, 'order_id' => 'VP3D',
            'hash_key' => $this->hash()->generate(['1', '100.50', $payment->idempotency_key, 'VP3D', 'TRY']),
        ])->assertRedirect('https://shop.test/welcome?payment='.$payment->id.'&success=1');

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame('tok_1', $subscription->paymentMethod->token);

        // Renewal off-session with the saved token.
        Carbon::setTestNow(now()->addMonth()->addMinute());
        app(BillingRunner::class)->run();
        $this->assertTrue($subscription->invoices()->first()->isPaid());
    }

    public function test_forged_callbacks_are_rejected(): void
    {
        $this->fakeSipay(['*/api/paySmart3D' => Http::response('<html><form></form></html>', 200, ['Content-Type' => 'text/html'])]);

        $user = $this->createCustomer();
        $payment = $user->pay(5000, ['card' => $this->card()])->payment();

        $this->post(route('cashier.callback', ['sipay', $payment->id]), [
            'status' => 1, 'invoice_id' => $payment->idempotency_key,
            'hash_key' => (new \CashierSipay\Sipay\HashKey('wrong-secret'))->generate(['1', '50.00', $payment->idempotency_key, 'VP', 'TRY']),
        ]);

        $this->assertSame('invalid_signature', $payment->fresh()->failure_code);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'checkstatus'));
    }

    public function test_hosted_payment_link(): void
    {
        $this->fakeSipay(['*/purchase/link' => Http::response(['status' => true, 'status_code' => 100, 'link' => 'https://provisioning.sipay.com.tr/ccpayment/makepayment/VP1', 'order_id' => 'VP1'])]);

        $checkout = $this->createCustomer()->pay(5000, ['description' => 'Report']);

        $this->assertSame('https://provisioning.sipay.com.tr/ccpayment/makepayment/VP1', $checkout->url());
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/purchase/link')
            && json_decode($request['invoice'], true)['total'] === '50.00');
    }

    public function test_refunds_by_invoice_id(): void
    {
        $this->fakeSipay($this->savedCard() + [
            '*/api/payByCardTokenNonSecure' => fn (Request $request) => Http::response($this->paidResponse($request['invoice_id'], $request['total'])),
            '*/api/refund' => Http::response(['status_code' => 100, 'status_description' => 'Refund completed successfully', 'order_no' => 'VP123', 'ref_no' => 'R1']),
        ]);

        $user = $this->createCustomer();
        $user->addPaymentMethod($this->card());
        $payment = $user->charge(10000);

        $this->assertTrue($payment->refund(2500)->isSucceeded());

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/refund')
            && $request['invoice_id'] === $payment->idempotency_key
            && $request['amount'] === '25.00'
            && $this->hash()->decrypt($request['hash_key']) === '25.00|'.$payment->idempotency_key.'|'.self::MERCHANT_KEY);
    }

    public function test_webhooks_are_verified_with_hash_key(): void
    {
        $user = $this->createCustomer();
        $payment = Payment::create([
            'billable_type' => $user->getMorphClass(), 'billable_id' => $user->id, 'gateway' => 'sipay',
            'idempotency_key' => 'ck_webhook', 'amount' => 5000, 'currency' => 'TRY', 'status' => PaymentStatus::Processing,
        ]);

        $payload = ['invoice_id' => 'ck_webhook', 'order_id' => 'VPW', 'status' => 'Completed', 'payment_status' => 1, 'sipay_status' => 1];

        $this->post(route('cashier.webhook', 'sipay'), $payload + ['hash_key' => (new \CashierSipay\Sipay\HashKey('wrong'))->generate(['1', '50', 'ck_webhook', 'VPW', 'TRY'])])
            ->assertForbidden();

        $this->post(route('cashier.webhook', 'sipay'), $payload + ['hash_key' => $this->hash()->generate(['1', '50.00', 'ck_webhook', 'VPW', 'TRY'])])
            ->assertOk();

        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_token_is_refreshed_after_401(): void
    {
        $calls = 0;

        Http::fake([
            '*/api/token' => function () use (&$calls) {
                $calls++;

                return Http::response(['status_code' => 100, 'data' => ['token' => 'jwt-'.$calls, 'is_3d' => 1]]);
            },
            '*/api/getCardTokens' => Http::sequence()
                ->push(['message' => 'Unauthenticated.'], 401)
                ->push(['status_code' => 99, 'status_description' => 'No Data Found', 'data' => []]),
        ]);

        $user = $this->createCustomer();
        $cards = app(\CashierSipay\SipayGateway::class)->listCards($user->cashierCustomerProfile());

        $this->assertSame([], $cards);
        $this->assertSame(2, $calls);
    }
}
