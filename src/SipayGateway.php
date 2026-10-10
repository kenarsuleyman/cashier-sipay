<?php

namespace CashierSipay;

use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\SupportsInstallments;
use CashierCore\Contracts\UpdatesCards;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\WebhookType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierSipay\Exceptions\SipayApiException;
use CashierSipay\Sipay\HashKey;
use CashierSipay\Sipay\SipayClient;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Sipay driver for cashier-core.
 *
 * Idempotency: our idempotency key is the Sipay invoice_id. Sipay rejects a reused
 * invoice_id (status 3) and payments are looked up with /api/checkstatus.
 *
 * @see docs/feature-matrix.md for behaviour verified in the provisioning sandbox.
 */
class SipayGateway implements Gateway, SupportsInstallments, UpdatesCards
{
    /** Bank (ISO 8583) response codes after which the same card should not be retried. */
    protected const HARD_BANK_CODES = ['03', '04', '07', '12', '14', '15', '33', '36', '38', '41', '43', '54', '57', '62'];

    /** Sipay status codes for card declines. */
    protected const PAYMENT_FAILED = 41;

    protected const HARD_STATUS_CODES = [44, 60, 76, 77, 108, 119];

    protected const SOFT_STATUS_CODES = [45, 46, 47, 48];

    /** Outcome unknown: the invoice may already be processed. */
    protected const UNKNOWN_STATUS_CODES = [3, 69, 99, 117];

    /** The merchant may not pay without 3D Secure. */
    protected const NEEDS_3DS_STATUS_CODES = [34];

    public function __construct(protected SipayClient $client, protected HashKey $hash, protected string $merchantKey)
    {
    }

    public function name(): string
    {
        return 'sipay';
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
        $customerNumber = $this->customerNumber($customer);

        // Verified in the sandbox: the hash includes card_number (the docs omit it).
        $response = $this->client->post('/api/saveCard', [
            'merchant_key' => $this->merchantKey,
            'card_holder_name' => $card->holderName,
            'card_number' => $card->digits(),
            'expiry_month' => $card->expiryMonth,
            'expiry_year' => $card->expiryYear,
            'customer_number' => $customerNumber,
            'customer_name' => $customer->fullName(),
            'customer_email' => $customer->email,
            'customer_phone' => $this->phone($customer),
            'hash_key' => $this->hash->generate([$this->merchantKey, $customerNumber, $card->holderName, $card->digits(), $card->expiryMonth, $card->expiryYear]),
        ]);

        if (! $this->ok($response) || empty($response['card_token'])) {
            throw $this->invalidRequest($response);
        }

        return new CardToken(
            gateway: 'sipay',
            customerReference: $customerNumber,
            token: $response['card_token'],
            brand: $this->brand($card->digits()),
            lastFour: $card->lastFour(),
            expiryMonth: (int) $card->expiryMonth,
            expiryYear: (int) $card->expiryYear,
            bin: substr($card->digits(), 0, 6),
            alias: $card->alias,
        );
    }

    public function listCards(CustomerProfile $customer): array
    {
        $customerNumber = $this->customerNumber($customer);

        $response = $this->client->get('/api/getCardTokens', [
            'merchant_key' => $this->merchantKey,
            'customer_number' => $customerNumber,
        ]);

        if ((int) ($response['status_code'] ?? 0) === 99) {
            return []; // "No Data Found"
        }

        return array_map(function (array $card) use ($customerNumber) {
            $masked = (string) ($card['card_number'] ?? '');

            return new CardToken(
                gateway: 'sipay',
                customerReference: $customerNumber,
                token: $card['card_token'],
                brand: $this->brand($masked),
                lastFour: substr($masked, -4) ?: null,
                bin: substr($masked, 0, 6) ?: null,
                bankName: $card['card_issuer_bank'] ?? null,
            );
        }, $response['data'] ?? []);
    }

