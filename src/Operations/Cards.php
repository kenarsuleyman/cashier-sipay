<?php

namespace CashierSipay\Operations;

use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierSipay\Api\HashKey;
use CashierSipay\Api\Responses\SipayResponse;
use CashierSipay\Api\SipayClient;
use CashierSipay\Mapping\ResultMapper;
use CashierSipay\SipayConfig;
use CashierSipay\Support\CustomerFields;

/**
 * Stored cards: tokens belong to a customer_number (the local cashier_customers id).
 */
final class Cards
{
    public function __construct(
        private SipayConfig $config,
        private SipayClient $client,
        private HashKey $hash,
        private ResultMapper $mapper,
    ) {
    }

    public function save(CustomerProfile $customer, CardData $card): CardToken
    {
        $customerNumber = CustomerFields::customerNumber($customer);

        // Verified in the sandbox: the hash includes card_number (the docs omit it).
        $response = $this->client->post('/api/saveCard', [
            'merchant_key' => $this->config->merchantKey,
            'card_holder_name' => $card->holderName,
            'card_number' => $card->digits(),
            'expiry_month' => $card->expiryMonth,
            'expiry_year' => $card->expiryYear,
            'customer_number' => $customerNumber,
            'customer_name' => $customer->fullName(),
            'customer_email' => $customer->email,
            'customer_phone' => CustomerFields::phone($customer),
            'hash_key' => $this->hash->generate([$this->config->merchantKey, $customerNumber, $card->holderName, $card->digits(), $card->expiryMonth, $card->expiryYear]),
        ]);

        if (! $response->ok() || ! $response->get('card_token')) {
            throw $this->mapper->invalidRequest($response);
        }

        return new CardToken(
            gateway: $this->config->gateway,
            customerReference: $customerNumber,
            token: (string) $response->get('card_token'),
            brand: CustomerFields::brand($card->digits()),
            lastFour: $card->lastFour(),
            expiryMonth: (int) $card->expiryMonth,
            expiryYear: (int) $card->expiryYear,
            bin: substr($card->digits(), 0, 6),
            alias: $card->alias,
        );
    }

    /**
     * @return list<CardToken>
     */
    public function list(CustomerProfile $customer): array
    {
        $customerNumber = CustomerFields::customerNumber($customer);

        $response = $this->client->get('/api/getCardTokens', [
            'merchant_key' => $this->config->merchantKey,
            'customer_number' => $customerNumber,
        ]);

        if ($response->statusCode() === 99) {
            return []; // "No Data Found"
        }

        return array_map(function (array $card) use ($customerNumber) {
            $masked = (string) ($card['card_number'] ?? '');

            return new CardToken(
                gateway: $this->config->gateway,
                customerReference: $customerNumber,
                token: $card['card_token'],
                brand: CustomerFields::brand($masked),
                lastFour: substr($masked, -4) ?: null,
                bin: substr($masked, 0, 6) ?: null,
                bankName: $card['card_issuer_bank'] ?? null,
            );
        }, $response->get('data', []));
    }

    public function delete(CardToken $card): void
    {
        $this->expectOk($this->client->post('/api/deleteCard', [
            'merchant_key' => $this->config->merchantKey,
            'card_token' => $card->token,
            'customer_number' => $card->customerReference,
            'hash_key' => $this->hash->generate([$this->config->merchantKey, $card->customerReference, $card->token]),
        ]));
    }

    public function update(CardToken $card, ?int $expiryMonth, ?int $expiryYear, ?string $holderName): CardToken
    {
        $response = $this->expectOk($this->client->post('/api/editCard', array_filter([
            'merchant_key' => $this->config->merchantKey,
            'card_token' => $card->token,
            'customer_number' => $card->customerReference,
            'expiry_month' => $expiryMonth ?? $card->expiryMonth,
            'expiry_year' => $expiryYear ?? $card->expiryYear,
            'card_holder_name' => $holderName,
            'hash_key' => $this->hash->generate([$this->config->merchantKey, $card->customerReference, $card->token]),
        ], fn ($value) => $value !== null)));

        // Sipay may issue a new token on edit.
        return new CardToken($card->gateway, $card->customerReference, (string) ($response->get('card_token') ?? $card->token), $card->brand, $card->type, $card->lastFour,
            $expiryMonth ?? $card->expiryMonth, $expiryYear ?? $card->expiryYear, $card->bin, $card->bankName, $card->alias);
    }

    private function expectOk(SipayResponse $response): SipayResponse
    {
        return $response->ok() ? $response : throw $this->mapper->invalidRequest($response);
    }
}
