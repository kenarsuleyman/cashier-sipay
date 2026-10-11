<?php

namespace CashierSipay\Operations;

use CashierCore\Enums\WebhookType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierSipay\Api\HashKey;
use Illuminate\Http\Request;

/**
 * Sale, refund and chargeback webhooks, verified by decrypting their hash_key.
 */
final class Webhooks
{
    public function __construct(private HashKey $hash)
    {
    }

    public function parse(Request $request): WebhookEvent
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
}
