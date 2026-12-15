# Cashier Sipay

[Sipay](https://sipay.com.tr) gateway driver for **[cashier-core](https://github.com/kenarsuleyman/cashier-core)**, a Laravel Cashier-style subscription billing engine.

- **Subscriptions** (trials, proration, quantities, coupons, dunning, receipts…) are run by cashier-core's own engine. Sipay's native recurring plans are not used; they are limited to 2–121 payments, have no trials and allow no card change.
- **This package** saves cards (`saveCard`), charges them without 3DS for renewals (`payByCardTokenNonSecure`), runs 3DS (`payByCardToken` / `paySmart3D`) and the hosted payment link (`purchase/link`). It also handles refunds, `checkstatus` lookups and `hash_key`-verified callbacks and webhooks.
- **It talks to the Sipay REST API directly** through Laravel's HTTP client, with a cached Bearer token that is refreshed on 401.

Requires PHP 8.3+ and Laravel 12 or 13.

Version 0.x: the API may still change between minor versions. Tested against Sipay's test environment in October 2026, not yet with live payments.

## Installation

```bash
composer require kenarsuleyman/cashier-core kenarsuleyman/cashier-sipay
php artisan vendor:publish --tag=cashier-migrations
php artisan migrate
```

```dotenv
CASHIER_GATEWAY=sipay
SIPAY_SANDBOX=true             # false (default) in production
SIPAY_APP_ID=...
SIPAY_APP_SECRET=...
SIPAY_MERCHANT_KEY='...'       # single-quoted: merchant keys contain "$"
SIPAY_SALE_WEBHOOK_KEY=        # optional, see Webhooks
SIPAY_REFUND_WEBHOOK_KEY=
```

- **Host:** it is picked from `SIPAY_SANDBOX`.
- **Validation:** the configuration is checked when the gateway is first used. Missing credentials, or the provisioning host while not in sandbox (and the reverse), throw `GatewayMisconfigured`.
- **Health check:** `php artisan cashier:doctor` checks the credentials and whether the merchant may charge stored cards without 3D Secure (`is_3d`).
- **Logging:** set `CASHIER_LOGGER` to a log channel to log every API call, with the card number, app secret and merchant key masked.

Then follow the cashier-core README: add the `Billable` trait, define prices in `config/cashier-prices.php`, and schedule `cashier:bill`.

## Requirements on your Sipay account

- **Card token payments must be allowed.** Otherwise Sipay returns status 79.
- **Non-3D payments must be allowed** (token `is_3d` 0 or 1), because renewals charge the saved card without 3D Secure. A merchant that is 3D-only (`is_3d` = 2) gets status 34. The engine reports that as "requires action" and sends the customer to the pay page.
- **Static IPs** may need to be whitelisted by Sipay; see the IP Restriction page in the docs.

## How payments map to Sipay

| cashier-core | Sipay |
|---|---|
| Idempotency key of each attempt | `invoice_id` (Sipay rejects a reused one with status 3) |
| Customer reference | `customer_number` = the local `cashier_customers.id` |
| Off-session charge (renewals, `charge()`) | `POST /api/payByCardTokenNonSecure` |
| On-session payment with a new card that is kept | `saveCard`, then `payByCardToken` (3DS). The card number never crosses the bank redirect. |
| On-session payment with a card that is not kept | `paySmart3D` |
| On-session payment with a saved card | `payByCardToken` |
| On-session payment without a card | `purchase/link` (hosted page; does **not** return a reusable token) |
| Callback (`return_url`) | the `hash_key` must decrypt to `…|invoice_id|…`, then the result is confirmed with `checkstatus` |
| Reconciliation of unknown outcomes | `checkstatus` by `invoice_id` (`32` = not found, `69` = pending) |
| Refunds | `/api/refund` by `invoice_id`, partial allowed (Sipay requires 30 s between refunds) |

**Declines.**
- **Hard** (not retried until the card changes): bank codes `04 14 41 43 54 57 62 …`, plus Sipay `44`, `60`, `76`, `119`.
- **Soft** (retried on the dunning schedule): everything else, e.g. `51`.
- **Rejected requests** (validation, hash or credential errors) throw `InvalidGatewayRequest`.

## Webhooks

1. In the Sipay panel (API & Settings → Webhook), add `https://your-app.com/cashier/webhook/sipay` and choose a key name for each type (sale, refund).
2. Put the key names in `SIPAY_SALE_WEBHOOK_KEY` / `SIPAY_REFUND_WEBHOOK_KEY`. They are sent with every payment and refund.
3. Webhooks are verified by decrypting their `hash_key`. They are optional: callbacks and the billing run already finalize payments.

## Several merchant accounts

Add connections to `config/cashier-sipay.php`. Each one overrides the default settings, for example `'storeB' => ['app_id' => …, 'app_secret' => …, 'merchant_key' => …]`.

Then use the gateway name `sipay:storeB`. Cards, payments and renewals stay on that account, and each connection caches its own token.

## Extras

`Sipay::gateway()` returns the typed driver (`SipayGateway`), so its extras are autocompleted. Pass a connection name for another account.

```php
use CashierSipay\Sipay;
use CashierCore\Gateway\Data\Money;

$sipay = Sipay::gateway();
$sipay->installmentOptions(Money::of(10000, 'TRY'), '450803');   // getpos
$sipay->client()->is3d();                                          // 0 non-3D only, 1 both, 2 3D only
```

## Code layout

| Path | Purpose |
|---|---|
| `SipayGateway` | Implements the cashier-core contract and delegates to the operations |
| `SipayConfig` | Validated settings of one connection |
| `Operations/Cards` | `saveCard`, `getCardTokens`, `editCard`, `deleteCard` |
| `Operations/Payments` | Token charges (`payByCardTokenNonSecure`), refunds, `checkstatus` |
| `Operations/OnSessionPayments` | 3D Secure (`payByCardToken`, `paySmart3D`) and `purchase/link`. The flow and the card saved before 3DS are kept in the payment's `gateway_state` |
| `Operations/Webhooks` | `hash_key`-verified webhooks |
| `Operations/Health` | `cashier:doctor` checks |
| `Api/SipayClient`, `Api/HashKey` | JSON transport with the cached token, AES `hash_key` |
| `Api/Responses/*` | Typed responses (`PaymentResponse::paid()`, `declined()`, `bankCode()`, `CheckStatusResponse::notFound()`…) |
| `Api/Requests/PaymentPayload` | The payment body and the payment link |
| `Mapping/ResultMapper` | Responses to `ChargeResult`, including the decline classification |

## Testing

```bash
composer install            # uses ../cashier-core if you have it checked out
vendor/bin/phpunit          # offline: the Sipay API is faked with Http::fake()
vendor/bin/phpunit --group live   # Sipay test environment; needs SIPAY_SANDBOX_APP_ID / _APP_SECRET / _MERCHANT_KEY
```

The public test merchant from the Sipay docs worked for the live suite until November 2026; since then Sipay rejects its login, so you need your own test credentials. The suite runs these against `provisioning.sipay.com.tr`:
- the token and installments;
- saving a card;
- a token charge with `hash_key` verification;
- `checkstatus`, refunds and card deletion;
- a decline;
- a subscription upgrade and renewal through `cashier:bill`;
- 3DS and payment-link initialization.

## License

MIT. See [LICENSE](LICENSE).
