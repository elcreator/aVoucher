# Changelog

## Unreleased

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