    public function deleteCard(CardToken $card): void
    {
        $response = $this->client->post('/api/deleteCard', [
            'merchant_key' => $this->merchantKey,
            'card_token' => $card->token,
            'customer_number' => $card->customerReference,
            'hash_key' => $this->hash->generate([$this->merchantKey, $card->customerReference, $card->token]),
        ]);

        if (! $this->ok($response)) {
            throw $this->invalidRequest($response);
        }
    }

    public function updateCard(CardToken $card, ?int $expiryMonth = null, ?int $expiryYear = null, ?string $holderName = null): CardToken
    {
        $response = $this->client->post('/api/editCard', array_filter([
            'merchant_key' => $this->merchantKey,
            'card_token' => $card->token,
            'customer_number' => $card->customerReference,
            'expiry_month' => $expiryMonth ?? $card->expiryMonth,
            'expiry_year' => $expiryYear ?? $card->expiryYear,
            'card_holder_name' => $holderName,
            'hash_key' => $this->hash->generate([$this->merchantKey, $card->customerReference, $card->token]),
        ], fn ($value) => $value !== null));

        if (! $this->ok($response)) {
            throw $this->invalidRequest($response);
        }

        // Sipay may issue a new token on edit.
        return new CardToken('sipay', $card->customerReference, $response['card_token'] ?? $card->token, $card->brand, $card->type, $card->lastFour,
            $expiryMonth ?? $card->expiryMonth, $expiryYear ?? $card->expiryYear, $card->bin, $card->bankName, $card->alias);
    }

    // --------------------------------------------------------------- charges

