<?php

namespace CashierSipay\Operations;

use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierSipay\Api\HashKey;
use CashierSipay\Api\Requests\PaymentPayload;
use CashierSipay\Api\Responses\CheckStatusResponse;
use CashierSipay\Api\Responses\PaymentResponse;
use CashierSipay\Api\SipayClient;
use CashierSipay\Exceptions\SipayApiException;
use CashierSipay\Mapping\ResultMapper;
use CashierSipay\SipayConfig;

/**
 * Off-session token charges, refunds and checkstatus lookups.
 *
 * Idempotency: our key is the invoice_id. Sipay rejects a reused invoice_id (status 3), which
 * the mapper reports as Unknown so the engine reconciles it through checkstatus.
 */
final class Payments
{
    public function __construct(
        private SipayConfig $config,
        private SipayClient $client,
        private HashKey $hash,
        private PaymentPayload $payload,
        private ResultMapper $mapper,
    ) {
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $body = $this->payload->make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->description, $request->installments)
            + ['card_token' => $request->card->token, 'card_program' => '']
            + $this->payload->cardHolder($request->customer, $request->card->customerReference);

        try {
            $response = $this->client->post('/api/payByCardTokenNonSecure', $body, PaymentResponse::class);
        } catch (SipayApiException $e) {
            return ChargeResult::unknown($request->idempotencyKey, $e->getMessage());
        }

        return $this->mapper->payment($request->idempotencyKey, $request->amount, $response);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $amount = $request->amount->toDecimalString(trimZeros: false);

        try {
            $response = $this->client->post('/api/refund', array_filter([
                'invoice_id' => $request->paymentIdempotencyKey,
                'amount' => $amount,
                'app_id' => $this->config->appId,
                'app_secret' => $this->config->appSecret,
                'merchant_key' => $this->config->merchantKey,
                'refund_transaction_id' => $request->idempotencyKey,
                'refund_web_hook_key' => $this->config->refundWebhookKey,
                'hash_key' => $this->hash->generate([$amount, $request->paymentIdempotencyKey, $this->config->merchantKey]),
            ], fn ($value) => $value !== null));
        } catch (SipayApiException $e) {
            return new RefundResult(false, $request->amount, failureMessage: $e->getMessage());
        }

        return $response->ok()
            ? new RefundResult(true, $request->amount, $response->get('ref_no') ?? $response->get('order_no'), raw: $response->toArray())
            : new RefundResult(false, $request->amount, null, (string) $response->statusCode(), $response->description(), $response->toArray());
    }

    public function find(PaymentLookup $lookup): ?ChargeResult
    {
        $invoiceId = (string) $lookup->idempotencyKey;

        $response = $this->client->post('/api/checkstatus', [
            'merchant_key' => $this->config->merchantKey,
            'invoice_id' => $invoiceId,
            'include_pending_status' => true,
            'hash_key' => $this->hash->generate([$invoiceId, $this->config->merchantKey]),
        ], CheckStatusResponse::class);

        return $this->mapper->status($invoiceId, $response, $lookup->expectedAmount);
    }
}
