# aVoucher

Gift cards and promo codes for Evolution CMS shops, built on the aFina integration kernel.

The package handles two kinds of code on one shared code engine:

- A **gift card** is prepaid money. It is a means of payment and a liability of the shop until it is spent.
- A **promo code** is a discount. It lowers the price before tax and is never a payment.

The two never share a booking path: a gift card is never a discount, and a promo code is never a payment.

This release issues gift cards for paid orders, delivers them at once, and lets customers pay with them at checkout. It
also lets customers enter promo codes at checkout (see [Promo codes](#promo-codes)).

Requirements: PHP 8.3+, Evolution CMS 3.5.9+ and aFina with Finance (K21+). sCommerce 1.4.2+ is the shop (it needs PHP
8.4). Issuing reaches the shop only through aFina's order provider. Paying with a card records an aFina Finance capture
and a row of the sCommerce payments ledger (`PaymentFlow`). It is wired only when sCommerce, PHP 8.4 and aFina Finance
are present; without them the package loads and issues cards as before. The
rest of an order that the cards do not cover is paid through aFina's sCommerce payment methods. Promo codes are applied
to orders only when sCommerce reports its order events (`supportsIntegration('order-events')`) on PHP 8.4. aVoucher does
not need aSync.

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

aVoucher subscribes to aFina's `PaymentCaptured` event and to the order events `OrderCreated` and `OrderUpdated`, with
two consumers:

- `avoucher/live/giftcards.v1` takes live payments and orders;
- `avoucher/test/giftcards.v1` takes test payments and orders.

Cards are issued only for a **fully paid** order:

- A payment is a trigger only when its ledger kind is in `gift_cards.issue_on` (`final` and `manual` by default). A
  `deposit` is not full payment, so it issues nothing.
- The order is then loaded from the shop. If its payment status is not in `gift_cards.paid_statuses` (`[3]`, sCommerce's
  "paid"), the delivery succeeds with `skipped: awaiting_full_payment` and issues nothing. A partly paid order (for
  example a gift card paid part of it) gets its cards with the payment that completes it.
- An order event whose `payment_status` is in `paid_statuses` issues as well. The ledger consumer of aFina
  (`afina/scommerce/ledger.v1`) may record a gateway capture after aVoucher saw it, which would leave the order "partly
  paid" for that capture. When sCommerce then reports the paid status, aFina publishes `OrderUpdated` and the cards are
  issued. An event that reports another status is skipped (`not_paid`) without reading the shop. An event of another
  order source than `delivery.order_source` is skipped (`other_source`).
- A manager who marks an order paid in sCommerce therefore issues its cards, as a manual payment would.

The events only name the order; the order itself is always loaded from the shop through `OrderProviderInterface`.
aFina binds it to its sCommerce adapter when sCommerce is installed, unless another order source bound it first. An
older aFina that binds only the adapter class still works: aVoucher then uses the adapter. If neither is bound, the
delivery fails with `ORDER_SOURCE_MISSING` (no fatal error).

Each consumer installs an allowlist minimisation policy, unless the operator configured one for the same consumer id.
The policy passes only `/allocations/*/commerce_source`, `/allocations/*/order_local_id`, `/ledger_kind` and
`/environment` of a payment, and `/source`, `/local_id`, `/payment_status` and `/environment` of an order event. The
order's contact data and lines never reach the consumer. An operator policy written before 0.4.0 lacks the order event
paths: order events then fail with `MINIMISATION_POLICY_MISSING`, so add the three paths.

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

The output is personal. Always use the uncached `[!…!]` form (a cached `[[…]]` call on a cacheable page would serve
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

The token in the URL opens the codes, so treat it like a password. aVoucher never logs it and marks it as a sensitive
parameter, so stack traces show `SensitiveParameterValue` instead. Web server access logs, a CDN, an analytics or error
tracking package and any other external logger should record the route template `avoucher/codes/{token}` or cut the
path after `/avoucher/codes/`, never the full URL. An edge cache must never cache it (see
[Events for external listeners](#events-for-external-listeners)).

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

Erasure through aVoucher's own command:

```
php artisan avoucher:recipient:erase ann@example.com --actor=dpo --reason="subject request" --force
```

`RecipientData::export()` returns what is held. Erasing the recipient data keeps the cards valid. No buyer email or
name is stored.

With aFina K30+, `afina:subject:find|export|erase --email=ann@example.com` covers aVoucher too: aVoucher answers the
string event `evo.SubjectData` for the recipient data held under that email (see
[Events for external listeners](#events-for-external-listeners)). It answers only for that recipient data. The link
of a card to the buyer's customer id (`avoucher_gift_cards.customer_id`, for the account list) and the keyed customer
hashes of promo code uses are not covered.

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

### aFina Finance

aVoucher registers the internal payment source `giftcard` with aFina Finance
(`ProviderRegistry::registerInternalSource()`). Every card payment is recorded with `InternalPayments::capture()`:

| Field | Value |
|---|---|
| `source` / `provider` | `giftcard` |
| `reference` / `provider_ref` | the redemption id (`avoucher_redemptions.uuid`) |
| `method_code` | `giftcard` |
| `ledger_kind` | the ledger kind below |
| order | commerce source `scommerce`, the sCommerce order id |

This writes a captured Finance payment, its journal row and one canonical `PaymentCaptured`. The event has the gateway
shape, without a connection or provider account. Consumers such as aDolibarr and aSync therefore see a card payment
like any other payment. In aDolibarr the method code is `giftcard`: the default trigger (`sales_order.export_on =
payment_captured`) exports the order, and `sales_order.export_on_by_payment_method` can give `giftcard` its own trigger.
Map the method to a Dolibarr payment mode whose account is the gift card liability, not a bank account (see
[Accounting](#accounting)).

The capture needs Finance in the same database connection as aVoucher's tables. Without Finance the gift card payment
method is not wired, and a refused capture refuses the payment. A card is never debited without its Finance fact.

### The sCommerce ledger

Every card payment is one row of the sCommerce payments ledger, written with `PaymentFlow::record()`:

| Field | Value |
|---|---|
| `kind` | the kind of `payment_request` (`final` or `deposit`), else `final` |
| `status` | `captured` (holds never reach the ledger) |
| `provider` | `giftcard-live`, or `giftcard-test` for test orders (`SCommerceLedger::provider()`) |
| `providerRef` | the redemption id (`avoucher_redemptions.uuid`) |
| `metadata` | `environment`, `card` (`****-WP4C`), `issuer`, `source: avoucher`, `afina_payment_id`, `afina_fact_id`, `method_code` |

The provider key is the one aFina's ledger consumer (`afina/scommerce/ledger.v1`) derives from the `PaymentCaptured`
(`<provider>-<environment>`), and the reference is the same. When that consumer handles the card's event, `PaymentFlow`
finds the row and adds none, so the order is not counted as paid twice.

A refund back onto a card is a `refund` / `refunded` row with providerRef the credit id (`avoucher_credits.uuid`) and
`parentProviderRef` the redemption id.

The card debit, the journal entry, the Finance capture with its event and the ledger row are written in one
transaction. If the ledger or Finance refuses, all of them are rolled back and the hold stays, so a retry records the
same reference.

**Rows from before 0.4.0.** Live card payments of 0.2 and 0.3 were written with provider `giftcard` (test payments
already used `giftcard-test`). They stay as they are: they emitted no `PaymentCaptured`, so no consumer writes a second
row for them, and the ledger of sCommerce is not migrated. Refunds of such a payment are written under `giftcard`, the
provider of their parent row. These payments are not in aFina Finance, so a Finance-based export (aDolibarr, aSync) does
not know them; book them from the sCommerce ledger.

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
- **Never more than the order owes.** Each card's debit runs in a transaction that first locks the order row, then the
  card row (always in that order, so payments do not deadlock), and reads again what the order still owes from the
  ledger. The card pays at most that, whatever the request said. Two tabs paying one order with different cards
  therefore pay it once: the second card pays nothing, its hold is released, and the method answers
  `GIFTCARD_NOTHING_DUE`. The same holds when another method paid part of the order after the request was made.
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
- **Lock order.** A refund locks the order row first, then each redemption and its card: the order a payment takes
  them in, so a refund and a payment of the same order queue instead of deadlocking. A caller of `creditBack()` whose
  ledger callback writes to the order locks the order row first, in a transaction around the call.
- **Expired or voided card.** The card keeps its expiry and status. Extend or reissue the card by hand if the customer
  should be able to spend the credit.

Voiding the unused cards of a refunded order (the order that **sold** the cards) also waits for that refund event.
`GiftCardVoids::voidUnused()` is its extension point. It voids cards that are still unspent and keeps partly spent ones
for the operator.

## Promo codes

A promo code lowers the price of an order before tax. It is never a payment: it writes nothing to the payments ledger and
emits no payment event. Promo codes and gift cards share the code engine (keyed-hash lookup, journal, `issuer`), the code
field's brute-force limit and the release command, nothing else.

### Promotions and codes

A **promotion** is the discount rule. It has any number of **codes**:

- **A chosen public code**, such as `SUMMER10`, that everyone may type. It is letters A-Z and digits (spaces, `-` and `_`
  are ignored), 4 to 32 characters. Anything else is refused, so `ÉTÉ10` never silently becomes `T10`. It is looked up by
  its keyed hash like any code. Because it is public, it also keeps a display copy (`SUMMER-10` as typed), which customers
  and managers see. A code that already exists, as any type, is refused.
- **Generated single-use codes** for campaigns (flyers, newsletters, partner lists). Each one is used once. They are
  secrets like gift card codes: only the keyed hash, a sealed copy and the last 4 characters (`****-WP4C`) are stored.

Each promotion records its `issuer` (`shop` today), like gift cards, so a future marketplace can let sellers issue their own.

### Rules

| Rule | Field | Notes |
|---|---|---|
| Percent or fixed amount | `discount_type`, `percent_bp` (basis points: 1250 = 12.5 %), `amount_minor` + `currency` | A fixed amount applies only to orders in its currency; a percent applies in any currency. |
| Minimum order value | `min_subtotal_minor` (in `currency`) | The goods subtotal: product lines without gift cards, deposits and shipping. |
| Product scope | `skus`, `category_ids` | Empty means every product. A line is in scope when its variant or product SKU is listed, or the product is in a listed sCommerce category or one of its subcategories. |
| Usage limits | `max_uses`, `max_uses_per_customer` | Counted per paid order (see below). |
| Validity window | `starts_at`, `ends_at` | `ends_at` is exclusive. |
| Stacking | `stackable` | One promo per order by default. Only stackable promotions combine, up to `promo.max_codes` (3), and never two codes of the same promotion. |
| Shipping | `include_shipping` | Off by default: shipping is not discounted. |

Gift card lines are never discounted, because they are prepaid money. Deposits are never discounted either. A discount
never exceeds what is eligible, so nothing goes below zero (a 100 % code can bring an order to 0). Stacked codes apply in
the order they were entered, and each one works on what the earlier ones left. A discount is spread over the eligible
lines in proportion to their amounts (largest remainder), so the parts add up exactly and each line's tax base shrinks
by its own part.

**The customer** of the per-customer limit is the logged-in customer's id. For a guest, it is the email address of the
order. That email is known only when the order is placed, so the limit is checked again then. Before that, the guest is
counted per session. Each of these is stored only as a keyed hash.

### Managers

```
php artisan avoucher:promo:create "Summer sale" --code=SUMMER10 --percent=10 --ends="2026-09-01"
php artisan avoucher:promo:create "Flyer" --amount=5.00 --currency=EUR --min-subtotal=30.00 --max-uses-per-customer=1
php artisan avoucher:promo:generate 2 500 --output=/secure/place/flyer-codes.txt
php artisan avoucher:promo:stats [promotion]
php artisan avoucher:promo:disable 2 --reason="ended early"
```

- `create` also takes `--skus`, `--categories`, `--max-uses`, `--starts`, `--stackable` and `--shipping`.
- `generate` writes the codes to a file the operator chooses, one per line. The file must not exist yet; it is opened
  before any code is made and created with mode 0600 where the system allows. The codes are never printed or logged.
  The journal records only the batch id and the count. Keep the file safe and delete it after use.
- `stats` shows paid uses, open reservations, limits, the discount given per currency and the uses by test orders.
  Generated codes are never shown, only their number.
- `disable` refuses the promotion's codes from then on. Orders placed with it keep their discount.

### Setting up the checkout

1. Run the migrations (they add the promotion, code, customer and use tables).
2. Put the field in the cart or checkout template, uncached:
   ```
   [!aVoucherPromo!]
   ```
   In Blade: `{!! app(\Elcreator\aVoucher\Storefront\PromoSnippet::class)() !!}`. Override the markup in
   `views/vendor/aVoucher/promo.blade.php`.
3. Schedule `php artisan avoucher:giftcards:release-holds`, as for gift cards. It also expires abandoned promo
   reservations and catches up with missed order events (see below).

The field posts to `POST /avoucher/promo` (remove a code with `POST /avoucher/promo/remove`, field `promo`). Like the gift
card field, it uses the `web` middleware, answers JSON to scripts, and redirects plain forms back with a message. The
session keeps only the ids of its uses, never a code. The code is not a sCommerce checkout or `payment.*` field, for the
reasons given under [How the code is entered](#how-the-code-is-entered).

**One answer for invalid codes.** An unknown, voided, disabled, out-of-window or used-up single-use code gets the same
answer (HTTP 422, `PROMO_INVALID`). So does an entry blocked by the brute-force limit, which is the gift card limit
(`redeem.attempts`): failed entries in either field count together. Only a proven code answers more precisely:
`PROMO_MIN_SUBTOTAL`, `PROMO_NOT_APPLICABLE` (scope), `PROMO_CURRENCY`, `PROMO_EXHAUSTED`, `PROMO_CUSTOMER_LIMIT`,
`PROMO_NOT_STACKABLE` or `PROMO_TOO_MANY`. The field checks the code against the current cart and shows the saving. The
order total in the cart itself is not lowered (see [Limits of the sCommerce hook](#limits-of-the-scommerce-hook)).

Entering the same code again changes nothing, so the discount never doubles. This holds for a single-use code too: the
session's own reservation does not make it look used up.

### How the discount reaches the order

sCommerce has no hook that lowers an order before its taxes are resolved. aVoucher therefore applies the discount in
`sCommerce.BeforeOrderCreate`, the last hook before a checkout or quick order is saved, whose listeners "may set order
attributes":

- `cost` is lowered by the discount. The payment schedule, the payment request and every payment method therefore see
  the discounted amount.
- `meta.avoucher.promo` records the codes (label, offer, amount), the uses, the discount of each line (`lines`, by
  `line_key`), the shipping discount, the total and the cost before. For lines with a tax rate, each line entry also
  holds `discount_net` (the part that lowers the tax base) and `tax_rate`.
- `totals.discount_gross` is set to the total discount, and `totals.grand_total` to the new cost if a tax listener set it.
- If a tax listener (`sCommerce.ResolveOrderTaxes`) supplied `tax_total` and every discounted line has a `tax_rate`, the
  tax part of the discount is taken off `tax_total` and the lines' `tax_amount`, and `tax_adjusted` is true. Otherwise
  the tax data is left as the listener wrote it, `tax_adjusted` is false, and a warning is logged. Line prices and the
  subtotals stay undiscounted.

When the order is placed, every code is checked again against the order. This covers the window, the code itself (voided
or expired since it was entered), the rules on the final lines and the delivery, the per-customer limit with the guest's email, and the reservation. If a code no longer applies,
the order is not saved and the customer gets the reason. The hook throws an `InvalidArgumentException`, which sCommerce
answers for checkout and quick orders alike. A customer is never charged more than the discount they were shown. The
`s_orders.meta` column (sCommerce migrations) is required; without it, codes are refused.

### Reservations and counting

A use moves through these states:

| State | When |
|---|---|
| `reserved` | The code was entered. It holds a slot for `promo.hold_minutes` (30), like a gift card hold. |
| `attached` | The order exists (`sCommerce.OrderCreated`). It no longer expires, because the order carries the discount. |
| `used` | The order is paid (`payment_status` paid). Counted exactly once. |
| `released`, `expired` | The code was removed, or the reservation expired before an order. |
| `cancelled` | A paid order was cancelled. The use is given back. |

- **Counting.** Every limit counts `used` plus held (`reserved` and `attached`) uses. The promotion, the code and the
  customer each keep their own counters. A slot is taken by one conditional `UPDATE` per counter
  (`used + reserved < max`), so two checkouts racing for the last use cannot both win. Every state change is a
  conditional `UPDATE` of the use's status, so it moves the counters exactly once. A unique index allows one use per
  promotion and order.
- **Why the sCommerce events, not aFina `PaymentCaptured`.** An order paid in full by gift card emits no aFina payment
  event, and a deposit is not a paid order. aVoucher counts on `sCommerce.OrderPaymentStatusChanged` and on
  `sCommerce.OrderCreated`. An order paid during checkout arrives as one merged `OrderCreated` that is already paid.
  `sCommerce.OrderCancelled` and `sCommerce.OrderDeleted` give the use back. These events are not durable, so the release
  command reconciles open orders: paid ones count, cancelled or deleted ones give the use back. A use also records the
  order identifier when the order is placed (it exists before the order id). If the request dies before the buffered
  `OrderCreated` is dispatched, the command finds the order by that identifier (for uses of the last 7 days) and binds the
  use to it. Every step is idempotent.
- **Expired reservation at order time.** If a slot is still free, the reservation is taken again under a new id. If
  another checkout took the last use meanwhile, the order is refused.
- **Unpaid orders keep their use** until they are paid, cancelled or deleted, however long that takes (for example a
  bank transfer). Cancel abandoned unpaid orders to free their uses and single-use codes.
- **Late payment after a release.** If an order's use was released (for example the order was cancelled) and the order
  is paid later anyway, the use is counted again even if that goes past the limit. The order carries the discount, so
  the count must reflect it.
- **Test orders** are counted like live ones, because the order's environment is known only when it is placed. They are
  shown apart in `stats`. Use a separate promotion for QA to keep live limits untouched.

`avoucher_journal` logs every step (`promo_reserved`, `promo_attached`, `promo_used`, `promo_released`,
`promo_expired`, `promo_cancelled`, plus created, code added, generated and disabled) with ids and amounts only.

### Limits of the sCommerce hook

Applying the discount after `sCommerce.ResolveOrderTaxes` has these limits until sCommerce offers a discount hook:

- The cart and checkout totals of sCommerce do not show the discount. The promo field shows the saving, and the order
  shows the discounted cost.
- Tax listeners compute on undiscounted lines. aVoucher corrects their totals only where the line rates are known.
- When a manager edits the products of an order, `OrderCostRecalculator` keeps the discount as a fixed amount, even for
  a percent code.

## Accounting

Selling a gift card creates a liability, not revenue; the revenue arises when the card is spent. Under EU VAT, a
multi-purpose voucher is taxed at redemption, not at sale. The package does no tax calculation.

Notes for the accountant and for the Dolibarr mapping, which belongs to aDolibarr and is not built here:

- **Sale of a card.** The order line is a customer advance, not revenue. Book it to a liability account ("gift cards
  outstanding"), without output VAT for a multi-purpose voucher. A single-purpose voucher (place of supply and VAT rate
  known at sale) is taxed at sale instead; the package does not tell the two apart.
- **Payment by card.** The `giftcard-live` ledger row and its Finance capture (method code `giftcard`) are a payment
  of the order, like a card or bank payment, but the counter-account is the liability above, not a bank account. The
  order's revenue and VAT are booked as usual, at redemption.
- **Refund onto a card.** A `refund` row from `giftcard` moves the amount back to the liability.
- **Unused balances.** Expired or never-spent balances stay a liability until the shop releases them under its local
  rules.
- **Test payments.** `giftcard-test` rows belong to test orders and are never exported.

Since 0.4.0 each gift card payment is an aFina Finance capture with its own `PaymentCaptured` (method code `giftcard`),
so an export that reads aFina payments sees it. Refunds onto a card are not recorded in Finance yet, because Finance has
no refund event; they are only in the sCommerce ledger and in `avoucher_credits`.

### Promo codes

A promo code is a price reduction before tax, not a payment and not a liability. Revenue and output VAT are booked on the
discounted amounts.

For the Dolibarr mapping (aDolibarr, not built here), **`meta.avoucher.promo` is authoritative**. Order lines keep their
undiscounted prices. `lines` holds each line's discount (gross, plus net and rate where known), `shipping` holds the
shipping discount, and `total` holds the sum, which `totals.discount_gross` repeats. Use one of these representations,
never both, or the discount is subtracted twice:

- a per-line reduction (Dolibarr `remise_percent`, or a lowered unit price) from `lines[line_key].discount`; or
- a negative discount line per VAT rate, so the VAT of each rate falls by the discount's tax part.

A gift card line is never discounted, so its liability booking is unaffected. The order's `cost` is the discounted
amount that the payments settle.

## AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) (`evolution-cms/emcp` 0.4) installed, an AI agent can look after
gift cards and promo codes through `avoucher.*` tools on eMCP's `content` server (`mcp.server`), acting as the manager
whose token it holds: the identity is `evo()->getLoginUserID('mgr')`, never an argument. Without eMCP nothing of
`src/Mcp` is loaded; `mcp.enabled = false` (`AVOUCHER_MCP=false`) switches the tools off. The `avoucher` skill in
`skills/avoucher/` teaches the agent the usual cases ("the customer did not get the code", "start a campaign") and
what it must not do. The tools build on aFina's shared admin and MCP layer (K23+): its manager identity, error
results and the write gate that refuses changes on an eMCP too old to gate them. The operations behind the tools
(`ElcreatorVoucher\Admin\Operations`) take aFina's `Access` and `WriteGate`, so a manager module can reuse them.

**Permissions.** aVoucher has no permission keys of its own, so the tools use aFina's: `afina_view` to read and
`afina_manage` to change anything. They are checked by eMCP's gate and again inside every tool. Like eMCP's gate, the
Administrator role (1) passes both without an explicit grant.

**No full code in any answer.** Cards are shown by their last 4 characters (`****-WP4C`). `last4` accepts exactly 4
characters, and error messages never repeat an argument. Generated single-use promo codes are written to a new file
under the site's storage directory (`avoucher/promo-codes/`, mode 0600), which the answer names; the codes are never
returned. Only a public promo code the owner chose is shown, in full whatever its shape. Reasons and promotion names
are stored with anything shaped like a code (12 or more code characters, grouped by `-`, `_` or spaces or not) masked
as `[code]`, and journal entries are shown from an allowlist of fields, masked the same way.

**Audit.** Every change needs a `reason`. It is kept in `avoucher_journal` with the actor `mcp:<user id>`
(`mcp_resend`, `mcp_promo_create`, `promo_disabled`, `voided`). Refusals are eMCP `ToolError` results (`forbidden`,
`not_found`, `invalid`, `refused`, `avoucher.conflict`, `avoucher.code_taken`, `avoucher.resend_failed`,
`avoucher.generate_failed`).

| Tool | Kind | Permission | Notes |
|---|---|---|---|
| `avoucher.giftcards` | read | `afina_view` | by `order` or `last4` (at most 20); nominal, balance, status, journal |
| `avoucher.promos` | read | `afina_view` | 50 per page; public codes only |
| `avoucher.promo.stats` | read | `afina_view` | one promotion or all |
| `avoucher.giftcard.resend` | write | `afina_manage` | the same codes, to the buyer or recipient only |
| `avoucher.promo.create` | write | `afina_manage` | optional public `code` (echoed) and `generate` (to a file) |
| `avoucher.promo.disable` | write | `afina_manage` | |
| `avoucher.giftcard.void` | destructive | `afina_manage` | unused cards only (balance equals nominal, not held); `confirm=true` |

Write tools need eMCP's write tools enabled and the `mcp:write` scope; the destructive one also the destructive switch
and `mcp:destructive`. On an eMCP too old to gate writes they are refused.

`avoucher.giftcard.void` follows the rule of `GiftCardVoids`: only a card whose balance still equals its nominal is
voided. A partly spent card is refused, so the owner settles it by hand. A card held by a checkout in progress is a
conflict; the check and the void run under the card row lock.

Make sure the storage directory is not served by the web server before generating codes through MCP. Evolution CMS
keeps it under `core/`, which its `.htaccess` protects on Apache; on nginx, deny `core/` explicitly.

## Events for external listeners

aVoucher fires and answers a few string events with array payloads for packages it does not depend on: an edge cache
(aCloudflare), a security and analytics package (aAnalytics) and aFina's data subject commands. They go through the
site's event dispatcher (`app('events')->listen('aVoucher.CodeRejected', fn (array $payload) => ...)`). Without
listeners they cost nothing. No payload carries a gift card or promo code, any part of one, or the guest link token.
With an aFina older than K30, `aVoucher.CodeRejected` is not fired and export and erase are not answered.

| Event | Direction | Payload or answer |
|---|---|---|
| `aCloudflare.CollectBypass` | aVoucher answers | `{paths: ["/avoucher/*"], cookies: [], query_params: [], waf_skip: false}` |
| `aVoucher.CodeRejected` | aVoucher fires | `{kind, reason, ip, at}` |
| `evo.SubjectData` | aFina fires, aVoucher answers | `{package: "aVoucher", locations: ["avoucher_recipients"], found, exported?, erased?}` or null |

- **`aCloudflare.CollectBypass`.** Everything under `avoucher/` is personal or tied to a session: the guest link page
  shows clear codes, and the code fields hold a checkout. The path sits under the site's base URL (`EVO_BASE_URL`).
  `waf_skip` is false: these are public entry points that a guessing client hits, so the WAF stays on.
- **`aVoucher.CodeRejected`** fires when a code entry at the gift card or promo code field is refused, also for a
  `giftcard_code` sent to a pay link. It does not fire when a placed order or a payment refuses a code entered
  earlier. `kind` is `giftcard` or `promo`. `reason` is one of:
  - `unknown`: no usable code of that kind (unknown, voided or expired). These are the entries a guessing client makes.
  - `rate_limited`: too many failed entries from the session or IP; the code was not checked.
  - `no_session`: no checkout session.
  - gift cards: `currency`, `no_balance`, `too_many` (cards in the checkout).
  - promo codes: `unavailable` (promotion not running, or the code is used up), `exhausted`, `customer_limit`,
    `not_stackable`, `too_many`, `currency`, `min_subtotal`, `not_applicable`; `invalid` when a code was lost to a
    concurrent checkout.

  The customer still gets one answer for `unknown`, `rate_limited`, `no_session` and `unavailable` (see
  [Brute-force protection](#brute-force-protection)). `ip` is the address the attempt limiter counts: `request()->ip()`, so
  configure trusted proxies, and `REMOTE_ADDR` only where no request object exists; null when unknown. `at` is the UTC time in the protocol format
  (`2026-12-07T10:00:00.000Z`). A listener that throws is skipped and never changes the answer to the customer.
- **`evo.SubjectData`** `{action: find|export|erase, subject: {email, user_id, external_ids[]}, dry_run}` comes from
  aFina's `afina:subject:*` commands. aVoucher answers only for the gift card recipient data held under
  `subject.email`, and answers null when it holds none.
  - `find` always counts (`found`); nothing is decrypted.
  - `export` adds the data under `exported`: name, email and message per card, as `RecipientData::export()` returns
    it but without the card's last 4 characters.
  - `erase` with `dry_run: false` deletes it and answers `erased`. It needs `actor` and `reason`, and keeps aFina's
    `erasure_id` in the journal. A missing `dry_run` counts as a dry run. Without an actor or a reason the listener
    throws, and aFina lists the package as failed.

  Export and erase are answered only while the owner has switched on aFina's `privacy.shared_subject` (off by
  default). This holds whoever fires the event. aVoucher reads the switch through aFina and has no switch of its own.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite borrows the autoloader of an Evolution CMS core and loads aFina from source.
