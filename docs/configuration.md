# Configuration reference

Every option of aVoucher in one place. Each row says where the option is set. The sections linked in the last column describe what the option does in detail.

The aFina kernel has its own options (secrets, retention, minimisation, events). They are not repeated here: see [aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md).

## Where options are set

aVoucher has no settings screen in the manager (its [tab in aFina's module](gift-cards.md#the-manager-page) works with cards and treatment rules, not options), no connection form fields, no EVO system settings and no permission keys of its own. All options are set in files:

| Place | What goes there |
| --- | --- |
| Environment variable (server environment or the core `.env` file) | The options with an `AVOUCHER_*` name below. |
| `core/custom/config/cms/settings/aVoucher.php` | Any key of `config/aVoucher.php`, including those that have no environment variable. |
| Snippet parameters | Only `&for` of `[!aVoucherCodes!]`. |

The package defaults live in `config/aVoucher.php` and are merged under `cms.settings.aVoucher`. Do not edit that file in `vendor`; copy the keys you change to the override file:

```php
<?php

return [
    'issuer' => 'my-shop',
    'codes' => ['length' => 12, 'group' => 4],
];
```

The merge is shallow: the package calls `mergeConfigFrom`, which merges only the top-level keys. A section (`codes`, `gift_cards`, `redeem`, `promo`, `mcp`, `delivery` or `accounting`) that you set in the override file replaces the whole default section. Keys you leave out of it are not taken from `config/aVoucher.php` and not from the environment variables. So when you override one key of a section, copy the whole section and set every key in it. The example above sets both `codes` keys for this reason.

### Precedence

1. A key in `core/custom/config/cms/settings/aVoucher.php` wins.
2. Otherwise the environment variable, where the option has one.
3. Otherwise the default in `config/aVoucher.php`.

An environment variable is read only in `config/aVoucher.php`. If you set the same key in the override file, the variable is ignored for that key. A section you override must be complete, as described above.

### When a change takes effect

Settings are read when the application boots. After you change a file or a variable, restart long-running processes (queue workers, PHP-FPM or Octane workers) so they boot again. If you cache the configuration, clear that cache. Nothing needs a database change, and codes already issued are not touched, except that `key` must never change once codes exist.

Values are clamped when read: counts and minutes are at least 1, `valid_days` is at least 0.

## General

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `enabled` | `AVOUCHER_ENABLED` | bool, `true` | When `false`, aVoucher registers nothing in the core except its data subject listener and the `avoucher:recipient:erase` command: no event consumers, payment source or method, snippets, routes, commands, Manager pages or MCP tools. Migrations, config and language files stay. See [Turning the package off](../README.md#turning-the-package-off). |
| `issuer` | `AVOUCHER_ISSUER` | string, `shop` | Who issues the codes: one issuer per site, stored with every code. Set it before the first card is sold; [cards of another issuer](gift-cards.md#another-issuer) keep theirs. |
| `key` | `AVOUCHER_KEY` | string, empty | 32 random bytes (base64 or 64 hex characters) that key the code lookup hashes and guest links. Empty: a key is generated once and stored encrypted with the aFina secret. Never change it once codes exist. See [How codes are stored](gift-cards.md#how-codes-are-stored). |
| `codes.length` | `AVOUCHER_CODE_LENGTH` | int, `16` | Characters per code without separators. At least 12. |
| `codes.group` | none | int, `4` | Group size the code is shown in, for example `ABCD-EFGH-IJKL-MNOP`. |

## Gift cards

See [Gift cards](gift-cards.md).

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `gift_cards.enabled` | `AVOUCHER_GIFT_CARDS` | bool, `true` | Issue new gift cards. Off: paid orders get none; cards already issued still work. See [Switching gift cards off](paying-with-gift-cards.md#switching-gift-cards-off). |
| `gift_cards.skus` | `AVOUCHER_GIFT_CARD_SKUS` | list of strings, empty | SKUs (variant or product SKU) that sell a gift card. The variable is a comma separated list, for example `GIFT-25,GIFT-50`. The unit price is the face value. See [Selling a gift card](gift-cards.md#selling-a-gift-card). |
| `gift_cards.require_virtual` | none | bool, `true` | Issue only for lines that need no shipping (sCommerce Virtual or Service type). |
| `gift_cards.issue_on` | none | list of strings, `['final', 'manual']` | Payment ledger kinds that issue cards. A deposit is not full payment, so it does not. See [Issuing](gift-cards.md#issuing). |
| `gift_cards.paid_statuses` | none | list of ints, `[3]` | Order payment statuses (the shop's own codes) that mean fully paid. Cards wait for one. In sCommerce, 3 is paid. |
| `gift_cards.valid_days` | `AVOUCHER_GIFT_CARD_VALID_DAYS` | int, `0` | Days a card stays valid after issue, to the end of the last day in the site's time zone. 0 means no expiry. Check the minimum your jurisdiction requires. |
| `gift_cards.max_per_line` | none | int, `50` | Upper bound of cards per order line, against a mistyped quantity. |
| `gift_cards.recipient_fields.name` | none | string, `gift_recipient_name` | Checkout contact field (sCommerce `user_info`) with the recipient's name. |
| `gift_cards.recipient_fields.email` | none | string, `gift_recipient_email` | Contact field with the recipient's email. Cards of the order go there instead of to the buyer. |
| `gift_cards.recipient_fields.message` | none | string, `gift_message` | Contact field with the personal message. See [Recipient and privacy](gift-cards.md#recipient-and-privacy). |

## Delivery

See [Delivery](gift-cards.md#delivery).

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `delivery.mail` | none | bool, `true` | Email the codes as soon as they are issued. With an aFina that has `PackageMails` and no own `MailerInterface` bound, the e-mail goes through aFina and shows on its E-mail tab. See [Delivery](gift-cards.md#delivery). |
| `delivery.guest_link_days` | `AVOUCHER_GUEST_LINK_DAYS` | int, `30` | Days a guest link from the email stays valid. At least 1. |
| `delivery.order_source` | none | string, `scommerce` | Order source of the storefront pages (thank-you page and account). |

## Paying with a gift card

See [Paying with a gift card](paying-with-gift-cards.md).

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `redeem.enabled` | `AVOUCHER_REDEEM` | bool, `true` | Gift card as a payment method. Off, or the sCommerce method row `giftcard` inactive: no code entry, no holds, no widget, not offered at checkout. Credit-back of orders already paid by card keeps working. |
| `redeem.hold_minutes` | `AVOUCHER_HOLD_MINUTES` | int, `30` | Minutes a card entered at checkout stays held for that checkout. Afterwards the money is free again. See [Balance, holds and races](paying-with-gift-cards.md#balance-holds-and-races). |
| `redeem.max_cards` | none | int, `3` | Cards one checkout may combine. |
| `redeem.attempts.session.max` | none | int, `5` | Failed code entries per session before every entry is refused. |
| `redeem.attempts.session.minutes` | none | int, `15` | Length of the sliding window of the session limit. |
| `redeem.attempts.ip.max` | none | int, `20` | Failed code entries per IP address before every entry is refused. |
| `redeem.attempts.ip.minutes` | none | int, `60` | Length of the sliding window of the IP limit. See [Brute-force protection](paying-with-gift-cards.md#brute-force-protection). |
| `redeem.credit_on_cancel` | none | bool, `true` | Credit the gift card payments of an sCommerce order back onto the cards when the order is cancelled. See [Refunds](paying-with-gift-cards.md#refunds). |
| `redeem.rest_url` | `AVOUCHER_REST_URL` | string, empty | Optional page to pay the rest when the cards do not cover the order. `{order}` is the order identifier. Put `[!aVoucherOrderPay!]` on it. |

## Promo codes

See [Promo codes](promo-codes.md).

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `promo.hold_minutes` | `AVOUCHER_PROMO_HOLD_MINUTES` | int, `30` | Minutes a code entered at checkout keeps its reserved use. Once the order exists, the use waits for payment or cancellation. See [Reservations and counting](promo-codes.md#reservations-and-counting). |
| `promo.max_codes` | none | int, `3` | Codes one order may combine. Only promotions marked stackable combine at all. |
| `promo.generate_max` | none | int, `10000` | Upper bound of single-use codes per `avoucher:promo:generate` run. |

## AI agents (MCP)

See [AI agents (MCP)](mcp.md).

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `mcp.enabled` | `AVOUCHER_MCP` | bool, `true` | Offer the `avoucher.*` tools through eMCP when it is installed. |
| `mcp.server` | none | string, `content` | eMCP server handle the tools join. |

## Accounting

See [Accounting](accounting.md). Treatments are approved by a manager (on the manager page; an AI agent may only propose), never in the config.

| Key | Environment variable | Type, default | Meaning |
| --- | --- | --- | --- |
| `accounting.mappings` | none | map, empty | Account and tax code per approved treatment and movement kind (or `*`), from your accountant, for example `'multi_purpose' => ['issue' => ['account' => '2851', 'tax_code' => 'MPV'], '*' => ['account' => '2851']]`. Each movement keeps the mapping in force when it was recorded. Empty: movements carry no mapping. See [Liability movements](accounting.md#liability-movements). |
| `accounting.expiry_release` | `AVOUCHER_EXPIRY_RELEASE` | string, `manual` | What happens to the money an expired card still owes. `manual`: it stays owed until a person releases the card. `automatic`: the scheduled `avoucher:giftcards:expiry` releases it. Any other value counts as `manual`. The holder's balance stays either way. See [Expired cards](accounting.md#expired-cards). |

## Other places

| Where | What |
| --- | --- |
| Snippet `[!aVoucherCodes? &for=`account`!]` | `&for` is `thankyou` (default) or `account`. The snippets `[!aVoucherGiftCard!]` and `[!aVoucherPromo!]` take no parameters. |
| Snippet `[!aVoucherOrderPay? &order=`<identifier>`!]` | Pays a placed order or its rest. `&order` defaults to the request field `order`. See [Paying a placed order](paying-with-gift-cards.md#paying-a-placed-order). |
| sCommerce payment methods | The method row `giftcard` is created by `php artisan avoucher:giftcards:payment-method`. Switching it off in the sCommerce admin has the same effect as `redeem.enabled = false`. |
| Scheduler | Run `php artisan avoucher:giftcards:release-holds`, for example every 5 minutes, and, with `accounting.expiry_release` set to `automatic`, `php artisan avoucher:giftcards:expiry` once a day when cards expire. With `manual` that command only lists the cards. |
| Permissions | None of its own. The console and MCP tools use aFina's `afina_view` and `afina_manage`. |
| aFina minimisation policy | aVoucher adds an allowlist policy for its consumers unless you configured one for the same consumer id under `cms.settings.aFina.minimisation.recipients`. See [aFina configuration](https://github.com/elcreator/aFina/blob/main/docs/configuration.md). |