    public function charge(ChargeRequest $request): ChargeResult
    {
        $body = $this->paymentBody($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->description, $request->installments) + [
            'card_token' => $request->card->token,
            'customer_number' => $request->card->customerReference,
            'customer_name' => $request->customer->fullName(),
            'customer_email' => $request->customer->email,
            'customer_phone' => $this->phone($request->customer),
            'card_program' => '',
        ];

        try {
            $response = $this->client->post('/api/payByCardTokenNonSecure', $body);
        } catch (SipayApiException $e) {
            return ChargeResult::unknown($request->idempotencyKey, $e->getMessage());
        }

        return $this->result($request->idempotencyKey, $request->amount, $response);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        $body = array_merge(
            $this->paymentBody($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->description, $request->installments),
            ['return_url' => $request->returnUrl, 'cancel_url' => $request->returnUrl, 'response_method' => 'POST'],
        );

        if ($request->source === null) {
            return $this->paymentLink($request, $body);
        }

        $card = $request->source;

        // Save a raw card first, then pay with its token through 3DS (the PAN never crosses the redirect).
        if ($card instanceof CardData && $request->saveCard) {
            $card = $this->saveCard($request->customer, $card);
        }

        if ($card instanceof CardToken) {
            $body += [
                'card_token' => $card->token,
                'customer_number' => $card->customerReference,
                'customer_name' => $request->customer->fullName(),
                'customer_email' => $request->customer->email,
                'customer_phone' => $this->phone($request->customer),
            ];
            $path = '/api/payByCardToken';
            $reference = '3d|'.$request->idempotencyKey.'|'.($request->saveCard ? $card->token : '');

            // Verified in the sandbox: the 3D token endpoint json_decode()s items (a JSON string),
            // while payByCardTokenNonSecure requires a JSON array.
            $body['items'] = json_encode($body['items'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $body += [
                'cc_holder_name' => $card->holderName,
                'cc_no' => $card->digits(),
                'expiry_month' => $card->expiryMonth,
                'expiry_year' => $card->expiryYear,
                'cvv' => $card->cvc,
            ];
            $path = '/api/paySmart3D';
            $reference = '3d|'.$request->idempotencyKey.'|';
        }

        $html = $this->client->postForHtml($path, $body);

        return PendingAction::html($html, $reference);
    }

    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $reference = explode('|', (string) $context->gatewayReference);
        $savedToken = $reference[2] ?? '';

        // The return URL carries a hash_key: "status|total|invoice_id|order_id|currency".
        $hash = $this->hash->decryptPayment($callback->input('hash_key'));

        if (! $hash || $hash['invoice_id'] !== $context->idempotencyKey) {
            throw InvalidSignature::callback('sipay');
        }

        // Never trust the redirect alone: confirm with checkstatus.
        $result = $this->findPayment(PaymentLookup::byIdempotencyKey($context->idempotencyKey, $context->amount))
            ?? ChargeResult::failed($context->idempotencyKey, (string) $callback->input('status_code', 'failed'), (string) $callback->input('status_description', 'Payment not completed'), DeclineType::Authentication);

        if ($result->successful() && $savedToken !== '') {
            return ChargeResult::succeeded($result->idempotencyKey, $result->gatewayPaymentId, $result->charged, new CardToken(
                gateway: 'sipay',
                customerReference: $this->customerNumber($context->customer),
                token: $savedToken,
            ), $result->raw);
        }

        return $result;
    }

    // ---------------------------------------------------------------- refunds

    public function refund(RefundRequest $request): RefundResult
    {
        $amount = $request->amount->toDecimalString(trimZeros: false);

        try {
            $response = $this->client->post('/api/refund', array_filter([
                'invoice_id' => $request->paymentIdempotencyKey,
                'amount' => $amount,
                'app_id' => config('cashier-sipay.app_id'),
                'app_secret' => config('cashier-sipay.app_secret'),
                'merchant_key' => $this->merchantKey,
                'refund_transaction_id' => $request->idempotencyKey,
                'refund_web_hook_key' => config('cashier-sipay.webhooks.refund'),
                'hash_key' => $this->hash->generate([$amount, $request->paymentIdempotencyKey, $this->merchantKey]),
            ], fn ($value) => $value !== null));
        } catch (SipayApiException $e) {
            return new RefundResult(false, $request->amount, failureMessage: $e->getMessage());
        }

        return $this->ok($response)
            ? new RefundResult(true, $request->amount, $response['ref_no'] ?? $response['order_no'] ?? null, raw: $response)
            : new RefundResult(false, $request->amount, null, (string) ($response['status_code'] ?? ''), $response['status_description'] ?? null, $response);
    }

    // ----------------------------------------------------------------- lookup

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        $invoiceId = (string) $lookup->idempotencyKey;

        $response = $this->client->post('/api/checkstatus', [
            'merchant_key' => $this->merchantKey,
            'invoice_id' => $invoiceId,
            'include_pending_status' => true,
            'hash_key' => $this->hash->generate([$invoiceId, $this->merchantKey]),
        ]);

        $status = (int) ($response['status_code'] ?? 0);

        if ($status === 32 || $status === 31) {
            return null; // no order for this invoice id
        }

        if ($status === 69 || ($response['transaction_status'] ?? '') === 'Pending') {
            return ChargeResult::unknown($invoiceId, 'Order not yet processed.', $response);
        }

        if ($status === 100 && ($response['transaction_status'] ?? '') === 'Completed') {
            $amount = $response['transaction_amount'] ?? $response['product_price'] ?? null;

            return ChargeResult::succeeded($invoiceId, $response['order_id'] ?? null,
                $amount !== null ? Money::fromDecimal($amount, $lookup->expectedAmount?->currency ?? 'TRY') : $lookup->expectedAmount, null, $response);
        }

        if ($status === 100) {
            return ChargeResult::failed($invoiceId, (string) ($response['bank_status_code'] ?? 'failed'), $response['reason'] ?? $response['message'] ?? 'Payment failed',
                $this->bankDeclineType($response['bank_status_code'] ?? null), $response['order_id'] ?? null, $response);
        }

        throw $this->invalidRequest($response);
    }

    // ---------------------------------------------------------------- webhooks

