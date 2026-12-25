---
name: avoucher
description: Looks after an Evolution CMS shop's gift cards and promo codes through aVoucher eMCP tools. Use when a customer did not get a gift card code, asks about a card's balance, or the owner wants to start, check or stop a promo code campaign. Do NOT use for editing orders, refunds of card payments or reading full codes.
version: "1.0.0"
license: MIT
compatibility: Evolution CMS 3.5.9+ with evolution-cms/emcp, elcreator/afina and elcreator/avoucher installed; an MCP client connected to the site's eMCP server
metadata:
  tags:
    - evolution-cms
    - mcp
    - gift-cards
    - promo-codes
    - scommerce
  package: elcreator/avoucher
---

# aVoucher via eMCP

## Purpose

aVoucher issues gift cards for paid orders, takes them as payment at checkout, and
runs promo code campaigns (a discount before tax). The tools let you find a
customer's cards, email them again, and create, check or stop promotions, acting
as the manager who owns the eMCP token.

You never see a full code. Cards appear as `****-WP4C` (the last 4 characters);
generated promo codes go to a file on the server that only the owner fetches.
Only a public promo code the owner chose (such as `SUMMER10`) is shown.

## When to Use

Use when the owner says a customer did not get the gift card email, asks what is
left on a card, wants a card of a refunded order voided, or wants to start, check
or end a promo code campaign.

Do NOT use for editing orders or prices (sCommerce), for refunding money paid by
card (an order cancellation credits it back automatically), for changing a card's
balance, or to find out a full code: there is no tool for that, by design.

## Prerequisites

- `tools/list` contains `avoucher.*` tools. Otherwise eMCP, aFina or aVoucher is
  missing, or the manager lacks `afina_view`.
- aVoucher uses aFina's permissions: reading needs `afina_view` and the
  `mcp:read` / `mcp:call` scopes. Changes need `afina_manage`, eMCP write tools
  enabled and `mcp:write`; `avoucher.giftcard.void` and
  `avoucher.giftcard.release` also destructive tools and `mcp:destructive`.

## Instructions

1. **Never ask for or send a full code.** If the customer quotes one, use only its
   last 4 characters (`last4`). Never put a code into a reason or a promotion name.
2. **Find the card first** with `avoucher.giftcards`, by `order` (preferred) or
   `last4`. Check `status`, `usable`, `balance` and `mailed`, and the `journal`
   (issued, mailed, resent, redeemed, credited, voided).
3. **Every change needs `reason`**: the owner's words, kept in the journal with
   the manager (`mcp:<id>`). Only `avoucher.giftcard.release` takes it as optional:
   leave it out when the owner gave none.
4. **Resend, do not reissue.** `avoucher.giftcard.resend` emails the same codes to
   the buyer or the recipient named at checkout. It never takes another address;
   if the email address was wrong, the owner corrects it in the order or in the
   recipient data.
5. **Voiding is final.** `avoucher.giftcard.void` voids one unused card only. Say
   which card (`****-WP4C`, order) and that the code stops working for good, wait
   for the owner's explicit yes, then call with `confirm=true`. A partly spent card
   is refused: the owner settles it by hand.
6. **Treatments are the owner's decision.** Never choose single-purpose,
   multi-purpose, promotional or customer credit yourself. List cards waiting for
   one with `avoucher.giftcards` `{"review": true}`, ask the owner (or their
   accountant), then propose the rule with `avoucher.treatment.propose`, with the
   reason in their words. A proposal changes nothing: tell the owner to approve or
   decline it in the manager (aFina module, tab Gift cards) and how many cards it
   would classify now (`unknown_cards`). `avoucher.treatment.approve` and
   `avoucher.giftcard.classify` always refuse you, even after the owner's yes: do
   not try them. One card alone waits for a person. If a person declined a rule, do
   not propose it again; `avoucher.treatments` `{"proposals": true}` shows what was decided and why.
7. **Expired cards are released only on the owner's word.** List those that still owe
   money with `avoucher.giftcards` `{"expired": true}`. Call `avoucher.giftcard.release`
   without `confirm` first, tell the owner the card, amount and expiry day it answers,
   and that it cannot be undone. After an explicit yes call it with `confirm=true` and
   that `amount_minor` and `expired_on`. Never release a list in one go on a general yes, and never say
   that the amount is income: that is the accountant's call. If the tool is not
   allowed, the owner can release the card in the manager: aFina module, tab Gift cards.
