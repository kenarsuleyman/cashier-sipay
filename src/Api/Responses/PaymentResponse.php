<?php

namespace CashierSipay\Api\Responses;

/**
 * Response of paySmart2D / payByCardTokenNonSecure: status_code plus a "data" object with
 * payment_status, the order id and a hash_key ("status|total|invoice_id|order_id|currency").
 */
class PaymentResponse extends SipayResponse
{
    /** Status code for card declines; the bank's code is in original_bank_error_code. */
    public const PAYMENT_FAILED = 41;

    public const HARD_STATUS_CODES = [44, 60, 76, 77, 108, 119];

    public const SOFT_STATUS_CODES = [45, 46, 47, 48];

    /** Outcome unknown: the invoice may already be processed. */
    public const UNKNOWN_STATUS_CODES = [3, 69, 99, 117];

    /** The merchant may not pay without 3D Secure. */
    public const NEEDS_3DS_STATUS_CODES = [34];

    public function paid(): bool
    {
        return $this->ok() && (int) ($this->payload()['payment_status'] ?? 0) === 1;
    }

    /** A bank decline: status 41, or status 100 with payment_status 0. */
    public function declined(): bool
    {
        return $this->statusCode() === self::PAYMENT_FAILED || ($this->ok() && (int) ($this->payload()['payment_status'] ?? 1) === 0);
    }

    public function outcomeUnknown(): bool
    {
        return in_array($this->statusCode(), self::UNKNOWN_STATUS_CODES, true);
    }

    public function needs3ds(): bool
    {
        return in_array($this->statusCode(), self::NEEDS_3DS_STATUS_CODES, true);
    }

    public function hardDecline(): bool
    {
        return in_array($this->statusCode(), self::HARD_STATUS_CODES, true);
    }

    public function softDecline(): bool
    {
        return in_array($this->statusCode(), self::SOFT_STATUS_CODES, true);
    }

    public function hashKey(): ?string
    {
        return $this->payload()['hash_key'] ?? null;
    }

    public function orderId(): ?string
    {
        return $this->payload()['order_id'] ?? null;
    }

    public function amount(): ?string
    {
        $amount = $this->payload()['amount'] ?? null;

        return $amount !== null ? (string) $amount : null;
    }

    /** The bank's ISO 8583 code, e.g. "51". */
    public function bankCode(): ?string
    {
        $code = $this->payload()['original_bank_error_code'] ?? null;

        return $code !== null ? (string) $code : null;
    }

    public function failureCode(): string
    {
        return (string) ($this->bankCode() ?? $this->payload()['error_code'] ?? $this->statusCode());
    }

    public function failureMessage(): string
    {
        $data = $this->payload();

        return (string) ($data['original_bank_error_description'] ?? $data['error'] ?? $this->description() ?? 'The payment was declined.');
    }
}
