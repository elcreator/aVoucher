# Promo codes

A promo code lowers the price of an order before tax. It is never a payment: it writes nothing to the payments ledger and
emits no payment event. Promo codes and gift cards share the code engine (keyed-hash lookup, journal, `issuer`), the code
field's brute-force limit and the release command, nothing else.

## Promotions and codes

A **promotion** is the discount rule. It has any number of **codes**:

- **A chosen public code**, such as `SUMMER10`, that everyone may type. It is letters A-Z and digits (spaces, `-` and `_`
  are ignored), 4 to 32 characters. Anything else is refused, so `ÉTÉ10` never silently becomes `T10`. It is looked up by
  its keyed hash like any code. Because it is public, it also keeps a display copy (`SUMMER-10` as typed), which customers
  and managers see. A code that already exists, as any type, is refused.
- **Generated single-use codes** for campaigns (flyers, newsletters, partner lists). Each one is used once. They are
  secrets like gift card codes: only the keyed hash, a sealed copy and the last 4 characters (`****-WP4C`) are stored.

Each promotion records its `issuer` (`shop` today), like gift cards, so a future marketplace can let sellers issue their own.

## Rules

| Rule | Field | Notes |
|---|---|---|
| Percent or fixed amount | `discount_type`, `percent_bp` (basis points: 1250 = 12.5 %), `amount_minor` + `currency` | A fixed amount applies only to orders in its currency; a percent applies in any currency. |
| Minimum order value | `min_subtotal_minor` (in `currency`) | The goods subtotal: product lines without gift cards, deposits and shipping. |
| Product scope | `skus`, `category_ids` | Empty means every product. A line is in scope when its variant or product SKU is listed, or the product is in a listed sCommerce category or one of its subcategories. |
| Usage limits | `max_uses`, `max_uses_per_customer` | Counted per paid order (see below). |
| Validity window | `starts_at`, `ends_at` | `ends_at` is exclusive. Exact moments, see [Times](#times). |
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

## Managers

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

### Times

`--starts` and `--ends` (`starts` and `ends` of `avoucher.promo.create`) take a time with an offset, such as
`2026-12-10T00:00:00Z`, which means that moment on any site. A time without one is read in the site's time zone, the
Evolution CMS setting `site_timezone`, and the answer says so. In the hour that happens twice when the clocks go back, a
time without an offset is refused, also when it names a zone such as `Europe/Bratislava`; so is a time in the hour the clocks skip in spring, which does not exist.

The moment is stored in `starts_ts` and `ends_ts` (seconds since 1970 UTC), and the zone in `day_zone`, so a later change
of the site's time zone moves no promotion. `starts_at` and `ends_at` still hold the wall time in that zone; if one is
changed by hand, it counts. A promotion made before these columns existed whose time falls in the repeated hour is named
by `avoucher:promo:stats` and `avoucher.promo.stats` (`unclear_times`), with the moment it is read as: the same one as before.
An offset dropped by an earlier version cannot be detected: check promotions that were created with one.

## Setting up the checkout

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
reasons given under [How the code is entered](paying-with-gift-cards.md#how-the-code-is-entered).

**One answer for invalid codes.** An unknown, voided, disabled, out-of-window or used-up single-use code gets the same
answer (HTTP 422, `PROMO_INVALID`). So does an entry blocked by the brute-force limit, which is the gift card limit
(`redeem.attempts`): failed entries in either field count together. Only a proven code answers more precisely:
`PROMO_MIN_SUBTOTAL`, `PROMO_NOT_APPLICABLE` (scope), `PROMO_CURRENCY`, `PROMO_EXHAUSTED`, `PROMO_CUSTOMER_LIMIT`,
`PROMO_NOT_STACKABLE` or `PROMO_TOO_MANY`. The field checks the code against the current cart and shows the saving. The
order total in the cart itself is not lowered (see [Limits of the sCommerce hook](#limits-of-the-scommerce-hook)).

Entering the same code again changes nothing, so the discount never doubles. This holds for a single-use code too: the
session's own reservation does not make it look used up.

## How the discount reaches the order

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

## Reservations and counting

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

## Limits of the sCommerce hook

Applying the discount after `sCommerce.ResolveOrderTaxes` has these limits until sCommerce offers a discount hook:

- The cart and checkout totals of sCommerce do not show the discount. The promo field shows the saving, and the order
  shows the discounted cost.
- Tax listeners compute on undiscounted lines. aVoucher corrects their totals only where the line rates are known.
- When a manager edits the products of an order, `OrderCostRecalculator` keeps the discount as a fixed amount, even for
  a percent code.
