# Accounting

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
