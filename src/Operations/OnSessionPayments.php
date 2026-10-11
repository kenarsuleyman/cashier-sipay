<?php

namespace CashierSipay\Operations;

use CashierCore\Enums\DeclineType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierSipay\Api\HashKey;
use CashierSipay\Api\Requests\PaymentPayload;
use CashierSipay\Api\SipayClient;
use CashierSipay\Mapping\ResultMapper;
use CashierSipay\Support\CustomerFields;
use Illuminate\Http\Request;

/**
 * Payments the customer completes in the browser: 3D Secure (paySmart3D / payByCardToken)
 * and the hosted payment link (purchase/link).
 */
final class OnSessionPayments
{
    public const FLOW_3DS = '3ds';

    public const FLOW_LINK = 'link';

    public function __construct(
        private SipayClient $client,
        private HashKey $hash,
        private PaymentPayload $payload,
        private Cards $cards,
        private Payments $payments,
        private ResultMapper $mapper,
    ) {
    }

    public function begin(OnSessionChargeRequest $request): PendingAction
    {
        $body = array_merge(
            $this->payload->make($request->amount, $request->customer, $request->items, $request->idempotencyKey, $request->description, $request->installments),
            ['return_url' => $request->returnUrl, 'cancel_url' => $request->returnUrl, 'response_method' => 'POST'],
        );

        if ($request->source === null) {
            return $this->link($request, $body);
        }

        $card = $request->source;
        $state = ['flow' => self::FLOW_3DS];

        // Save a raw card first, then pay with its token through 3DS (the PAN never crosses the redirect).
        if ($card instanceof CardData && $request->saveCard) {
            $card = $this->cards->save($request->customer, $card);
        }

        if ($card instanceof CardToken) {
            if ($request->saveCard) {
                $state['savedCard'] = $card->toArray();
            }

            $body += ['card_token' => $card->token] + $this->payload->cardHolder($request->customer, $card->customerReference);

            // Verified in the sandbox: the 3D token endpoint json_decode()s items (a JSON string),
            // while payByCardTokenNonSecure requires a JSON array.
            $body['items'] = json_encode($body['items'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return PendingAction::html($this->client->postForHtml('/api/payByCardToken', $body), $request->idempotencyKey, state: $state);
        }

        $body += [
            'cc_holder_name' => $card->holderName,
            'cc_no' => $card->digits(),
            'expiry_month' => $card->expiryMonth,
            'expiry_year' => $card->expiryYear,
            'cvv' => $card->cvc,
        ];

        return PendingAction::html($this->client->postForHtml('/api/paySmart3D', $body), $request->idempotencyKey, state: $state);
    }

    public function complete(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        // The return URL carries a hash_key: "status|total|invoice_id|order_id|currency".
        $hash = $this->hash->decryptPayment($callback->input('hash_key'));

        if (! $hash || $hash['invoice_id'] !== $context->idempotencyKey) {
            throw InvalidSignature::callback('sipay');
        }

        // Never trust the redirect alone: confirm with checkstatus.
        $result = $this->payments->find(PaymentLookup::byIdempotencyKey($context->idempotencyKey, $context->amount))
            ?? ChargeResult::failed($context->idempotencyKey, (string) $callback->input('status_code', 'failed'),
                (string) $callback->input('status_description', 'Payment not completed'), DeclineType::Authentication);

        if ($result->successful() && ($saved = $context->state('savedCard'))) {
            return $this->mapper->withSavedCard($result, CardToken::fromArray($saved));
        }

        return $result;
    }

    private function link(OnSessionChargeRequest $request, array $body): PendingAction
    {
        $response = $this->client->post('/purchase/link', $this->payload->link($request->amount, $request->customer, $body));

        if (! $response->ok() || ! $response->get('link')) {
            throw $this->mapper->invalidRequest($response);
        }

        return PendingAction::redirect($response->get('link'), $request->idempotencyKey, raw: $response->toArray(), state: ['flow' => self::FLOW_LINK]);
    }
}
