# Paying with a gift card

## Setting up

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

## How the code is entered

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

## What happens at checkout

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

## aFina Finance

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
shape, without a connection or provider account. Consumers such as aDolibarr therefore see a card payment
like any other payment. In aDolibarr the method code is `giftcard`: the default trigger (`sales_order.export_on =
payment_captured`) exports the order, and `sales_order.export_on_by_payment_method` can give `giftcard` its own trigger.
Map the method to a Dolibarr payment mode whose account is the gift card liability, not a bank account (see
[Accounting](accounting.md)).

The capture needs Finance in the same database connection as aVoucher's tables. Without Finance the gift card payment
method is not wired, and a refused capture refuses the payment. A card is never debited without its Finance fact.

## The sCommerce ledger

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
provider of their parent row. These payments are not in aFina Finance, so a Finance-based export (aDolibarr) does
not know them; book them from the sCommerce ledger.

A hold is never written to the ledger as `pending` or `authorized`. sCommerce counts such rows as allocated money, so an
abandoned checkout would block paying the order with another method. Holds live only in aVoucher's tables.

## Balance, holds and races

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

## Brute-force protection

Failed code entries are counted per session (5 in 15 minutes) and per IP address (20 in 60 minutes); see
`redeem.attempts`. Both are stored only as keyed hashes. The IP limit is the one that holds, because a guessing client
can drop its session cookie. The client IP comes from the request, so configure trusted proxies on sites behind a proxy.

An unknown, voided, expired or rate-limited code gets the same answer (HTTP 422, `GIFTCARD_INVALID`). The lookup runs in
every case. A code is found by its HMAC, never compared in clear. A valid card answers with a different message only once
the code is proven: another currency than the cart, no available balance, or too many cards.

## Test and live

A test card (`TEST-…`) pays only test orders, and a live card only live orders. The environment is the order's stored
checkout context (`meta.integration`), checked when the card is captured. Entering a code alone is not enough, because
the order's environment is fixed only when it is placed. A mismatch releases the hold and gets the `GIFTCARD_INVALID`
answer.

## Switching gift cards off

All options are in the [Configuration reference](configuration.md).

Two independent settings, both on by default:

| Setting | Env | Off means |
| --- | --- | --- |
| `gift_cards.enabled` | `AVOUCHER_GIFT_CARDS` | Paid orders issue no new cards. Cards already issued keep working. |
| `redeem.enabled` | `AVOUCHER_REDEEM` | The gift card is not a payment method: code entry and holds are refused with the usual invalid-code answer, `[!aVoucherGiftCard!]` renders nothing, the pay form is not offered. |

An inactive `giftcard` row in sCommerce `s_payment_methods` (`active = 0`) switches the payment off the same way;
a missing row does not. With `redeem.enabled=false` aVoucher switches an active `giftcard` row off itself when the
shop boots (sCommerce lists methods from active rows only), so the method is gone from checkout lists and pay links, and
switches it back on when redemption returns, but only if it switched it off. `php artisan avoucher:giftcards:payment-method --disable`
is an admin's choice and is never undone automatically. To switch gift cards off entirely set `AVOUCHER_GIFT_CARDS=false` and `AVOUCHER_REDEEM=false`.
Orders already paid by card are not affected: credit-back on cancellation and refunds keep working. Promo codes
are not affected either.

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

## Requirements in detail

Issuing reaches the shop only through aFina's order provider. Paying with a card records an aFina Finance capture
and a row of the sCommerce payments ledger (`PaymentFlow`). It is wired only when sCommerce, PHP 8.4 and aFina Finance
are present; without them the package loads and issues cards as before. The rest of an order that the cards do not
cover is paid through aFina's sCommerce payment methods. Promo codes are applied to orders with sCommerce 1.4.2 on PHP 8.4.
