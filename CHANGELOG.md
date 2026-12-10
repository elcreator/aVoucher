# Changelog

## Unreleased

- Gift cards can be switched off: `gift_cards.enabled` (`AVOUCHER_GIFT_CARDS`) stops issuing new cards, `redeem.enabled`
  (`AVOUCHER_REDEEM`) or an inactive sCommerce `giftcard` method row stops code entry, holds, the cart widget and the
  pay form. Credit-back and refunds of orders already paid by card keep working.
