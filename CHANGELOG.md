# Changelog

## Unreleased

- Added: the **Gift cards** tab finds one card by its id or the last 4 characters of its code and lists all that fit. A
  person with `afina_manage` voids it (unused and not held, with a reason and a confirmation of the amount) or decides
  its treatment ([The manager page](docs/gift-cards.md#the-manager-page)). A whole code is never accepted or shown.
  For an expired card that still owes money the form points to the release, which dates its entry at the expiry.
- Changed: voiding a card also needs the amounts that were confirmed (`amount_minor`, `owed_minor`) and is refused when they
  changed. AI agents stay refused for voiding and classifying; the refusals and tool descriptions now name the page.
- Added: `avoucher.giftcards` finds one card by `card` (its id) and pages the cards found by `last4` (`page`, `found`); each card
  has `issued_on`, its issue day. **Upgrade:** run the migrations; one adds an index on `avoucher_codes.code_last4`.
- Changed: a refused form of the tab gives the reason back with anything shaped like a code masked.

- Changed: with sCommerce 1.4.2 a gift card is refused while another payment of the order is pending, as a submitted SEPA debit
  or one the provider did not answer; before, the order could be paid twice. The card is not debited and is free again.
  [What ends such a payment](docs/paying-with-gift-cards.md#a-pending-payment-on-scommerce-142), and when staff can.
- Changed: a card refused for that reason, with every sCommerce version, has its own text (`giftcard_payment_pending`); the
  `error_code` stays `ORDER_PAY_IN_PROGRESS`. A pending row that covers the whole order gets it too, no longer "nothing is due".
- Changed: a site has one issuer of gift cards, the setting `issuer`. A treatment rule or proposal for another one is refused,
  unless gift cards sold earlier carry it. No stored issuer changes; cards of another one stay valid and are decided by rules
  for their own issuer ([Another issuer](docs/gift-cards.md#another-issuer)).
- Fixed: money put back onto a gift card (a cancelled order, `OrderRefunds`, `GiftCardRefunds`) is recorded in aFina Finance as
  a refund of the card payment, in the same transaction and once per reference, with aFina 0.1.84 and later. Accounting
  packages now get a `PaymentRefunded` for it. If Finance refuses, the card is not credited. **Upgrade:** credits made
  before are not recorded afterwards; a later one of the same payment records its own amount only
  ([Refunds](docs/paying-with-gift-cards.md#refunds)). Own code that calls `GiftCardRefunds` directly locks the order row first.

- Changed: with an aFina that has `PackageMails`, gift card e-mails of the built-in mailer go through aFina and show on
  its E-mail tab, without codes, link or clear address. A mailer the site bound, or an older aFina, works as before.
  **Upgrade:** a mailer class put in place of EVO's `MODxMailer` is no longer used for these e-mails with such an aFina;
  bind your own `MailerInterface` to keep your own way of sending.
- Fixed: erasing a recipient (`avoucher:recipient:erase`, `evo.SubjectData`) removes the address from that log too.
- Fixed: when one payment paid several orders, an e-mail that fails no longer holds up the gift cards of the other orders.

- Fixed: on MariaDB with `explicit_defaults_for_timestamp` off (the default up to 10.9) the server gave the first required time of several tables
  `ON UPDATE CURRENT_TIMESTAMP`, so a later update of the row replaced it by the present time: a liability movement got
  the time it was numbered as `occurred_at`, a redemption's `expires_at` moved when it was updated. **Upgrade:** run migration
  `2026_12_27_000001_remove_avoucher_timestamp_on_update`; it keeps types and values and cannot restore a time already
  replaced.

- Fixed: a gift card is valid to the end of the day printed on it, not to the hour it was bought. Cards not expired yet
  get the same; expired cards and their recorded movements stay as they are. An `expiry` movement is dated at the end of
  that day in the card's time zone, also after the site's time zone changed; it keeps both as `occurred_ts` and `day_zone`.
  Movements recorded before keep their date and their `payload_hash`.
- Fixed: a promotion's start and end given with an offset keep the moment they name; the offset was dropped before.
  Without an offset they are the site's time, and the answer says so; a time the clocks skip in spring is
  refused. **Check promotions created earlier with an offset: they run by its wall time, and that cannot be detected.**
- Added: `expires_ts`, `starts_ts` and `ends_ts` (seconds since 1970 UTC) with the time zone they belong to (`day_zone`),
  so a change of `site_timezone` moves no card and no promotion. The older columns are still written. **Upgrade note: stop
  the workers, update, run the migrations, start the workers.** Existing rows get the present `site_timezone`, marked
  `assumed`. `avoucher:promo:stats` names promotions whose old time falls in the hour repeated in autumn.
- Changed: `avoucher.giftcards` adds `valid_until` (the printed day), and the promotion tools add `time_zone`, `time_note`
  and `unclear_times`. `PromoRepository::stats()` gives `starts_at` and `ends_at` with their offset.
- Fixed: checkout holds of gift cards and promo code reservations end at a moment (`expires_ts`, seconds since 1970 UTC), so
  they are freed neither early nor late when the clocks go back or `site_timezone` changes. Where only the older `expires_at`
  is there or was changed, the later moment it can mean counts.
- Fixed: a liability movement keeps the zone it was recorded in, so a change of `site_timezone` no longer changes its
  `occurred_at` and `payload_hash`. Hashes of existing movements stay as they are; the payload has no new keys.
- Added: `created_ts`, `captured_ts`, `released_ts`, `attached_ts` and `used_ts` on redemptions and promo uses, with
  `day_zone`, the zone of the row's latest event; new movements of every kind have `occurred_ts`. The older columns are
  still written. **Upgrade note: stop the workers and put the site in maintenance, update, run migration
  `2026_12_28_000001_add_avoucher_event_moments`, start again.** Existing rows get the present `site_timezone`, marked
  `assumed`, and no moment: they are read from the older column in that zone.
- Changed: `avoucher:promo:stats` names the time zone of a promotion's window.
- Added: voucher treatments. A manager approves how gift cards are treated (`single_purpose`, `multi_purpose`,
  `promotional`, `customer_credit`) per issuing entity and SKU from a day on, with the reason; a new card is classified by
  the rule in force, or stays `unknown` for review. Nothing is assumed: without a rule every card is `unknown`.
  Run the migrations.
- Added: liability movements. Issue, redemption (partial use included), restoration onto the card, refund of the sale,
  void and expiry each record one signed movement of what the card owes, in the transaction of the change and once per
  reference, with the card id and `****-last4`, the classification and the account mapping (`accounting.mappings`) in
  force. `LiabilityLedger::since()` gives them to an accounting consumer with their role (payment, discount, liability,
  release) and the voucher's tax point, numbered once committed so a consumer's cursor never skips a late commit.
  `LiabilityLedger::history()` pages through all of one card's movements, for a re-read after its classification.
- Added: MCP tools `avoucher.treatments`, `avoucher.treatment.approve`, `avoucher.giftcard.classify`, and
  `avoucher.giftcards` with `review=true`; cards show their treatment, liability and movements.
- Added: the sCommerce ledger row of a card payment carries `voucher_treatment` and `liability_movement` in its metadata.
- Added: with aFina 0.1.85 the Finance capture of a card payment, and so its `PaymentCaptured`, carries the card's
  treatment, its role (`payment`, `discount` for a promotional card, `review` while unknown) and the liability movement.
  A later classification does not change captures already made. An older aFina gets the capture as before.
- Added: aVoucher declares the voucher area in aFina's capability overview (aFina 0.1.85), in place of aFina's own line.
- Changed: an expired card keeps its liability until a person releases it. The new setting `accounting.expiry_release`
  (`AVOUCHER_EXPIRY_RELEASE`) is `manual` by default; `automatic` lets the scheduled `avoucher:giftcards:expiry` release
  every expired card. **Upgrade note: the default changed. If you ran that command from an earlier build and want it to
  keep releasing, set `automatic`; with `manual` it only lists the cards.** Movements already released stay as they are,
  and neither setting touches the holder's balance or books income.
- Added: expired cards that still owe money are listed by `avoucher.giftcards` with `expired=true` and by
  `avoucher:giftcards:expiry`. A person releases one on the manager page or with the command's
  `--release=<card id> --actor=<who>`, after confirming the amount and the expiry day. The MCP tool
  `avoucher.giftcard.release` always refuses an AI agent (`refused`, 403) and names the manager page.
- Changed: `avoucher.giftcard.void` now always refuses an AI agent (`refused`, 403), as voiding cannot be undone. A
  person must do it and there is no page for it yet. `GiftCardVoids::voidUnused()` is unchanged.
- Added: a **Gift cards** tab in aFina's manager module, which needs no eMCP. It lists the expired cards that still owe
  money, releases one of them (`afina_manage`, a reason and a confirmation that names the amount; amount and expiry day are
  checked again when it is sent), and shows and adds treatment rules.
- Changed: only a person decides how gift cards are treated. `avoucher.treatment.approve` and `avoucher.giftcard.classify`
  now always refuse an AI agent (`refused`, 403) and name the manager page. Treatments already recorded stay.
- Added: the MCP tool `avoucher.treatment.propose` stores a rule for a person to decide; it classifies no card and moves no
  liability. The **Gift cards** tab lists the open proposals with who proposed them, why and how many cards not decided yet each would
  classify now; a person approves (nothing is changed if that number is another one by then) or declines.
  `avoucher.treatments` with `proposals=true` shows agents what became of them. A declined or approved rule cannot be
  proposed again unchanged, and calls made at the same time store one proposal. Run the migrations.
- Fixed: a gift card issued while a treatment rule is being approved either takes the rule or is among the cards the approval
  counts and classifies; it could stay `unknown` before. Issuing waits for a running approval. Run the migrations.
- Added: `avoucher.giftcards` with `expired=true` gives `expired_on`, the day a release confirms, in the site's time zone;
  `avoucher.treatments` takes `page` and says with `truncated` when there are more rules.
- Changed: `GiftCardVoids::voidUnused()` checks the balance again under the card row lock before voiding.

- Fixed: with sCommerce after 1.4.2 a placed order can again be paid by gift card when it was placed with another method, and its
  rest with another method than the one saved in the order. That sCommerce's pay link takes only the saved method and drops
  the gift card code, so aVoucher has links of its own: `POST /avoucher/order/giftcard` and `POST /avoucher/order/pay`.
  **If your theme shows buttons of several methods for a placed order, replace them with `[!aVoucherOrderPay!]` or post them to
  `/avoucher/order/pay`.** With sCommerce 1.4.2 the old buttons keep working.
- Fixed: a gift card is no longer debited for an order cancelled, returned, refunded or disputed meanwhile, nor while an earlier
  payment of the order is on its way, e.g. a submitted SEPA debit (sCommerce after 1.4.2).
- Changed: with aFina's locked read of the money on its way (`PaymentQueries::onItsWay()`) and sCommerce after 1.4.2, a gift
  card takes only what is due beyond submitted payments and captures the sCommerce ledger does not show yet, and nothing
  while a part of it is unknown; a method change is refused meanwhile. An older aFina works as before.
- Added: the snippet `[!aVoucherOrderPay!]` shows what is due on an order, the gift card form and a button per online method.
- Added: gift card lines whose code goes out by e-mail are declared to aFina as electronic with the reason `gift_card` (`ElectronicReasons`).
  Not declared: lines that need shipping, or with `delivery.mail` or `gift_cards.enabled` off. An older aFina without the registry works as before.
- Added: Manager icon constants `MODULE_ICON` (Tabler, for 3.6) and `MODULE_ICON_FALLBACK` (Font Awesome 5, for 3.5).
- Changed: the package switch is `enabled` (`AVOUCHER_ENABLED`, was `enable` / `AVOUCHER_ENABLE`). Off, aVoucher registers nothing in the core
  (consumers, payment source and method, promo bridge, snippets, routes, commands, MCP tools) except the data subject
  listener and `avoucher:recipient:erase`.

- Docs: `docs/configuration.md` lists every option with its environment variable, default and where it is set; a test keeps it complete.
- Changed: README shortened with a one-sentence pitch; requirements detail moved to docs.

- Removed: the promo code guard no longer probes the old sCommerce `order-events` feature; sCommerce 1.4.2 and PHP 8.4
  with the order classes are enough.
- With `redeem.enabled=false` the `giftcard` method row of `s_payment_methods` is switched off at boot, so the method
  disappears from checkout and pay links without `--disable`; it is switched back on only if aVoucher switched it off.
- Gift cards can be switched off: `gift_cards.enabled` (`AVOUCHER_GIFT_CARDS`) stops issuing new cards, `redeem.enabled`
  (`AVOUCHER_REDEEM`) or an inactive sCommerce `giftcard` method row stops code entry, holds, the cart widget and the
  pay form. Credit-back and refunds of orders already paid by card keep working.
