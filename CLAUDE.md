# cashier-sipay

The Sipay **gateway driver for cashier-core** (`../cashier-core`). The subscription engine, invoices, dunning and proration live in cashier-core. This package implements `CashierCore\Contracts\Gateway` in `src/SipayGateway.php`. Sipay's native recurring plans are deliberately not used. Its sister driver is `../cashier-iyzico`; keep the two consistent.

## Reference material (in `.reference/`, which should be gitignored)
- `.reference/sipay-docs/en/`: all 50 pages of https://apidocs.sipay.com.tr (Apidog), with the index in `llms.txt`. This is the most complete source; it holds the hash, webhook, status code and payment flow pages.
- `.reference/sipay-docs/sipay-api-doc.md`: the Turkish "PF Api Doc" export provided by the user. It is a subset of the English site, so use it to cross-check field names and descriptions.
- `.reference/sipay-php-sdk/`: the official SDK (`sipay-tr/sipay-php-sdk`). **Use it as a reference only, not as a runtime dependency.** It has no timeouts, fetches a token on every call and never verifies `hash_key`.
- `.reference/cashier-stripe/`: Laravel Cashier Stripe, branch 16.x. This is the API and architecture baseline.

## Rules
- **Always check Sipay behaviour against the docs in `.reference/sipay-docs/` before relying on the SDK or memory.** When the English site, the Turkish export and the SDK disagree, record it in `docs/feature-matrix.md`. Then settle it in the provisioning sandbox.
- **Behaviour observed in the sandbox overrides the docs.**
- `docs/feature-matrix.md` records the capabilities and what the provisioning sandbox showed.
- **Never resend a charge whose outcome is unknown.** Sipay rejects a reused `invoice_id` with status 3, and the driver reports that as Unknown so the core reconciles it through `checkstatus`.

## Development
- cashier-core is linked from `../cashier-core` through a path repository when that folder exists; otherwise it comes from Packagist.
- Tests: `php vendor/bin/phpunit`. The Sipay API is faked with `Http::fake()`; use `TestCase::fakeSipay()`, which fakes the token endpoint, and `paidResponse()`, which builds a response with a valid `hash_key`.
- Live tests: `php vendor/bin/phpunit --group live`. They use the public test merchant, configured in the gitignored local `phpunit.xml`, and only run against provisioning. Calls are spaced out because `saveCard` is rate-limited.
- Layout (see the README's "Code layout"):
  - `src/SipayGateway.php`: a thin contract implementation; `SipayGateway::make(SipayConfig)` wires everything.
  - `src/Operations/*`: the work (Cards, Payments, OnSessionPayments, Webhooks, Health).
  - `src/Api/SipayClient.php`: JSON and the token cache. It returns typed `Api/Responses/*` and dispatches core `GatewayCalled` with secrets masked.
  - `src/Api/HashKey.php`: AES `hash_key` generation and decryption.
  - `src/Mapping/ResultMapper.php`: the decline mapping.
- Helpers stay in this driver. They are deliberately not shared with the other drivers.
- Driver data for on-session payments goes in `PendingAction::$state` (`flow`, `savedCard`), not in reference strings.
- Config: `SipayConfig::fromConfig()` validates it; there is an explicit `sandbox` flag, and `connections` for several merchant accounts (`sipay:name`).