8. **Promotions:** confirm the rule with the owner before `avoucher.promo.create`
   (percent or amount with currency, limits, dates). A public code is echoed back;
   single-use codes (`generate`) are written to the file named in the answer.

## Typical cases

### "The customer didn't get the code"

1. `avoucher.giftcards` `{"order": "1001"}`. No cards: the order is not paid in
   full yet (cards wait for full payment) or sold no gift card; check with aFina
   (`afina.delivery.list` `{"order": "1001"}`).
2. Cards exist and `mailed: false`, or the customer lost the email:
   `avoucher.giftcard.resend` `{"order": "1001", "reason": "customer did not get the email"}`.
3. Tell the owner how many cards were emailed (`emailed`). The codes are also on
   the order's thank-you page and in the customer's account.

### "Start a campaign"

1. Agree the rule with the owner: name, `percent` or `amount` + `currency`,
   optional `min_subtotal`, `skus`, `max_uses`, `starts` / `ends`.
2. `avoucher.promo.create` with a public `code` (such as `WINTER15`) for a code
   everyone types, or `generate` for single-use codes; plus `reason`.
3. For generated codes, tell the owner the file under the site's storage
   directory (`generated.file`); they fetch it from the server and delete it after use.
4. Later: `avoucher.promo.stats` `{"promotion": <id>}` for paid orders, reservations
   and the discount given; `avoucher.promo.disable` to end it early.

## Tools

| Tool | Kind | Key arguments |
|---|---|---|
| `avoucher.giftcards` | read | `order`, `last4`, `review` or `expired` (with `page`), `source`, `environment`, `journal` |
| `avoucher.promos` | read | `status`, `page`, `limit` (max 50) |
| `avoucher.promo.stats` | read | `promotion` |
| `avoucher.giftcard.resend` | write | `order`*, `source`, `reason`* |
| `avoucher.promo.create` | write | `name`*, `percent` or `amount` + `currency`, `min_subtotal`, `skus`, `categories`, `max_uses`, `max_uses_per_customer`, `starts`, `ends`, `stackable`, `shipping`, `code`, `generate`, `reason`* |
| `avoucher.promo.disable` | write | `promotion`*, `reason`* |
| `avoucher.giftcard.void` | destructive | `card`* (id from `avoucher.giftcards`), `reason`*, `confirm`* |
| `avoucher.treatments` | read | `entity`, `proposals` (the proposed rules instead), `page` |
| `avoucher.treatment.propose` | write | `treatment`*, `from`* (YYYY-MM-DD), `sku` (`*`, exact or `GIFT-*`), `entity`, `reason`* |
| `avoucher.treatment.approve` | write | people only: always refuses an agent |
| `avoucher.giftcard.classify` | write | people only: always refuses an agent |
| `avoucher.giftcard.release` | destructive | `card`*, `confirm`, `amount_minor` and `expired_on` (both with `confirm`), `reason` |

`*` required.

## Limitations

- No tool shows, changes or reissues a code, changes a balance or refunds money.
- Generated promo codes are never returned; they are only in the file on the server.
- Test cards (`TEST-…`, `environment: test`) belong to test orders.

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| No `avoucher.*` tools | eMCP, aFina or aVoucher missing, `mcp.enabled` off, or no `afina_view` | Install, enable, grant the permission |
| `forbidden` | Manager lacks `afina_view` / `afina_manage`, or no manager identity | Ask the owner to grant it |
| HTTP `403` `tool_denied` / `scope_denied` | Write or destructive tools off, or the token lacks the scope | Enable in MCP settings; recreate the token |
| `invalid` on `last4` | More than the last 4 characters were sent | Send only the last 4 |
| `avoucher.code_taken` | The public code exists already | Choose another code |
| `avoucher.conflict` | Already disabled, void or released, a checkout holds the card, or an expired card was extended, expired on another day or owes another amount | Re-read and decide again |
| `refused` on void | The card is partly spent | The owner settles it by hand |
| `avoucher.resend_failed` | Mail or order source failed | Try later; check the mail settings |
