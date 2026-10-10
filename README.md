# Cashier Sipay

[Sipay](https://sipay.com.tr) gateway driver for **cashier-core**, a Laravel Cashier-style subscription billing engine.

- **Subscriptions** (trials, proration, quantities, coupons, dunning, receipts…) are run by cashier-core's own engine. Sipay's native recurring plans are not used; they are limited to 2–121 payments, have no trials and allow no card change.
- **This package** saves cards (`saveCard`), charges them without 3DS for renewals (`payByCardTokenNonSecure`), runs 3DS (`payByCardToken` / `paySmart3D`) and the hosted payment link (`purchase/link`). It also handles refunds, `checkstatus` lookups and `hash_key`-verified callbacks and webhooks.
- **It talks to the Sipay REST API directly** through Laravel's HTTP client, with a cached Bearer token that is refreshed on 401.

Requires PHP 8.3+ and Laravel 12 or 13.

## Installation

```bash
composer require cashier-core/cashier-core cashier-sipay/cashier-sipay
php artisan vendor:publish --tag=cashier-migrations
php artisan migrate
```

```dotenv
CASHIER_GATEWAY=sipay
SIPAY_APP_ID=...
SIPAY_APP_SECRET=...
SIPAY_MERCHANT_KEY=...
SIPAY_BASE_URL=https://provisioning.sipay.com.tr/ccpayment   # https://app.sipay.com.tr/ccpayment in production
SIPAY_SALE_WEBHOOK_KEY=        # optional, see Webhooks
SIPAY_REFUND_WEBHOOK_KEY=
```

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

## Extras

```php
use CashierCore\Cashier;
use CashierCore\Gateway\Data\Money;

$sipay = Cashier::gateway('sipay');
$sipay->installmentOptions(Money::of(10000, 'TRY'), '450803');   // getpos
$sipay->client()->is3d();                                          // 0 non-3D only, 1 both, 2 3D only
```

## Testing

```bash
composer install            # links ../cashier-core through a path repository
vendor/bin/phpunit          # offline: the Sipay API is faked with Http::fake()
vendor/bin/phpunit --group live   # Sipay test environment; needs SIPAY_SANDBOX_APP_ID / _APP_SECRET / _MERCHANT_KEY
```

The public test merchant from the Sipay docs works for the live suite. The suite runs these against `provisioning.sipay.com.tr`:
- the token and installments;
- saving a card;
- a token charge with `hash_key` verification;
- `checkstatus`, refunds and card deletion;
- a decline;
- a subscription upgrade and renewal through `cashier:bill`;
- 3DS and payment-link initialization.
