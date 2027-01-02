# Gift cards

## Selling a gift card

1. Create a product in sCommerce for each face value (for example 25 EUR and 50 EUR). Give it the **Virtual** type
   (enable it under *Available types*) and a SKU.
2. List the SKUs in the configuration (`gift_cards.skus` or `AVOUCHER_GIFT_CARD_SKUS=GIFT-25,GIFT-50`; all options: [Configuration reference](configuration.md)).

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
- Every code records its `issuer`. A site has one: the configured `issuer` (`shop` by default), see [Another issuer](#another-issuer).
- `avoucher_journal` logs every action (issued, mailed, resent, voided, recipient erased) with ids and amounts only.

### Another issuer

A site issues all its gift cards as one issuer, the setting `issuer` (`AVOUCHER_ISSUER`). When the setting changes, new
cards get the new issuer and nothing stored is rewritten. Cards that carry another issuer

- stay valid: they pay, are credited, expire and are listed like any other card, and their movements keep their issuer as `entity`;
- keep the treatment they have. A rule reaches a card only by the issuer stored with it, so a rule for the new issuer does
  not decide them. For cards not decided yet, enter their issuer in *Issuer* when you add the rule on the
  [manager page](#the-manager-page);
- are never given to another issuer. Set `issuer` once, before the first card is sold.

A rule or a proposal for an issuer that is neither the configured one nor on any gift card is refused: no card could match it.

## Delivery

**Email.** The codes are emailed as soon as they are issued. They go to the recipient named at checkout if there is one,
otherwise to the buyer's address, which is read from the order at send time and never stored. Mail goes through
`evo()->sendmail()` (the site's mail settings) behind `MailerInterface`; bind your own implementation to replace it. EVO
3.5.8+ writes every sent message, body included, to the Event Log; for gift card emails that entry is suppressed so the
codes stay out of the log. A card is marked as mailed only after the mail system accepted the message. A mail failure
is retried without issuing anything, and a repeated event sends nothing.

**Through aFina.** With an aFina that has `PackageMails`, the built-in mailer hands the e-mail to aFina, which sends it
with the site's mail settings and shows each attempt on its E-mail tab: kind "Gift cards" or "Gift cards sent again", who
got it (buyer or recipient), the order, the number of the card row, a masked address and the outcome. The subject, the
text, the codes and the guest link are not stored. A mailer class that the site put in place of EVO's `MODxMailer` is not
used on this way. With your own `MailerInterface` bound, or an older aFina, the
e-mail goes as before without a record there.

An e-mail whose answer got lost is retried like a failed one, so a buyer can rarely get it twice; the tab shows the
unclear attempt. When aFina refuses an address for good, the other addresses of the order still get their cards, and the
refused one is retried on the usual schedule.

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
[Events for external listeners](events.md#events-for-external-listeners)).

**Theme overrides.** Copy any view to `views/vendor/aVoucher/`:

- `codes.blade.php`: the list (classes `avoucher-codes*`);
- `guest.blade.php`: the guest page;
- `mail/giftcards.blade.php`: the email.

### Electronic delivery in aFina

With an aFina that has `ElectronicReasons`, aVoucher declares a gift card line as electronic with the reason `gift_card`. The shop then marks an order of such lines as delivered electronically, and the order shows "gift card code by e-mail". Only a line whose code really goes out by e-mail is declared: it must not need shipping, `delivery.mail` and `gift_cards.enabled` must be on. A card sold with physical goods (`require_virtual` off) is not declared. An older aFina without that class is not an error: nothing is declared and orders behave as before, so aVoucher needs no higher minimum version of aFina.

## Managers

### The manager page

aVoucher adds the tab **Gift cards** to aFina's module in the manager. It works without eMCP. `afina_view` shows it,
changes need `afina_manage`.

- **Find one card** by its id or the last 4 characters of its code. Several cards can end with the same 4: all are
  listed, 20 per page with their number, oldest first, with the order, the value and balance, the issue day, the state
  and whether the card is live or test, and you open the right one. A whole code is refused: it is not searched, shown
  again, or put into an address. On the opened card a person with `afina_manage` can:
  - **Void it**, when it is unused and no checkout holds it. The form names the card and the amount and needs a reason
    and a tick. If the balance, or what the card owes in the books, is not what the form showed, nothing is voided.
    Voiding cannot be undone. It gives no money back and changes no order, invoice or other document.
  - **Decide its treatment** from a day on (the issue day or later), with a reason, and a tick when another treatment
    was decided before. If somebody decided it after the form was opened, nothing is saved. Movements already recorded with a
    treatment keep it; those recorded as not decided are read with the first decision that covers their day. See
    [Treatments](accounting.md#treatments).
- **Expired cards that still owe money**, 20 per page: the card (`****-WP4C`), the order that sold it, the expiry day in
  the site's time zone, what it owes and its treatment.
- **Release** ends the liability of one card. The form names the card, the amount and the expiry day, says that it cannot
  be undone, and needs a reason and a tick. The amount and the day are checked again when it is sent: if the card was
  spent, extended, voided or released meanwhile, nothing is written and the page shows what is true now. There is no
  release of several cards at once. See [Expired cards](accounting.md#expired-cards).
- **Proposed treatment rules**, shown when there are any: what an AI agent [proposed](mcp.md), who and why, and how many
  cards not decided yet the rule would decide now. The oldest 10 are shown. **Approve** saves the rule with your reason
  and classifies these cards; it needs a tick, as it cannot be undone. If another number of cards would be decided by
  then, nothing is changed and the page shows the new number. **Decline** changes no card; a reason is optional.
- **Treatment of gift cards**: the approved rules, 50 per page, how many cards are not decided yet, and a form to add a
  rule, with the choice to apply it to cards not decided yet. See [Treatments](accounting.md#treatments).

Every change is recorded with the manager as `manager:<user id>`. The page needs aFina's manager module; the forms use the
routes of a hidden module `aVoucher`, so a role also needs `exec_module`, as for aFina's module itself.

### Console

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

The command also removes the address from aFina's e-mail log (see [Delivery](#delivery)), for all packages. If it cannot,
for example because aFina's erasure pepper is unreadable, it says so and fails; the recipient data of the cards is erased
already, and running it again finishes the job.

`RecipientData::export()` returns what is held. Erasing the recipient data keeps the cards valid. No buyer email or
name is stored apart from what aFina's e-mail log keeps (masked address and keyed hash).

Whoever fires `evo.SubjectData` to erase, aVoucher removes the address from the log too, before and after its own data and
also when it holds none. A failure there is reported as a failed package; repeat the erasure to finish.

With aFina K30+, `afina:subject:find|export|erase --email=ann@example.com` covers aVoucher too: aVoucher answers the
string event `evo.SubjectData` for the recipient data held under that email (see
[Events for external listeners](events.md#events-for-external-listeners)). It answers only for that recipient data. The link
of a card to the buyer's customer id (`avoucher_gift_cards.customer_id`, for the account list) and the keyed customer
hashes of promo code uses are not covered.

## Test payments

A test payment (aFina environment `test`) issues test cards. They are prefixed `TEST-`, flagged in the database, shown as
test cards and never match a live lookup. Live and test cards of the same order are kept apart.
