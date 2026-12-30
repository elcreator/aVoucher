# Accounting

Selling a gift card creates a liability, not revenue; the revenue arises when the card is spent. The package does no
tax calculation and assumes no treatment: how each card is treated is the owner's (or accountant's) decision, recorded
in aVoucher, see [Treatments](#treatments). Under EU VAT a multi-purpose voucher is taxed when it is spent and a
single-purpose voucher when it is sold ([legal basis](legal-basis.md)).

Notes for the accountant and for the Dolibarr mapping, which belongs to aDolibarr and is not built here (see also
[What a consumer does with a movement](#what-a-consumer-does-with-a-movement)):

- **Sale of a card.** The order line is a customer advance, not revenue. Book it to a liability account ("gift cards
  outstanding"), without output VAT for a multi-purpose voucher. A single-purpose voucher (place of supply and VAT rate
  known at sale) is taxed at sale instead; the card's approved [treatment](#treatments) tells the two apart.
- **Payment by card.** The `giftcard-live` ledger row and its Finance capture (method code `giftcard`) are a payment
  of the order, like a card or bank payment, but the counter-account is the liability above, not a bank account. The
  order's revenue and VAT are booked as usual, at redemption.
- **Refund onto a card.** A `refund` row from `giftcard` moves the amount back to the liability.
- **Unused balances.** Expired or never-spent balances stay a liability until the shop releases them under its local
  rules, see [Expired cards](#expired-cards). aVoucher books no income by itself.
- **Test payments.** `giftcard-test` rows belong to test orders and are never exported.

Since 0.4.0 each gift card payment is an aFina Finance capture with its own `PaymentCaptured` (method code `giftcard`),
so an export that reads aFina payments sees it. Money put back onto a card is a
[Finance refund](paying-with-gift-cards.md#refunds) of that capture, with its own `PaymentRefunded` (aFina 0.1.84 and later).

## Promo codes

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

## Treatments

A manager records how gift cards are treated: a rule on the [manager page](gift-cards.md#the-manager-page). An AI agent
can only propose a rule there ([AI agents](mcp.md)), with `avoucher.treatment.propose`; a proposal has no effect until a
person approves it. aVoucher never picks a treatment itself and keeps no default.

| Treatment | Meaning | The voucher's own tax point |
| --- | --- | --- |
| `single_purpose` | Place of supply and tax are known when the card is sold ([LB-VOUCHER-SPV](legal-basis.md#lb-voucher-spv-single-purpose-voucher)) | `issue` |
| `multi_purpose` | Any other card that pays for goods or services ([LB-VOUCHER-MPV](legal-basis.md#lb-voucher-mpv-multi-purpose-voucher)) | `redemption` |
| `promotional` | Given away, nothing was paid for it: using it lowers the price | `none` |
| `customer_credit` | Money owed to the customer, such as a refund kept as credit | `none` |
| `unknown` | Not decided yet; waits for a manager | unknown |

- **One issuer.** A site has one issuer of gift cards, the configured `issuer`. A rule or a proposal for another one is
  refused, unless gift cards sold earlier carry it, see [Another issuer](gift-cards.md#another-issuer).
- **A rule** names the issuing entity (the configured `issuer`), a SKU pattern (`*`, an exact SKU, or a prefix ending in
  `*`), the treatment, the first day it applies, the reason and who approved it. A new card takes the rule in force on
  its issue day: the most specific SKU pattern (exact, then prefix, then `*`, so an exception survives a later general
  rule), then the latest first day, then the latest approval. A rule with
  treatment `unknown` sends new cards back to review. Rules are never changed or deleted; a later one supersedes.
- **A card's classification** keeps the treatment, the day it applies from, the entity, the SKU, the source (`rule`,
  `manager`, or `none` for unknown), the rule and the reason. A later classification is added beside it and applies from
  its own day.
- **Unknown stays unknown.** A card issued without a rule, and every card issued before treatments were recorded, is `unknown`. It is issued,
  paid with and refunded as usual. `avoucher.giftcards` with `review=true` lists these cards. An
  approved proposal, or a rule added with the choice to apply it to cards not decided yet, classifies those of the rule's entity issued from its first
  day on for which it is the rule in force, as for a card issued now: a more specific rule keeps its cards, even one
  that leaves them `unknown` (an older card has no SKU recorded and matches only a rule for `*`). A card issued at the
  same moment is not missed: issuing waits until the approval is saved, then takes the new rule.
- **No global tax assumption.** The treatments are the EU VAT notions. For a shop outside the EU, or a card the
  accountant cannot place, leave it `unknown` or use the treatment the accountant names. aVoucher derives no rate, tax
  code or country from a treatment.

## Liability movements

Every change of what a card owes its holder is one row of `avoucher_liability_movements`, written in the same
transaction as the change and unique by its reference, so a retried capture, credit or event delivery finds the row
instead of writing another one. A change rolled back leaves no movement.

| Kind | When | Amount | Reference |
| --- | --- | --- | --- |
| `issue` | A paid order issued the card | + face value | `issue:<card id>` |
| `redemption` | The card paid (part of) an order; `partial` when a balance is left | − amount paid | `redemption:<redemption id>` |
| `restoration` | A payment went back onto the card (cancelled order, `OrderRefunds`) | + amount credited | `credit:<credit id>` |
| `refund` | The order that sold the card was refunded and the unused card voided (`GiftCardVoids`) | − what it owed | `refund:<card id>` |
| `void` | A person voided the card (there is [no page](mcp.md) for it yet; agents no longer may) | − what it owed | `void:<card id>` |
| `expiry` | What an expired card still owed was released, by a person or automatically ([Expired cards](#expired-cards)), dated at the expiry | − what it owed | `expiry:<card id>:<last movement>` |
| `opening` | First movement of a card issued before movements were recorded: what it owed then | + balance | `opening:<card id>` |
| `reinstatement` | An expired card is used again (its expiry was extended by hand): what the expiry released is owed again | + released amount | `reinstatement:<card id>:<last movement>` |
| `classification` | The card was classified after it had movements; no amount | 0 | `classification:<classification id>` |

- **Identifiers.** A movement names the card by its id (`avoucher_codes.uuid`) and `****-WP4C`, never by its code, and
  links the redemption, the credit and the order. Many movements of one card, and the cards of one order paid by several
  cards and another method (split tender), stay apart.
- **What the card owes** after a movement is `liability_minor`. It equals the card's balance until the card is
  voided or its expiry is released: the release ends the liability, but the holder's balance is kept, because whether the card may still be
  used follows the shop's local rules. Money credited onto an expired card is a new liability that waits for the
  next release.
- **Recorded, not recomputed.** Each movement keeps the treatment of the card on its day and the account mapping
  (`accounting.mappings`) in force when it was written. A later rule, classification or mapping changes later movements
  only; a movement recorded without a mapping keeps none, and the accountant maps it. A movement recorded as `unknown`
  was no decision yet: once the card is classified it shows the first classification that covers its day
  (`classified_later`) and the mapping the `classification` movement kept (`mapping_source: classification`), so its
  `payload_hash` changes once; a later classification of the card changes later movements only.
  The `classification` movement comes after the consumer's cursor: on it, read all the card's movements again with
  `LiabilityLedger::history($cardId, $after, $limit)` (the card id is the movement's `card.id`; oldest first, pass `next`
  back as `$after` until a page is empty). A consumer books a movement only once its treatment is known.
- **Expiry** by itself writes no movement: only a release does, see below.

### Expired cards

A card is valid to the end of the day printed on it, in the time zone kept with the card (`day_zone`: the site's when it
was issued). `expires_ts` is the last second of that day. The checkout, the list below and the release use the same limit.
A later change of the site's time zone changes no card. Cards that had expired before this rule keep the time they expired at.

An expired card keeps its liability until it is released. `accounting.expiry_release` (`AVOUCHER_EXPIRY_RELEASE`) says
who releases it:

| Setting | What happens |
| --- | --- |
| `manual` (default, and any other value) | Nothing is released until a person releases the card |
| `automatic` | `php artisan avoucher:giftcards:expiry` releases every expired card that still owes money. Schedule it once a day when cards expire (`gift_cards.valid_days`) |

- **The list.** The [manager page](gift-cards.md#the-manager-page), `avoucher.giftcards` with `expired=true` ([AI agents](mcp.md)), or `php artisan avoucher:giftcards:expiry`
  with the setting `manual`, lists every expired card that still owes money with its id, `****-last4`, the amount and
  the expiry day. The amount is what the card owes, which can differ from its balance.
- **Releasing one card.** Only a person releases: *Release* on the manager page (permission `afina_manage`), or on the
  server `php artisan avoucher:giftcards:expiry --release=<card id> --actor=<who>`. An AI agent is
  [always refused](mcp.md). Both show the card, the amount and the expiry day first and release only after a
  confirmation; the command releases nothing without someone to answer. The page requires a reason, the command takes one
  if given. A card extended, voided or released meanwhile, or one that owes another amount or expired on another day than
  the confirmed ones, is refused and nothing is written.
- **What is written.** The same `expiry` movement for both settings, once, dated at the last second the card was valid, so on the printed day in the card's time zone
  (kept with the movement as `occurred_ts` and `day_zone`), also after the site's time zone changed. Its `occurred_at` carries the
  offset of that zone: take the day from its date as written, not after converting it to another zone. A person's release has
  that person as its actor and an `expiry_released` entry in `avoucher_journal`. It cannot be undone, but an extended
  card that pays again owes the amount again (`reinstatement`).
- **What is not touched.** The holder's balance, by either setting. Movements released before the setting changed stay.
- **What it means.** The movement says that the liability ended, not that there is income. aVoucher books nothing in an
  accounting service. Whether and when an expired balance becomes income, whether tax is due on it, and whether the
  holder may still use or reclaim it differ by country (**unverified**: aVoucher has checked no country's rule). Ask your
  accountant before you release a card or switch to `automatic`.

### What a consumer does with a movement

`Elcreator\aVoucher\Accounting\LiabilityLedger::since($afterSequence, $limit, 'live')` returns live movements in order,
each with a `sequence` for the consumer's cursor and a `payload_hash`. Test movements are only returned for `test`.
Call it outside a database transaction. A movement gets its `sequence` when `since()` first sees it committed, so one
whose transaction commits late still comes after the cursor; until then it shows `sequence: null` elsewhere (a card's
movements). The `payload_hash` leaves `sequence` out, so numbering does not change it.
`occurred_at` is given in the zone kept with the movement (`day_zone`), so neither it nor the hash changes when the site's
time zone does. Movements from before that zone was kept have the zone the site had at the update, marked `assumed`.

| `role` | Meaning |
| --- | --- |
| `liability` | Money now owed to the holder: book to the liability account, not to revenue |
| `payment` | The card paid an order: a payment against the liability, not a discount and not revenue of its own |
| `discount` | A promotional card was used: a price reduction of the order, not a payment |
| `release` | The liability ends without a payment (void, refund of the sale, expiry); how it is booked is the accountant's call |
| `memo` | For the record only: an opening balance, or any movement of a promotional card other than its use |
| `review` | Unknown treatment: do not book; wait for a manager |

To book revenue and tax once: the order's revenue and tax are booked from the order, never from a movement. For a
`tax_point` of `issue` (single-purpose) the tax was due when the card was sold, so the part of an order a `payment` of
that card covers carries no tax again; for `redemption` (multi-purpose) the order's own tax applies. A retried delivery
finds the same movement (same `reference` and `payload_hash`).

The sCommerce ledger row of a card payment carries `voucher_treatment` and `liability_movement` (the movement's id) in
its metadata.

### What a card payment tells aFina

With aFina 0.1.85 and later, the Finance capture of a card payment carries the card's treatment, and `PaymentCaptured`
publishes it as `treatment`. Nothing else of the capture changes, and an older aFina gets the capture as before.

| Member | Value |
| --- | --- |
| `role` | `payment` (single-purpose, multi-purpose, customer credit), `discount` (promotional) or `review` (unknown) |
| `voucher_treatment` | The treatment the redemption movement recorded, see [Treatments](#treatments) |
| `movement_ref` | The id of that movement (`id` in `LiabilityLedger::since()` and `history()`) |

How a consumer reads it:

- **`payment`** pays the order against the gift card liability, not a bank account. For `single_purpose` the part of the
  order it covers carries no tax again ([LB-VOUCHER-SPV](legal-basis.md#lb-voucher-spv-single-purpose-voucher)); for
  `multi_purpose` the order's own tax applies ([LB-VOUCHER-MPV](legal-basis.md#lb-voucher-mpv-multi-purpose-voucher)).
- **`discount`** lowers the price of the order. Finance and the sCommerce ledger still count it as money captured for the
  order, so the order shows as paid.
- **`review`** book nothing yet. aVoucher does not guess a treatment.
- **A capture never changes.** When a manager classifies the card later, no new `PaymentCaptured` is sent. The
  `classification` movement tells the consumer: read the card's movements again with `LiabilityLedger::history()` and
  take the treatment of the movement whose `id` is the capture's `movement_ref`.
- **No `treatment`** means that the payment was recorded by an older aVoucher or aFina, or without a movement, not that it is a plain payment.
  Look for its movement by the reference `redemption:<provider_ref>`; a payment from before movements has none.
- **Refunds onto a card** are a `PaymentRefunded` without a treatment: `parent_provider_ref` is the redemption id, so take
  the treatment of that capture. The movement of the refund is `credit:<provider_ref>`, kind `restoration`.

aVoucher also declares the voucher area in aFina's capability overview (`CapabilityRegistry::siteOverview()`): it
classifies cards by the rules a person approved, and unknown cards need a manager. Without aVoucher, or with it switched
off, aFina's own line for vouchers stays.

Gaps today:

- **Every card payment is an aFina Finance capture** (method code `giftcard`), whatever the treatment: a promotional
  card's use has the role `discount`, but a connector that does not read the role still exports it as a payment. With
  such a connector, book a promotional card's use from its movement and reverse the payment by hand, or do not give out
  promotional cards.
- **aDolibarr** maps gift cards by SKU (`voucher_skus`) and payments by method code; it reads neither
  these movements nor the treatment of a capture, so it cannot tell a single-purpose card from a multi-purpose one. The
  accountant uses `avoucher.giftcards` (movements per card) and books them by hand.

Promo codes are discounts and never write a movement (see below).
