# Feature matrix: cashier-sipay vs Laravel Cashier (Stripe 16.x)

Sources (all in `.reference/`):
- `sipay-docs/sipay-api-doc.md`: the Turkish "PF Api Doc" export provided by the user. It is a subset of the English site.
- `sipay-docs/en/*.md`: all 50 pages of https://apidocs.sipay.com.tr (Apidog; index in `llms.txt`), mirrored 2026-10-11.
- `sipay-php-sdk/`: the official SDK (`sipay-tr/sipay-php-sdk`, HEAD `6de33e4`, 2026-10-02).
- `cashier-stripe/`: Laravel Cashier Stripe, branch 16.x.

Status: **draft from the docs only.** Nothing has been verified against the sandbox yet. See "Open questions" at the end.

---

## 1. What Sipay offers

**Platform basics**
- **Auth:** `POST /ccpayment/api/token` with `app_id` and `app_secret` returns a JWT that is valid for 2 hours. Send it as `Authorization: Bearer`. The token response also includes `is_3d`, which tells you which flows the merchant may use:
  - `0`: non-3D only
  - `1`: non-3D or 3D
  - `2`: 3D only
  - `4`: hosted page only
- **Environments:** test is `https://provisioning.sipay.com.tr/ccpayment`, live is `https://app.sipay.com.tr/ccpayment`.
- **`hash_key` on every request:**
  - Algorithm: AES-256-CBC. The key is `sha256(sha1(app_secret) . salt)` truncated to 32 bytes.
  - Format: `iv:salt:base64`, with `/` replaced by `__`.
  - Plaintext: the fields joined with `|`, in an order that differs per endpoint.
  - The same scheme signs responses, return-URL callbacks and webhooks, and Cashier decrypts them to verify them.
- **Amounts:** decimal major units (e.g. `55.55`). Currencies are TRY, USD and EUR. `invoice_id` must be unique per payment; it acts as the idempotency key.

**Payments**
- **One-off payments:**
  - `paySmart2D`: non-3D. The response is synchronous JSON.
  - `paySmart3D`: returns an auto-submitting HTML form that sends the customer to their bank.
  - `payment/complete`: needed when `payment_completed_by=merchant`, within 15 minutes.
  - Pre-auth via `transaction_type=PreAuth`, then `confirmPayment` to capture or cancel. Capture can be partial, within about 20–30 days.
  - Hosted page: `purchase/link` returns a Sipay payment URL with an installment table.
- **Saved cards:** `saveCard` (no charge), `getCardTokens`, `editCard` (may return a **new** token), `deleteCard`. Pay with a token via `payByCardToken` (3D) or `payByCardTokenNonSecure` (server-side; needs the merchant to be allowed token payments, error 79). The customer is identified by `customer_number`, which the merchant chooses.
- **Native recurring plan:**
  - Created by adding `order_type=1` and `recurring_payment_number`, `recurring_payment_cycle` and `recurring_payment_interval` to a sale.
  - Limits: 2–121 payments; cycle is D, M or Y only (no weekly); interval is 1–99.
  - The first payment is charged immediately, and Sipay charges the rest itself.
  - Management endpoints: `recurringPlan/query`, `recurringPlan/update` (amount, status and count only) and `recurring/plan/process` (purpose unclear).
