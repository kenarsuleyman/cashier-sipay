<?php

namespace CashierSipay\Mapping;

use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\Money;
use CashierSipay\Api\HashKey;
use CashierSipay\Api\Responses\CheckStatusResponse;
use CashierSipay\Api\Responses\PaymentResponse;
use CashierSipay\Api\Responses\SipayResponse;

/**
 * Sipay responses => cashier-core ChargeResults.
 */
final class ResultMapper
{
    /** Bank (ISO 8583) response codes after which the same card should not be retried. */
    public const HARD_BANK_CODES = ['03', '04', '07', '12', '14', '15', '33', '36', '38', '41', '43', '54', '57', '62'];

    public function __construct(private HashKey $hash)
    {
    }

    /**
     * A payment response.
     *
     * @throws InvalidGatewayRequest when Sipay rejected the request itself
     */
    public function payment(string $invoiceId, Money $amount, PaymentResponse $response): ChargeResult
    {
        if ($response->paid()) {
            $hash = $this->hash->decryptPayment($response->hashKey());

            if ($response->hashKey() !== null && (! $hash || $hash['invoice_id'] !== $invoiceId || $hash['status'] !== '1')) {
                // A success we cannot verify: reconcile it with checkstatus.
                return ChargeResult::unknown($invoiceId, 'Response hash_key mismatch.', $response->toArray());
            }

            return ChargeResult::succeeded($invoiceId, $response->orderId(), Money::fromDecimal($response->amount() ?? $amount->toDecimalString(), $amount->currency), null, $response->toArray());
        }

        if ($response->outcomeUnknown()) {
            return ChargeResult::unknown($invoiceId, $response->description() ?? 'Unknown outcome', $response->toArray());
        }

        if ($response->needs3ds()) {
            return ChargeResult::requiresAction($invoiceId, (string) $response->statusCode(), $response->description(), $response->toArray());
        }

        if ($response->declined()) {
            return ChargeResult::failed($invoiceId, $response->failureCode(), $response->failureMessage(), $this->declineType($response->bankCode()), $response->orderId(), $response->toArray());
        }

        if ($response->hardDecline() || $response->softDecline()) {
            return ChargeResult::failed($invoiceId, (string) $response->statusCode(), $response->failureMessage(),
                $response->hardDecline() ? DeclineType::Hard : DeclineType::Soft, null, $response->toArray());
        }

        throw $this->invalidRequest($response);
    }

    /**
     * A checkstatus response; null when Sipay has no order for the invoice id.
     */
    public function status(string $invoiceId, CheckStatusResponse $response, ?Money $expected = null): ?ChargeResult
    {
        if ($response->notFound()) {
            return null;
        }

        if ($response->pending()) {
            return ChargeResult::unknown($invoiceId, 'Order not yet processed.', $response->toArray());
        }

        if ($response->completed()) {
            $amount = $response->amount();

            return ChargeResult::succeeded($invoiceId, $response->orderId(),
                $amount !== null ? Money::fromDecimal($amount, $expected?->currency ?? 'TRY') : $expected, null, $response->toArray());
        }

        if ($response->ok()) {
            return ChargeResult::failed($invoiceId, $response->bankCode() ?? 'failed', $response->reason(),
                $this->declineType($response->bankCode()), $response->orderId(), $response->toArray());
        }

        throw $this->invalidRequest($response);
    }

    public function declineType(?string $bankCode): DeclineType
    {
        return in_array(str_pad((string) $bankCode, 2, '0', STR_PAD_LEFT), self::HARD_BANK_CODES, true) ? DeclineType::Hard : DeclineType::Soft;
    }

    public function withSavedCard(ChargeResult $result, CardToken $card): ChargeResult
    {
        return ChargeResult::succeeded($result->idempotencyKey, $result->gatewayPaymentId, $result->charged, $card, $result->raw);
    }

    public function invalidRequest(SipayResponse $response): InvalidGatewayRequest
    {
        return InvalidGatewayRequest::fromResponse('sipay', $response->statusCode() ? (string) $response->statusCode() : null,
            $response->description(), $response->toArray());
    }
}
