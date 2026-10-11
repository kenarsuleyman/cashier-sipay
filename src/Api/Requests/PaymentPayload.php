<?php

namespace CashierSipay\Api\Requests;

use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierSipay\Api\HashKey;
use CashierSipay\SipayConfig;
use CashierSipay\Support\CustomerFields;
use Illuminate\Support\Str;

/**
 * The payment body shared by paySmart2D/3D, payByCardToken(NonSecure) and purchase/link.
 *
 * Our idempotency key is the invoice_id (Sipay rejects a reused one with status 3).
 */
final class PaymentPayload
{
    public function __construct(private SipayConfig $config, private HashKey $hash)
    {
    }

    /**
     * @param  list<LineItem>  $items
     */
    public function make(Money $amount, CustomerProfile $customer, array $items, string $invoiceId, string $description, int $installments): array
    {
        $total = $amount->toDecimalString(trimZeros: false);
        $address = $customer->billingAddress;

        return array_filter([
            'merchant_key' => $this->config->merchantKey,
            'invoice_id' => $invoiceId,
            'invoice_description' => Str::limit($description, 200, ''),
            'total' => $total,
            'currency_code' => $amount->currency,
            'installments_number' => $installments,
            'name' => $customer->firstName,
            'surname' => $customer->lastName,
            // Verified in the sandbox: items must be a JSON array here (payByCardToken wants a string).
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
            'bill_phone' => CustomerFields::phone($customer),
            'ip' => $customer->ip ?? '127.0.0.1',
            'order_type' => 0,
            'cancel_url' => url('/'),
            'return_url' => url('/'),
            'sale_web_hook_key' => $this->config->saleWebhookKey,
            'hash_key' => $this->hash->generate([$total, $installments, $amount->currency, $this->config->merchantKey, $invoiceId]),
        ], fn ($value) => $value !== null && $value !== '');
    }

    /**
     * The customer fields of the stored-card endpoints.
     */
    public function cardHolder(CustomerProfile $customer, string $customerNumber): array
    {
        return [
            'customer_number' => $customerNumber,
            'customer_name' => $customer->fullName(),
            'customer_email' => $customer->email,
            'customer_phone' => CustomerFields::phone($customer),
        ];
    }

    /**
     * purchase/link: the invoice is a JSON string inside the body.
     */
    public function link(Money $amount, CustomerProfile $customer, array $body): array
    {
        $invoice = array_intersect_key($body, array_flip([
            'invoice_id', 'invoice_description', 'total', 'return_url', 'cancel_url', 'items',
            'bill_address1', 'bill_address2', 'bill_city', 'bill_postcode', 'bill_country', 'bill_email', 'bill_phone',
        ])) + ['response_method' => 'POST'];

        return array_filter([
            'merchant_key' => $this->config->merchantKey,
            'currency_code' => $amount->currency,
            'name' => $customer->firstName,
            'surname' => $customer->lastName,
            'bill_email' => $customer->email,
            'bill_phone' => CustomerFields::phone($customer),
            'order_type' => 0,
            'sale_web_hook_key' => $this->config->saleWebhookKey,
            'invoice' => json_encode($invoice, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }
}