    public function parseWebhook(Request $request): WebhookEvent
    {
        $payload = $request->all();

        if ($payload === [] && $request->getContent()) {
            $payload = (array) json_decode($request->getContent(), true);
        }

        $invoiceId = (string) ($payload['invoice_id'] ?? '');
        $decrypted = $this->hash->decrypt($payload['hash_key'] ?? null);

        // Every signed Sipay webhook hash contains the invoice id.
        if ($invoiceId === '' || $decrypted === null || ! in_array($invoiceId, explode('|', $decrypted), true)) {
            throw InvalidSignature::webhook('sipay');
        }

        $type = match (true) {
            str_contains((string) ($payload['action'] ?? $payload['current_trx_status'] ?? ''), 'Chargeback') => WebhookType::Chargeback,
            isset($payload['ref_no']) && ! isset($payload['sipay_status']) => WebhookType::Refunded,
            ($payload['status'] ?? '') === 'Completed' || (string) ($payload['payment_status'] ?? '') === '1' => WebhookType::PaymentSucceeded,
            default => WebhookType::PaymentFailed,
        };

        return new WebhookEvent($type, $payload['order_id'] ?? $payload['order_no'] ?? null, $invoiceId, null, $payload);
    }

    // ----------------------------------------------------------------- extras

    public function installmentOptions(Money $amount, ?string $bin = null): array
    {
        $response = $this->client->post('/api/getpos', array_filter([
            'credit_card' => $bin,
            'amount' => $amount->toDecimalString(trimZeros: false),
            'currency_code' => $amount->currency,
            'merchant_key' => $this->merchantKey,
        ]));

        return $this->ok($response) ? ($response['data'] ?? []) : throw $this->invalidRequest($response);
    }

