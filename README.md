# aVoucher

Gift cards and promo codes for Evolution CMS shops, built on the aFina integration kernel.

The package handles two kinds of code on one shared code engine:

- A **gift card** is prepaid money. It is a means of payment and a liability of the shop until it is spent.
- A **promo code** is a discount. Promo codes come in a later release; the schema already has the `promo` type.

The two never share a booking path.

This release issues gift cards for paid orders, delivers them at once, and lets customers pay with them at checkout.

Requirements: PHP 8.3+, Evolution CMS 3.5.9+ and aFina. sCommerce 1.4.2+ is the shop (it needs PHP 8.4). Issuing reaches
the shop only through aFina's order provider. Paying with a card uses the sCommerce payments ledger (`PaymentFlow`) and
is wired only when sCommerce and PHP 8.4 are present; without them the package loads and issues cards as before. The
rest of an order that the cards do not cover is paid through aFina's sCommerce payment methods. aVoucher does not need
aSync.

## Selling a gift card

1. Create a product in sCommerce for each face value (for example 25 EUR and 50 EUR). Give it the **Virtual** type
   (enable it under *Available types*) and a SKU.
2. List the SKUs in the configuration (`gift_cards.skus` or `AVOUCHER_GIFT_CARD_SKUS=GIFT-25,GIFT-50`).

**Recognition rule.** An order line sells a gift card when both of these hold:

- its variant SKU or product SKU is in `gift_cards.skus` (case-insensitive);
- it needs no shipping (`requires_shipping` is false). sCommerce sets this for Virtual and Service products.

A configured SKU was chosen over a product attribute because the order snapshot aFina provides carries SKUs and the
fulfilment flag, but no product type or attributes. The rule therefore works with any order provider, without reading
sCommerce tables. Switch the shipping condition off with `gift_cards.require_virtual = false`, for example for shops
whose order lines predate the fulfilment flags (such lines count as shipped).

The **face value** is the line's unit price, in the order currency. A line with quantity 2 issues two cards.

## Issuing

aVoucher subscribes to aFina's `PaymentCaptured` event, with two consumers:

- `avoucher/live/giftcards.v1` takes live payments;
- `avoucher/test/giftcards.v1` takes test payments.

A payment issues cards only when its ledger kind is in `gift_cards.issue_on` (`final` and `manual` by default). A
`deposit` is not full payment, so it issues nothing. The payment event only names the order; the order itself is always
loaded from the shop through `OrderProviderInterface`. If that interface is not bound, aVoucher uses the bound aFina
sCommerce adapter. If neither is bound, the delivery fails with `ORDER_SOURCE_MISSING` (no fatal error).

Each consumer installs an allowlist minimisation policy, unless the operator configured one for the same consumer id.
The policy passes only `/allocations/*/commerce_source`, `/allocations/*/order_local_id`, `/ledger_kind` and
`/environment`.

**Exactly once.** One card is issued per unit, keyed by environment, order, line and unit number. A repeated event,
webhook or redelivery finds the existing card and issues nothing.

**Refusals.** Lines are judged one by one: a refused line issues nothing, and the other lines still issue. The delivery
then fails permanently with the first code; the error text names the line, never a code or an email.

| Code | When |
|---|---|
| `GIFT_CARD_CURRENCY_MISMATCH` | the line is priced in another currency than the order |
| `GIFT_CARD_UNKNOWN_PRODUCT` | the line names no catalogue product (product id 0) |
| `GIFT_CARD_ZERO_AMOUNT` | the unit price is not positive |
| `GIFT_CARD_NOT_VIRTUAL` | the product requires shipping and `require_virtual` is on |
| `GIFT_CARD_INVALID_QUANTITY` | the quantity is not a whole number |
| `GIFT_CARD_QUANTITY_LIMIT` | more cards than `max_per_line` (50) |
| `ENVIRONMENT_MISMATCH` | a test order paid live, or the other way round |
| `ORDER_NOT_FOUND` | the shop does not know the order |
| `ORDER_SOURCE_FAILED`, `MAIL_FAILED` | transient; retried |

## How codes are stored

- Codes come from `random_bytes`, use an alphabet without look-alikes (`23456789ABCDEFGHJKLMNPQRSTUVWXYZ`, so no 0/O
  or 1/I) and are grouped: `7KQM-X2HD-9RTB-WP4C`, 16 symbols or 80 bits. Input is normalised to uppercase with
  separators and spaces dropped.