- **Refunds:** `refund` handles full and partial refunds (a same-day refund acts as a void). `checkstatus` returns the transaction status and refund info.
- **Installments and commission:** `getpos` (options by BIN), `commissions`, `installments` (the merchant's active installment counts).
- **Webhooks:** sale, refund, recurring and chargeback. The URL is configured in the merchant panel and chosen per request by a key such as `sale_web_hook_key`. They are signed with `hash_key`, except the recurring example, which has none.
- **Other:** bank cashout (`cashout/tobank`; the docs for it are broken), agriculture and insurance payments.

**Not offered at all:** customer objects, invoices and PDFs, tax, coupons and promotion codes, a customer portal, proration, trials, metered billing, a transaction list or search API, idempotency keys, a dispute API (chargebacks are only reported by webhook), and webhook management through the API.

---

## 2. How to build subscriptions: two possible engines

| | **A. Sipay native recurring plan** | **B. Package-managed billing engine** (recommended) |
|---|---|---|
| How it charges | Sipay charges on its own schedule | Our scheduler charges the saved card token (`payByCardTokenNonSecure`) when each period is due |
| First payment | Charged immediately, no deferral | Anything: charge now, after a trial, or on an anchor date |
| Length | 2–121 payments, so no open-ended plans | Unlimited |
| Intervals | Day, month or year × 1–99; **no weeks** | Any interval, including weekly |
| Change card | **Not possible** (no endpoint) | Swap the token on the subscription |
| Change price | `recurringPlan/update` (amount only, from the next charge) | Free: swap, proration, quantities |
| Change interval | Not possible; needs a new plan and an immediate charge | Free |
| Cancel and resume | Status update; the values are **undocumented** | Local, with a grace period |
| Failed payments | Opaque Sipay retries; `plan/process` unclear | Our own retry and dunning schedule |
| Plan ID | `plan_code` is **not** in the create response, only in later webhooks | Local subscription ID |
| Requirements | Merchant has recurring enabled | Merchant allows **non-3D token payments** (`is_3d` 0 or 1, and no error 79) |
| Liability | Sipay runs the schedule | We run the schedule, so the cron must run reliably |

**Recommendation: engine B** for v1. Sipay's native plan can't support trials, card updates, open-ended plans or a reliable plan ID, so it can't back a Cashier-style API. Engine A could be added later as an optional "simple fixed plan" driver.

**Engine B design:**
- Plans are defined in Laravel config or a `plans` table: price, currency, interval, trial days. Sipay has no product or plan objects.
- The first payment goes through 3DS with `payByCardToken`, or with `paySmart3D` followed by `saveCard`. That gives a card token tied to the billable's `customer_number`.
- `cashier:charge` runs every few minutes or hourly. It charges due periods with `payByCardTokenNonSecure`, uses a deterministic `invoice_id` so retries are idempotent, and confirms results with `checkstatus` before treating a charge as final.

---

## 3. Feature matrix (with engine B)

**Legend:**
- ✅ native: a Sipay API covers it directly.
- 🟢 package: built in the package on top of Sipay primitives; works fully.
- 🟡 limited: partly possible, with restrictions.
- ❌ not feasible, or out of scope for v1.

| Cashier Stripe feature | Sipay | How |
|---|---|---|
| **Customers** | | |
| createAsCustomer / createOrGet | 🟢 | Local `sipay_customer_number`, a merchant-chosen integer such as the model key. Sipay has no customer object. |
| updateCustomer / sync details | 🟢 | Name, email and phone are sent with each card save and payment. No remote customer to sync. |
| findBillable | 🟢 | Local lookup by `sipay_customer_number` |
| Customer balance | 🟢 (optional) | A local ledger applied to the next charge |
| Tax IDs, Stripe Tax | ❌ | Not offered. KDV can only be shown on receipts. |
| Billing portal | 🟡 | No hosted portal. Optional Blade views for cards, subscriptions and receipts. |
| **Payment methods** | | |
| Save a card without charging (SetupIntent) | ✅ | `saveCard` (no CVV, no charge). This puts you in PCI scope; otherwise save the card as part of the first 3DS payment. |
| paymentMethods / deletePaymentMethod | ✅ | `getCardTokens`, `deleteCard`. List results have no expiry or brand, so cache those locally. |
| updateDefaultPaymentMethod | 🟢 | Local default token. Subscriptions charge whatever token is current. |
| Update a card (expiry or holder) | ✅ | `editCard`. **Store the new token it returns.** |
| **Subscriptions** | | |
| newSubscription()->create() | 🟢 | First charge with 3DS through the token or the card; the scheduler charges every renewal after that |
| newSubscription()->checkout() | 🟡 | Through `purchase/link` (Sipay's hosted page). It is unclear whether a reusable token comes back; if not, fall back to our 3DS page plus `saveCard`. |
| Multiple subscriptions per user | 🟢 | `type` column |
| Multiple prices and quantities per subscription | 🟢 | Local subscription items; the charge `items` must sum to `total` |
| Trials (with or without card) | 🟢 | `trial_ends_at`. The first scheduled charge is at trial end; a 3DS card-check charge can be refunded. |
| Generic trial (no card) | 🟢 | Local |
| endTrial / extendTrial / skipTrial | 🟢 | Local dates |
| swap() with proration | 🟢 | Local proration maths, with a one-off charge or a credit on the next charge |
| anchorBillingCycleOn | 🟢 | Local `next_charge_at` |
| cancel() with a grace period, resume() | 🟢 | Local; the scheduler stops charging |
| cancelNow(), cancelAt() | 🟢 | Local |
| Pause | 🟢 | Local (an extra feature beyond Cashier Stripe) |
| pastDue / incomplete, retries, dunning | 🟢 | Configurable retry schedule plus a `SubscriptionPaymentFailed` event |
| Metered / usage billing | 🟢 (later) | Report usage locally and bill it with the next charge |
| Coupons / promotion codes | 🟢 (later) | A local coupons table that reduces the charge amount |
| **One-off charges** | | |
| charge() | ✅ | `paySmart2D` (raw card) or `payByCardTokenNonSecure` (token). Needs billing email, phone and address, IP and `items`. |
| 3DS confirmation (IncompletePayment) | ✅ | `paySmart3D` / `payByCardToken` → return the HTML → callback on `return_url`, verified with `hash_key` and confirmed with `checkstatus` |
| checkoutCharge / guest checkout | ✅ | `purchase/link` (hosted page with installment table) |
| Pre-auth and capture | ✅ | `transaction_type=PreAuth`, then `confirmPayment` (partial capture allowed) |
| refund() | ✅ | `refund`, full or partial. Wait 30 seconds between refunds (error 49). |
| findPayment | ✅ | `checkstatus` by `invoice_id` |
| Installments / BIN lookup | ✅ extra | `getpos`, `installments`, `commissions` (no Stripe equivalent). Installments are not allowed on recurring sales. |
| Commission paid by the customer | ✅ extra | `is_commission_from_user` / `commission_by` |
| **Invoices** | | |
| invoices() / findInvoice / PDF | 🟢 | A local receipts table holding every charge, rendered with dompdf. Legal e-Fatura/e-Arşiv is out of scope; an interface is provided for it. |
| upcomingInvoice / previewInvoice | 🟢 | Computed locally |
| invoiceFor / tab | 🟢 | Pending local items added to the next charge |
| **Webhooks** | | |
| Webhook route and controller | ✅ | Sale, refund and chargeback (plus recurring, only if engine A is ever added). The key is chosen per request. |
| Signature verification | ✅ / 🟡 | Decrypt `hash_key` and compare the fields. The documented recurring webhook has no `hash_key`, so re-fetch with `checkstatus` or query. |
| WebhookReceived / Handled events | ✅ | Same as Cashier, plus a `ChargebackReceived` event |
| `cashier:webhook` (register the endpoint) | ❌ | Webhooks are set up in the panel only |
| **Infrastructure** | | |
| Migrations, config, custom models, money formatting | 🟢 | Same layout as Cashier. Default currency TRY; convert minor units ↔ decimal. |
| Token handling | 🟢 | Cache the JWT until `expires_at` minus a margin, and refresh it when a call returns 401 |
| Tests | 🟢 | `Http::fake()` offline suite plus a live provisioning suite (as in cashier-iyzico) |

---

## 4. SDK decision

Don't depend on `sipay-tr/sipay-php-sdk` at runtime; keep it in `.reference/` for request shapes. Write a thin client on Laravel's `Http`, as in cashier-iyzico. Reasons:
- No timeouts, and a new token is fetched before **every** call.
- An injected HTTP client is ignored for the token call.
- Every decline is thrown as an exception.
- It is missing `payByCardTokenNonSecure`, the recurring endpoints and cashout, and it never verifies `hash_key`.
- PHP 8.4 deprecations, and it is marked "in development".

Things to port from the SDK: the `HashKey` algorithm (using `random_bytes` instead of `mt_rand`), the hash field order for each endpoint, the status-code enums, and the IP normalisation.

---

## 5. Open questions (to settle in the provisioning sandbox)

1. **Hash plaintext.** Check the `|`-joined field order on each endpoint, in particular `saveCard`: the SDK includes `card_number`, the docs don't. Also find the decrypted field layout for each callback type.
2. **`is_3d` and token permissions** for the test merchant: is `payByCardTokenNonSecure` allowed? It is required for engine B.
3. **`purchase/link`:** does the hosted page return or save a card token we can reuse?
4. **Return-URL callback:** which fields arrive on 3DS success and failure, and is `hash_key` always included?
5. **Native recurring** (only matters for a possible engine A): the `recurring_status` values, where `plan_code` is delivered, and what `recurring/plan/process` does.
6. **Webhooks:** does the recurring or sale webhook include `hash_key`, and what is the retry behaviour?
7. **Pre-auth window:** 20 or 30 days (the docs disagree).

## Verified in the provisioning sandbox (2026-10-11, public test merchant)

- **Token:** `is_3d=1`, so the test merchant allows both NON3D and 3D.
- **`saveCard`:** the hash plaintext is `merchant_key|customer_number|card_holder_name|card_number|expiry_month|expiry_year`. The **card number is included**; the docs are wrong and the SDK is right. With the documented order the call fails with status 94. Back-to-back calls also hit `429 / status_code 40` (too many requests).
- **`getCardTokens`:** works with a GET and a JSON body. `customer_number` comes back as `<ours>-<merchantId>`, and `card_user_key` is null.
- **`payByCardTokenNonSecure`:** works. `items` **must be a JSON array** (a JSON string gives status 12 "Items must be an array"). `card_program: ""` and `order_type: 0` are accepted.
- **Payment hash:** the plaintext is `total|installments|currency_code|merchant_key|invoice_id`. The response `hash_key` decrypts to `status|total|invoice_id|order_id|currency`, e.g. `1|10.50|PROBE-…|VP…|TRY`.
- **Duplicate `invoice_id`:** **rejected** with `status_code 3`, "Fatura ID zaten işlendi", so charges are idempotent by invoice_id.
- **`checkstatus`:** a hash of `invoice_id|merchant_key` works. An unknown invoice gives `status_code 32` with `transaction_status Failed`, which the engine treats as not found.
- **Refund:** a partial refund (`amount|invoice_id|merchant_key`) works.
- **`deleteCard`:** a hash of `merchant_key|customer_number|card_token` works.
- **Still to check in a browser:** `payByCardToken` (3D), the `return_url` fields, and whether `purchase/link` returns a token.

## Implemented (2026-10-11): driver for cashier-core

**Engine B was chosen.** cashier-core runs subscriptions and invoices; this package is the Sipay driver:
- `saveCard`, `getCardTokens`, `editCard` and `deleteCard`;
- off-session charges with `payByCardTokenNonSecure`;
- on-session payments with `payByCardToken` / `paySmart3D` (3DS) and `purchase/link`;
- refunds;
- `checkstatus` reconciliation;
- verification of `hash_key` on callbacks and webhooks.

**Verified in the provisioning sandbox** (live suite, 5 tests). The tests cover:
- token and `is_3d`, and `getpos`;
- saving, listing and deleting a card;
- a token charge whose response `hash_key` is verified;
- `checkstatus` found and not found (32);
- a partial refund;
- a soft decline (amount 51.00);
- a subscription create, then `swapAndInvoice` (a prorated charge), then a renewal by `cashier:bill`;
- the 3DS HTML form;
- `purchase/link` returning a link.

**New finding:** the on-session `return_url` must override the default one (a bug, now fixed and covered by a test).

**Still to verify in a browser:**
- the exact `return_url` POST fields after 3DS;
- whether the hosted `purchase/link` page returns a reusable token (it is assumed not to).
- **`items` format differs between endpoints** (found in a browser test, 2026-10-11). `payByCardTokenNonSecure` requires a JSON **array**; a string gives status 12. `payByCardToken` (3D) requires a JSON **string**; an array gives status 1, "json_decode(): Argument #1 must be of type string, array given". `paySmart3D` accepts an array.
