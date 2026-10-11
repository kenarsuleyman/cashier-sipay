<?php

namespace CashierSipay;

use CashierCore\Contracts\ChecksHealth;
use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\SupportsInstallments;
use CashierCore\Contracts\UpdatesCards;
use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierSipay\Api\HashKey;
use CashierSipay\Api\Requests\PaymentPayload;
use CashierSipay\Api\SipayClient;
use CashierSipay\Mapping\ResultMapper;
use CashierSipay\Operations\Cards;
use CashierSipay\Operations\Health;
use CashierSipay\Operations\OnSessionPayments;
use CashierSipay\Operations\Payments;
use CashierSipay\Operations\Webhooks;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;

/**
 * Sipay driver for cashier-core.
 *
 * This class only implements the contract; the work is done by the operations:
 * Cards (stored cards), Payments (token charges, refunds, checkstatus),
 * OnSessionPayments (3D Secure and the payment link) and Webhooks.
 *
 * Idempotency: our idempotency key is the Sipay invoice_id. Sipay rejects a reused
 * invoice_id (status 3) and payments are looked up with /api/checkstatus.
 *
 * @see docs/feature-matrix.md for behaviour verified in the provisioning sandbox.
 */
class SipayGateway implements ChecksHealth, Gateway, SupportsInstallments, UpdatesCards
{
    public function __construct(
        protected SipayConfig $config,
        protected SipayClient $client,
        protected Cards $cards,
        protected Payments $payments,
        protected OnSessionPayments $onSession,
        protected Webhooks $webhooks,
        protected Health $health,
    ) {
    }

    public static function make(SipayConfig $config, ?HttpFactory $http = null, ?Cache $cache = null): static
    {
        $client = new SipayClient($http ?? app(HttpFactory::class), $cache ?? app('cache')->store(), $config);
        $hash = new HashKey($config->appSecret);
        $mapper = new ResultMapper($hash);
        $payload = new PaymentPayload($config, $hash);
        $cards = new Cards($config, $client, $hash, $mapper);
        $payments = new Payments($config, $client, $hash, $payload, $mapper);

        return new static(
            $config,
            $client,
            $cards,
            $payments,
            new OnSessionPayments($client, $hash, $payload, $cards, $payments, $mapper),
            new Webhooks($hash),
            new Health($config, $client),
        );
    }

    public function name(): string
    {
        return $this->config->gateway;
    }

    public function config(): SipayConfig
    {
        return $this->config;
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            saveCardWithoutCharge: true,
            hostedCheckout: true,
            // purchase/link does not return a reusable card token.
            hostedCheckoutReturnsToken: false,
            partialRefunds: true,
            idempotentCharges: true,
            lookupByIdempotencyKey: true,
            signedWebhooks: true,
            refundCooldownSeconds: 30,
            currencies: ['TRY', 'USD', 'EUR'],
            minimumCharge: 100,
        );
    }

    // ----------------------------------------------------------------- cards

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        return $this->cards->save($customer, $card);
    }

    public function listCards(CustomerProfile $customer): array
    {
        return $this->cards->list($customer);
    }

    public function deleteCard(CardToken $card): void
    {
        $this->cards->delete($card);
    }

    public function updateCard(CardToken $card, ?int $expiryMonth = null, ?int $expiryYear = null, ?string $holderName = null): CardToken
    {
        return $this->cards->update($card, $expiryMonth, $expiryYear, $holderName);
    }

    // -------------------------------------------------------------- payments

    public function charge(ChargeRequest $request): ChargeResult
    {
        return $this->payments->charge($request);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        return $this->onSession->begin($request);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        return $this->onSession->complete($callback, $context);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return $this->payments->refund($request);
    }

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        return $this->payments->find($lookup);
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        return $this->webhooks->parse($request);
    }

    public function healthCheck(): array
    {
        return $this->health->check();
    }

    // ----------------------------------------------------------------- extras

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        $response = $this->client->post('/api/getpos', array_filter([
            'credit_card' => $bin,
            'amount' => $amount->toDecimalString(trimZeros: false),
            'currency_code' => $amount->currency,
            'merchant_key' => $this->config->merchantKey,
        ]));

        return $response->ok() ? $response->get('data', []) : throw (new ResultMapper(new HashKey($this->config->appSecret)))->invalidRequest($response);
    }

    public function client(): SipayClient
    {
        return $this->client;
    }
}