- The database never holds a code in clear. Each code row keeps three things:
  - `code_hash`, an HMAC-SHA256 under a package key, used for lookup;
  - `code_cipher`, an AES-256-GCM copy (aFina `Crypt`) bound to its row, used only to show the code to the buyer;
  - `code_last4`, the last 4 characters, which is all managers, logs and receipts ever see (`****-WP4C`).
- The package key is either `AVOUCHER_KEY` (32 bytes, base64 or hex) or a key generated on first use and stored in
  `avoucher_keys`, encrypted with the aFina secret. Rotating `AFINA_SECRET` (with `AFINA_SECRET_PREVIOUS`) keeps it
  readable. Purpose keys (code lookup, guest links, recipient index) are derived from it with HKDF. Never change
  `AVOUCHER_KEY` once codes exist.
- Every code records its `issuer` (`shop` today, set by `issuer`), so a future marketplace can let sellers issue their own.
- `avoucher_journal` logs every action (issued, mailed, resent, voided, recipient erased) with ids and amounts only.

## Delivery

**Email.** The codes are emailed as soon as they are issued. They go to the recipient named at checkout if there is one,
otherwise to the buyer's address, which is read from the order at send time and never stored. Mail goes through
`evo()->sendmail()` (the site's mail settings) behind `MailerInterface`; bind your own implementation to replace it. EVO
3.5.8+ writes every sent message, body included, to the Event Log; for gift card emails that entry is suppressed so the
codes stay out of the log. A card is marked as mailed only after the mail system accepted the message. A mail failure
is retried without issuing anything, and a repeated event sends nothing.

**Thank-you page and account.** Put the uncached snippet in the template:

```
[!aVoucherCodes!]                    thank-you page: the order this session just placed
[!aVoucherCodes? &for=`account`!]    customer account: the logged-in customer's own cards
```

The output is personal. Always use the uncached `[!â€¦!]` form (a cached `[[â€¦]]` call on a cacheable page would serve
one buyer's codes to the next visitor), and make both pages non-cacheable when their template is Blade.

In Blade:

```blade
@include('aVoucher::codes', app(\Elcreator\aVoucher\Storefront\Storefront::class)->thankYou())
```

On the thank-you page, the snippet reads the order from `$_SESSION['orderNumber']`, which sCommerce sets at checkout. It
never takes an order id from the request. Until the payment has issued the cards, it shows a "being issued" note.

**Guest link.** The email contains a signed link, `/avoucher/codes/<token>`, valid for `delivery.guest_link_days` (30)
days. The token signs the order reference, environment and expiry, and contains no code or email. A foreign, altered
or expired link gets the same 404 page. The page is sent with `no-store`, `noindex` and `no-referrer`.

**Theme overrides.** Copy any view to `views/vendor/aVoucher/`:

- `codes.blade.php`: the list (classes `avoucher-codes*`);
- `guest.blade.php`: the guest page;
- `mail/giftcards.blade.php`: the email.

## Managers

```
php artisan avoucher:giftcards 1001             list the cards of order 1001 (last 4 characters only)
php artisan avoucher:giftcards 1001 --resend    email the same codes again; nothing new is issued
```

`Elcreator\aVoucher\Manager\ManagerActions` offers the same `list()` and `resend()` for a manager screen. That screen
runs its own permission check before calling them.

## Recipient and privacy

A buyer can name a recipient through optional checkout contact fields (`gift_recipient_name`, `gift_recipient_email`,
`gift_message`; see `gift_cards.recipient_fields`). One recipient applies to all cards of the order. Recipient data is
stored encrypted per card, apart from the card, and found through a keyed index of the email.

The aFina subject API covers only kernel tables, so the package handles erasure itself:

```
php artisan avoucher:recipient:erase ann@example.com --actor=dpo --reason="subject request" --force
```

`RecipientData::export()` returns what is held. Erasing the recipient data keeps the cards valid. No buyer email or
name is stored.

## Test payments

A test payment (aFina environment `test`) issues test cards. They are prefixed `TEST-`, flagged in the database, shown as
test cards and never match a live lookup. Live and test cards of the same order are kept apart.

## Paying with a gift card

### Setting up

1. Run the migrations (they add the hold, credit and attempt tables).
2. Add the payment method to sCommerce, then name, order or switch it in the sCommerce manager:
   ```
   php artisan avoucher:giftcards:payment-method            add the "Gift card" method (repeating it changes nothing)
   ```
3. Put the code field in the cart or checkout template, uncached:
   ```
   [!aVoucherGiftCard!]
   ```
   In Blade: `{!! app(\Elcreator\aVoucher\Storefront\GiftCardSnippet::class)() !!}`. Override the markup in
   `views/vendor/aVoucher/giftcard.blade.php`.
4. Schedule `php artisan avoucher:giftcards:release-holds` (for example every 5 minutes) so abandoned checkouts free
   their cards on time. Holds are also expired whenever a card is used.
5. Optionally set `redeem.rest_url` (`AVOUCHER_REST_URL`), the page where the customer pays the rest. `{order}` is
   replaced by the sCommerce order identifier.

### How the code is entered

The customer types the code into the aVoucher field. It posts to `POST /avoucher/giftcard` (remove a card with
`POST /avoucher/giftcard/remove`, field `hold`). Both routes use the site's `web` middleware, like sCommerce's own routes,
so send the CSRF token. Scripts get JSON with `Accept: application/json`; plain forms are redirected back with a message.
A valid code **holds** the card's available balance for this session. The session keeps only the hold id, never the code.
The customer then chooses **Gift card** as the payment method, and sCommerce calls the method when the order is placed.

On an order's pay page, the method's `payButton()` renders a code field that posts to the sCommerce pay link
(`sCommerce.payOrder`) with `giftcard_code`. That works the same way.

The code is not a checkout field of sCommerce, for these reasons:

- `setOrderData()` drops fields that no validation rule names.
- A field under `payment.*` would be stored in `s_orders.payment_info` and in `$_SESSION['sCheckout']`, and logged as
  `order_data` when an order fails, so the clear code would leak.
- `sCommerce.BeforeOrderCreate` runs before the order has an id, and the order events are dispatched only after the
  payment.

The aVoucher field is the single place where a code is accepted, and the single brute-force gate.

### What happens at checkout

- **Full payment.** The cards cover the amount due, and the order is paid without a gateway.
- **Partial payment.** The cards pay what they hold. The method returns `success` with
  `payment_info.giftcard.outstanding`, plus `redirectTo` when `rest_url` is set. The customer pays the rest with another
  method through its pay link or pay button, for example aFina's sCommerce methods. sCommerce asks that method only for
  the unpaid rest. Show the pay buttons for orders with something outstanding on the thank-you page.
- **Several cards.** Up to `redeem.max_cards` (3) cards can be combined. A card the order did not need is freed again.
- **Payment schedules.** The method honours `payment_request` (it implements the installment marker), so it pays only the
  installment that is due.

The amount always comes from the server: `payment_request`, else the unpaid rest from the ledger. The method result,
which sCommerce merges into `payment_info`, carries redemption ids, `****-WP4C` and amounts only.

### The sCommerce ledger

Every card payment is one row of the sCommerce payments ledger, written with `PaymentFlow::record()`:

| Field | Value |
|---|---|
| `kind` | the kind of `payment_request` (`final` or `deposit`), else `final` |
| `status` | `captured` (holds never reach the ledger) |
| `provider` | `giftcard`, or `giftcard-test` for test orders |
| `providerRef` | the redemption id (`avoucher_redemptions.uuid`) |
| `metadata` | `environment`, `card` (`****-WP4C`), `issuer`, `source: avoucher` |

A refund back onto a card is a `refund` / `refunded` row with providerRef the credit id (`avoucher_credits.uuid`) and
`parentProviderRef` the redemption id.

The card debit, the journal entry and the ledger row are written in one transaction. If the ledger refuses the row, the
debit is rolled back and the hold stays, so a retry records the same reference.

A hold is never written to the ledger as `pending` or `authorized`. sCommerce counts such rows as allocated money, so an
abandoned checkout would block paying the order with another method. Holds live only in aVoucher's tables.

### Balance, holds and races

Amounts are minor units. A card row has `balance_minor` (money still owed to the customer) and `held_minor` (money held
by checkouts in progress). Its available balance is the difference.

- **Hold.** Entering a code holds the whole available balance, because the order total is not final until delivery is
  added. The hold lasts `redeem.hold_minutes` (30). Removing the card releases it, and so does the release command or
  the next use of the card once the hold has expired.
- **Capture.** When the order is placed, the method debits the amount due (at most the held amount) and releases the
  rest of the hold.
- **Races.** Every change is an atomic conditional `UPDATE` whose affected-row count decides who won:
  - a hold never exceeds `balance - held`;
  - a debit never exceeds the balance;
  - a hold leaves `held` exactly once (captured, released or expired).

  Two parallel checkouts therefore cannot spend more than the balance, and a double submit pays once. Inside
  transactions the card row is also locked (`SELECT … FOR UPDATE`).
- **Card checks at capture.** A card voided or expired during checkout pays nothing, and its hold is released.

`avoucher_journal` logs `reserved`, `released`, `expired`, `redeemed` and `credited` with ids and amounts.

### Brute-force protection

Failed code entries are counted per session (5 in 15 minutes) and per IP address (20 in 60 minutes); see
`redeem.attempts`. Both are stored only as keyed hashes. The IP limit is the one that holds, because a guessing client
can drop its session cookie. The client IP comes from the request, so configure trusted proxies on sites behind a proxy.

An unknown, voided, expired or rate-limited code gets the same answer (HTTP 422, `GIFTCARD_INVALID`). The lookup runs in
every case. A code is found by its HMAC, never compared in clear. A valid card answers with a different message only once
the code is proven: another currency than the cart, no available balance, or too many cards.

### Test and live

A test card (`TEST-…`) pays only test orders, and a live card only live orders. The environment is the order's stored
checkout context (`meta.integration`), checked when the card is captured. Entering a code alone is not enough, because
the order's environment is fixed only when it is placed. A mismatch releases the hold and gets the `GIFTCARD_INVALID`
answer.

## Refunds

Money paid by gift card goes back onto the card, never out as cash:

- **Cancelled order.** When an sCommerce order is cancelled (`sCommerce.OrderCancelled`), every card payment of the
  order is credited back, with a `refund` row in the ledger. Switch this off with `redeem.credit_on_cancel = false`. Only
  the card part is credited; money paid by another method is refunded through that method.
- **Extension point.** aFina Finance has no refund event yet. A future refund subscriber or a manager action calls
  `Elcreator\aVoucher\SCommerce\OrderRefunds::refund($order, $amountMinor, $reference, $actor)`, or
  `Redemption\GiftCardRefunds::creditBack()` for one redemption. Both credit at most what was paid and are idempotent
  by reference.
- **Expired or voided card.** The card keeps its expiry and status. Extend or reissue the card by hand if the customer
  should be able to spend the credit.

Voiding the unused cards of a refunded order (the order that **sold** the cards) also waits for that refund event.
`GiftCardVoids::voidUnused()` is its extension point. It voids cards that are still unspent and keeps partly spent ones
for the operator.

## Accounting

Selling a gift card creates a liability, not revenue; the revenue arises when the card is spent. Under EU VAT, a
multi-purpose voucher is taxed at redemption, not at sale. The package does no tax calculation.

Notes for the accountant and for the Dolibarr mapping, which belongs to aDolibarr and is not built here:

- **Sale of a card.** The order line is a customer advance, not revenue. Book it to a liability account ("gift cards
  outstanding"), without output VAT for a multi-purpose voucher. A single-purpose voucher (place of supply and VAT rate
  known at sale) is taxed at sale instead; the package does not tell the two apart.
- **Payment by card.** The `giftcard` ledger row is a payment of the order, like a card or bank payment, but its
  counter-account is the liability above, not a bank account. The order's revenue and VAT are booked as usual, at
  redemption.
- **Refund onto a card.** A `refund` row from `giftcard` moves the amount back to the liability.
- **Unused balances.** Expired or never-spent balances stay a liability until the shop releases them under its local
  rules.
- **Test payments.** `giftcard-test` rows belong to test orders and are never exported.

Gift card payments are written to the sCommerce ledger directly. They do not pass through aFina Finance, so they emit no
aFina `PaymentCaptured` event; an export that reads aFina payments must read the sCommerce ledger for them.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite borrows the autoloader of an Evolution CMS core and loads aFina from source.