    public function client(): SipayClient
    {
        return $this->client;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * @param  list<LineItem>  $items
     */
    protected function paymentBody(Money $amount, CustomerProfile $customer, array $items, string $invoiceId, string $description, int $installments): array
    {
        $total = $amount->toDecimalString(trimZeros: false);
        $address = $customer->billingAddress;

        return array_filter([
            'merchant_key' => $this->merchantKey,
            'invoice_id' => $invoiceId,
            'invoice_description' => Str::limit($description, 200, ''),
            'total' => $total,
            'currency_code' => $amount->currency,
            'installments_number' => $installments,
            'name' => $customer->firstName,
            'surname' => $customer->lastName,
            // Verified in the sandbox: items must be a JSON array, not a JSON string.
            'items' => array_map(fn (LineItem $item) => [
                'name' => Str::limit($item->name, 100, ''),
                'price' => $item->amount->toDecimalString(trimZeros: false),
                'quantity' => 1,
                'description' => Str::limit($item->name, 100, ''),
            ], $items),
            'bill_address1' => $address->line1,
            'bill_address2' => $address->line2,
            'bill_city' => $address->city,
            'bill_postcode' => $address->zipCode,
            'bill_country' => $address->country,
            'bill_email' => $customer->email,
            'bill_phone' => $this->phone($customer),
            'ip' => $customer->ip ?? '127.0.0.1',
            'order_type' => 0,
            'cancel_url' => url('/'),
            'return_url' => url('/'),
            'sale_web_hook_key' => config('cashier-sipay.webhooks.sale'),
            'hash_key' => $this->hash->generate([$total, $installments, $amount->currency, $this->merchantKey, $invoiceId]),
        ], fn ($value) => $value !== null && $value !== '');
    }

    protected function paymentLink(OnSessionChargeRequest $request, array $body): PendingAction
    {
        $invoice = array_intersect_key($body, array_flip([
            'invoice_id', 'invoice_description', 'total', 'return_url', 'cancel_url', 'items',
            'bill_address1', 'bill_address2', 'bill_city', 'bill_postcode', 'bill_country', 'bill_email', 'bill_phone',
        ])) + ['response_method' => 'POST'];

        $response = $this->client->post('/purchase/link', array_filter([
            'merchant_key' => $this->merchantKey,
            'currency_code' => $request->amount->currency,
            'name' => $request->customer->firstName,
            'surname' => $request->customer->lastName,
            'bill_email' => $request->customer->email,
            'bill_phone' => $this->phone($request->customer),
            'order_type' => 0,
            'sale_web_hook_key' => config('cashier-sipay.webhooks.sale'),
            'invoice' => json_encode($invoice, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]));

        if (! $this->ok($response) || empty($response['link'])) {
            throw $this->invalidRequest($response);
        }

        return PendingAction::redirect($response['link'], 'link|'.$request->idempotencyKey.'|', raw: $response);
    }

    /**
     * Turn a payment response into a ChargeResult.
     */
    protected function result(string $invoiceId, Money $amount, array $response): ChargeResult
    {
        $status = (int) ($response['status_code'] ?? 0);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        if ($status === 100 && (int) ($data['payment_status'] ?? 0) === 1) {
            $hash = $this->hash->decryptPayment($data['hash_key'] ?? null);

            if (isset($data['hash_key']) && (! $hash || $hash['invoice_id'] !== $invoiceId || $hash['status'] !== '1')) {
                // A success we cannot verify: reconcile it with checkstatus.
                return ChargeResult::unknown($invoiceId, 'Response hash_key mismatch.', $response);
            }

            return ChargeResult::succeeded($invoiceId, $data['order_id'] ?? null, Money::fromDecimal($data['amount'] ?? $amount->toDecimalString(), $amount->currency), null, $response);
        }

        if (in_array($status, self::UNKNOWN_STATUS_CODES, true)) {
            return ChargeResult::unknown($invoiceId, $response['status_description'] ?? 'Unknown outcome', $response);
        }

        if (in_array($status, self::NEEDS_3DS_STATUS_CODES, true)) {
            return ChargeResult::requiresAction($invoiceId, (string) $status, $response['status_description'] ?? null, $response);
        }

        $message = $data['original_bank_error_description'] ?? $data['error'] ?? $response['status_description'] ?? 'The payment was declined.';
        $bankCode = $data['original_bank_error_code'] ?? null;

        if ($status === self::PAYMENT_FAILED || ($status === 100 && (int) ($data['payment_status'] ?? 1) === 0)) {
            return ChargeResult::failed($invoiceId, (string) ($bankCode ?? $data['error_code'] ?? $status), $message, $this->bankDeclineType($bankCode), $data['order_id'] ?? null, $response);
        }

        if (in_array($status, self::HARD_STATUS_CODES, true)) {
            return ChargeResult::failed($invoiceId, (string) $status, $message, DeclineType::Hard, null, $response);
        }

        if (in_array($status, self::SOFT_STATUS_CODES, true)) {
            return ChargeResult::failed($invoiceId, (string) $status, $message, DeclineType::Soft, null, $response);
        }

        throw $this->invalidRequest($response);
    }

    protected function bankDeclineType(?string $code): DeclineType
    {
        return in_array(str_pad((string) $code, 2, '0', STR_PAD_LEFT), self::HARD_BANK_CODES, true) ? DeclineType::Hard : DeclineType::Soft;
    }

    protected function ok(array $response): bool
    {
        return (int) ($response['status_code'] ?? 0) === 100;
    }

    protected function invalidRequest(array $response): InvalidGatewayRequest
    {
        return InvalidGatewayRequest::fromResponse('sipay', isset($response['status_code']) ? (string) $response['status_code'] : null,
            $response['status_description'] ?? $response['message'] ?? null, $response);
    }

    /**
     * Sipay customer_number must be an integer: the local cashier_customers id.
     */
    protected function customerNumber(CustomerProfile $customer): string
    {
        return (string) ($customer->gatewayReference ?? $customer->customerId
            ?? throw new InvalidGatewayRequest('Sipay needs a customer number (cashier customer id).'));
    }

    /**
     * Sipay expects the national number without "+90" (e.g. 5350000000).
     */
    protected function phone(CustomerProfile $customer): string
    {
        $digits = preg_replace('/\D/', '', (string) $customer->phone);

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    protected function brand(string $number): ?string
    {
        return match (true) {
            str_starts_with($number, '4') => 'VISA',
            preg_match('/^(5[1-5]|2[2-7])/', $number) === 1 => 'MASTER_CARD',
            preg_match('/^(9792|65)/', $number) === 1 => 'TROY',
            preg_match('/^3[47]/', $number) === 1 => 'AMERICAN_EXPRESS',
            default => null,
        };
    }
}
