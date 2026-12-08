# Videos

Short clips of aVoucher on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand, Hearth & Co.:
gift cards bought and spent, promo codes, the console, AI agents through eMCP and the booking in Dolibarr.
Payments run on a local Stripe Checkout mock, so no real money moves. Click a clip for the MP4. The files live in
[elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/evo-shop-demo), where
[the full gallery](https://github.com/elcreator/videoassets/blob/main/evo-shop-demo/README.md) shows the whole stand.

## The buyer

### Buying a gift card
Nothing to ship. Once paid, aVoucher issues the code at once: on the thank-you page and by email.

[![Buying a gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.mp4)

### Payment methods at checkout
Details filled in from the account; card and SEPA Direct Debit come from aFina, the gift card from aVoucher, in the order the admin set.

[![Payment methods at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.mp4)

### A gift card at checkout
The card pays up to its balance; the order waits for the rest on its *Pay your order* page.

[![Gift card at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/06-gift-card-at-checkout.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/06-gift-card-at-checkout.mp4)

### Paying the rest
The part the gift card did not cover is paid by card: two payments, one paid order.

[![Paying the rest](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/07-pay-the-rest.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/07-pay-the-rest.mp4)

### Promo code
`HOME10` takes 10 % off the goods before tax; a gift card in the cart is not discounted.

[![Promo code](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/08-promo-code.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/08-promo-code.mp4)

## The seller

### Two payments, one order
HOME-1003: a gift card and a card, two ledger rows, balance due 0.00.

[![Two payments](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.mp4)

### Payments of an order
Order 3: a gift card and a card payment with their provider facts and the Dolibarr order; no customer data.

[![Payments by order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/21-afina-payments-by-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/21-afina-payments-by-order.mp4)

### Cancelling credits the gift card back
The admin cancels an order paid with a gift card; aVoucher books a refund row in the order's ledger and the money is back on the card.

[![Cancel credits the gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/55-cancel-credits-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/55-cancel-credits-gift-card.mp4)

## The console

### Gift cards of an order, and a resend
`avoucher:giftcards` shows only the last 4 characters; `--resend` mails the same code again, nothing new issued.

[![Gift cards CLI](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/45-gift-cards-cli.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/45-gift-cards-cli.mp4)

### Two mails, one code
Mailpit: the first mail and the resent one carry the same card.

[![Gift card mail](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/46-gift-card-mail.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/46-gift-card-mail.mp4)

### A promo campaign
`avoucher:promo:create` WINTER15 (15 %, once per customer), then 100 single-use codes written to a file, never to the screen.

[![Promo campaign](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/47-promo-campaign.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/47-promo-campaign.mp4)

### Promo statistics and disabling
Usage per promotion, then WINTER15 is disabled with a reason, its codes with it.

[![Promo stats and disable](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/48-promo-stats-disable.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/48-promo-stats-disable.mp4)

## AI agents through eMCP

### A gift card by its last 4 characters
`avoucher.giftcards`: masked code, balance and journal, never the code.

[![Gift card lookup](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/31-mcp-gift-card-lookup.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/31-mcp-gift-card-lookup.mp4)

### Promo statistics
`avoucher.promo.stats`: used, reserved and discount given, test orders counted apart.

[![Promo stats](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/34-mcp-promo-stats.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/34-mcp-promo-stats.mp4)

## In Dolibarr (with aDolibarr)

### A gift card is an advance
A candle and a 50 EUR gift card: the card is sold at 0 % VAT; VAT is due when it is spent on goods.

[![Gift card liability](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/38-dolibarr-gift-card-liability.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/38-dolibarr-gift-card-liability.mp4)

### Promo before VAT, gift card as payment
HOME10 lowers the price before VAT; the gift card is the payment method, not a discount.

[![Promo and gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/39-dolibarr-promo-and-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/39-dolibarr-promo-and-gift-card.mp4)

### An order paid only with a gift card
A mug paid in full with a gift card: in Dolibarr the line keeps its 20 % VAT and the payment method is *Gift card*.

[![Gift card only order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/54-dolibarr-gift-card-only-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/54-dolibarr-gift-card-only-order.mp4)
