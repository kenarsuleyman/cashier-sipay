<?php

namespace CashierSipay\Api\Responses;

/**
 * Response of /api/checkstatus (by invoice_id).
 */
class CheckStatusResponse extends SipayResponse
{
    /** Verified: 32 (and 31) mean no order exists for the invoice id. */
    public function notFound(): bool
    {
        return in_array($this->statusCode(), [31, 32], true);
    }

    public function pending(): bool
    {
        return $this->statusCode() === 69 || $this->get('transaction_status') === 'Pending';
    }

    public function completed(): bool
    {
        return $this->ok() && $this->get('transaction_status') === 'Completed';
    }

    public function amount(): ?string
    {
        $amount = $this->get('transaction_amount') ?? $this->get('product_price');

        return $amount !== null ? (string) $amount : null;
    }

    public function orderId(): ?string
    {
        return $this->get('order_id');
    }

    public function bankCode(): ?string
    {
        $code = $this->get('bank_status_code');

        return $code !== null ? (string) $code : null;
    }

    public function reason(): string
    {
        return (string) ($this->get('reason') ?? $this->get('message') ?? 'Payment failed');
    }
}
