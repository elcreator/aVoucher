# aVoucher

aVoucher helps Evolution CMS shop owners sell gift cards and run promo codes by issuing, delivering and redeeming codes on one shared code engine on top of the [aFina](https://github.com/elcreator/aFina) integration kernel.

[![Buying a gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.mp4)

A **gift card** is prepaid money (a means of payment and a liability); a **promo code** is a discount before tax. They never share a booking path.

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
- A tab in aFina's manager module to [find, void or classify one card, and for expired cards and treatment rules](docs/gift-cards.md#the-manager-page).
- Artisan commands (`avoucher:giftcards`, `avoucher:promo:*`) and `avoucher.*` MCP tools for AI agents.

## Requirements

PHP 8.3+, Evolution CMS 3.5.9+ and aFina 0.1.85 or newer with Finance. Paying with cards and promo codes need sCommerce 1.4.2+ on PHP 8.4; without them the package loads and issues cards. Details: [Requirements in detail](docs/paying-with-gift-cards.md#requirements-in-detail).

## Install

aVoucher is a Composer package (`elcreator/avoucher`) that you install into an Evolution CMS core next to aFina. Its
service provider registers itself through Laravel package discovery.
Public defaults live in `config/aVoucher.php` and are merged under `cms.settings.aVoucher`.

```sh
cd core
php artisan package:installrequire elcreator/avoucher "*"
php artisan migrate
```

The CMS's own command adds the package to `core/custom/composer.json` and puts the previous state back when the
installation fails.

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
   Put `[!aVoucherOrderPay!]` on the thank-you page, so a customer can
   [pay the rest](docs/paying-with-gift-cards.md#paying-a-placed-order) with another method.
   Schedule the release command, for example every 5 minutes:
   ```
   php artisan avoucher:giftcards:release-holds
   ```
   To switch gift cards off, set `AVOUCHER_GIFT_CARDS=false` (no new cards) and `AVOUCHER_REDEEM=false` (no payment),
   the sCommerce method row is switched off with it automatically, see [Switching gift cards off](docs/paying-with-gift-cards.md#switching-gift-cards-off).
4. For promo codes, add `[!aVoucherPromo!]` to the cart or checkout and create a promotion:
   ```
   php artisan avoucher:promo:create "Summer sale" --code=SUMMER10 --percent=10
   ```

Buy a gift card product and pay the order. The code appears on the thank-you page and arrives by email, and
`php artisan avoucher:giftcards <order>` lists it by its last 4 characters (`****-WP4C`).

## Documentation

- [Configuration reference](docs/configuration.md): every option, its environment variable and where it is set.
- [Gift cards](docs/gift-cards.md): selling, issuing, code storage, delivery, the console, recipient data and test cards.
- [Paying with a gift card](docs/paying-with-gift-cards.md): checkout setup, partial payments, aFina Finance and the
  sCommerce ledger, holds and races, brute-force protection and refunds.
- [Promo codes](docs/promo-codes.md): promotions, rules, the console, checkout setup, how the discount reaches the order
  and how uses are counted.
- [Accounting](docs/accounting.md): voucher treatments, liability movements, promo codes before tax, notes for the Dolibarr mapping.
- [Legal basis](docs/legal-basis.md): the law behind the treatments.
- [AI agents (MCP)](docs/mcp.md): the `avoucher.*` eMCP tools, permissions and audit.
- [Events for external listeners](docs/events.md): edge cache bypass, rejected codes and data subject requests.

## Videos

More clips of aVoucher on the [evo-shop-demo](https://github.com/elcreator/evo-shop-demo) stand: [docs/videos.md](docs/videos.md).

## Turning the package off

Set `AVOUCHER_ENABLED=false` (config key `enabled`). aVoucher then registers nothing in the core: no event consumers,
no gift card payment method or promo code bridge, no snippets, routes, console commands (except
`avoucher:recipient:erase`), Manager pages or MCP tools. Migrations, config and language files stay. The data subject
listener also stays, so erasure and export still cover the data stored while the package was on.

Events published while the package is off are not queued for it and do not arrive after it is switched on again. To
pause only temporarily, pause the package consumer in Manager (Deliveries); the queue then keeps filling. For a staging copy of a site, set `AVOUCHER_ENABLED=false`.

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
