# aVoucher

Gift cards and promo codes for Evolution CMS shops, built on the aFina integration kernel.

The package handles two kinds of code on one shared code engine:

- A **gift card** is prepaid money. It is a means of payment and a liability of the shop until it is spent.
- A **promo code** is a discount. Promo codes come in a later release; the schema already has the `promo` type.

The two never share a booking path.

This release issues gift cards for paid orders and delivers them at once. Redeeming a card at checkout comes in a later
release.

Requirements: PHP 8.3+, Evolution CMS 3.5.9+ and aFina. sCommerce 1.4.2+ is the shop (it needs PHP 8.4). aVoucher
reaches the shop only through aFina's order provider and does not need aSync.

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

## Refunds

Voiding the unused cards of a refunded order needs a refund event from aFina Finance, which does not exist yet.
`GiftCardVoids::voidUnused()` is the extension point for a future refund subscriber. It voids cards that are still
unspent and keeps partly spent ones for the operator.

## Accounting

Selling a gift card creates a liability, not revenue; the revenue arises when the card is spent. Under EU VAT, a
multi-purpose voucher is taxed at redemption, not at sale. The package does no tax calculation.

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite borrows the autoloader of an Evolution CMS core and loads aFina from source.
