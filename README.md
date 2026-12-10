# aVoucher

Gift cards and promo codes for Evolution CMS shops, built on the aFina integration kernel.

The package handles two kinds of code on one shared code engine:

- A **gift card** is prepaid money. It is a means of payment and a liability of the shop until it is spent.
- A **promo code** is a discount. It lowers the price before tax and is never a payment.

The two never share a booking path: a gift card is never a discount, and a promo code is never a payment.

This release issues gift cards for paid orders, delivers them at once, and lets customers pay with them at checkout. It
also lets customers enter promo codes at checkout (see [Promo codes](docs/promo-codes.md)).

## Features

- Gift cards are products listed by SKU. Codes are issued once per unit when the order is fully paid, then mailed to
  the buyer or to a named recipient.
- Codes appear on the thank-you page, in the customer account and behind a signed guest link. Only a keyed hash, a
  sealed copy and the last 4 characters are stored.
- Customers pay with gift cards at checkout: the balance is held, partial payment works, and up to 3 cards combine.
  Each payment is an aFina Finance capture plus an sCommerce ledger row, and a cancelled order credits the card back.
- Promo codes: percent or fixed amount, minimum order, SKU or category scope, usage limits, validity window and
  stacking. The discount is applied before the order is saved and counted once the order is paid.
- Brute-force limits per session and IP, and one answer for every invalid code.
- Test payments issue `TEST-` cards, which pay only test orders.
- Artisan commands (`avoucher:giftcards`, `avoucher:promo:*`) and `avoucher.*` MCP tools for AI agents.

## Requirements

PHP 8.3+, Evolution CMS 3.5.9+ and aFina with Finance (K21+). sCommerce 1.4.2+ is the shop (it needs PHP
8.4). Issuing reaches the shop only through aFina's order provider. Paying with a card records an aFina Finance capture
and a row of the sCommerce payments ledger (`PaymentFlow`). It is wired only when sCommerce, PHP 8.4 and aFina Finance
are present; without them the package loads and issues cards as before. The
rest of an order that the cards do not cover is paid through aFina's sCommerce payment methods. Promo codes are applied
to orders only when sCommerce reports its order events (`supportsIntegration('order-events')`) on PHP 8.4.

## Install

aVoucher is a Composer package (`elcreator/avoucher`) that you install into an Evolution CMS core next to aFina, for
example through `core/custom/composer.json`. Its service provider registers itself through Laravel package discovery.
Public defaults live in `config/aVoucher.php` and are merged under `cms.settings.aVoucher`. Then run the migrations:

```
php artisan migrate
```

## Quick start

1. Create a **Virtual** sCommerce product with a SKU for each face value, and list the SKUs:
   `AVOUCHER_GIFT_CARD_SKUS=GIFT-25,GIFT-50`.
2. Put the uncached snippet on the thank-you page and in the customer account:
   ```
   [!aVoucherCodes!]
   [!aVoucherCodes? &for=`account`!]
   ```
3. Let customers pay with a gift card. Add the payment method:
   ```
   php artisan avoucher:giftcards:payment-method
   ```
   Put the uncached code field in the cart or checkout template:
   ```
   [!aVoucherGiftCard!]
   ```
   Schedule the release command, for example every 5 minutes:
   ```
   php artisan avoucher:giftcards:release-holds
   ```
   To switch gift cards off, set `AVOUCHER_GIFT_CARDS=false` (no new cards) and `AVOUCHER_REDEEM=false` (no payment),
   also run `php artisan avoucher:giftcards:payment-method --disable` so the sCommerce method row is inactive,
   see [Switching gift cards off](docs/paying-with-gift-cards.md#switching-gift-cards-off).
4. For promo codes, add `[!aVoucherPromo!]` to the cart or checkout and create a promotion:
   ```
   php artisan avoucher:promo:create "Summer sale" --code=SUMMER10 --percent=10
   ```

Buy a gift card product and pay the order. The code appears on the thank-you page and arrives by email, and
`php artisan avoucher:giftcards <order>` lists it by its last 4 characters (`****-WP4C`).

## Known limits

- sCommerce lists payment methods from the active `s_payment_methods` rows and does not ask the method class. With
  `AVOUCHER_REDEEM=false` the gift card method reports itself inactive and refuses every payment, but a checkout
  that lists the row still shows it: run `php artisan avoucher:giftcards:payment-method --disable` as well.

## Documentation

- [Gift cards](docs/gift-cards.md): selling, issuing, code storage, delivery, the console, recipient data and test cards.
- [Paying with a gift card](docs/paying-with-gift-cards.md): checkout setup, partial payments, aFina Finance and the
  sCommerce ledger, holds and races, brute-force protection and refunds.
- [Promo codes](docs/promo-codes.md): promotions, rules, the console, checkout setup, how the discount reaches the order
  and how uses are counted.
- [Accounting](docs/accounting.md): gift cards as a liability, promo codes before tax, notes for the Dolibarr mapping.
- [AI agents (MCP)](docs/mcp.md): the `avoucher.*` eMCP tools, permissions and audit.
- [Events for external listeners](docs/events.md): edge cache bypass, rejected codes and data subject requests.

## Videos

Clips of aVoucher on the evo-shop-demo stand: [docs/videos.md](docs/videos.md).

[![Buying a gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.mp4)

## Tests

```
AFINA_PATH_TEST=/path/to/aFina EVO_CORE_PATH_TEST=/path/to/evolution/core php /path/to/evolution/core/vendor/pestphp/pest/bin/pest --no-coverage
```

The suite borrows the autoloader of an Evolution CMS core and loads aFina from source.

## Contributing and security

Issues and pull requests are welcome on [GitHub](https://github.com/elcreator/aVoucher). Please report a security
problem privately to the maintainer instead of opening a public issue.

## License

[GPL-3.0-or-later](LICENSE)
