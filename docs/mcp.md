# AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) (`evolution-cms/emcp` 0.4) installed, an AI agent can look after
gift cards and promo codes through `avoucher.*` tools on eMCP's `content` server (`mcp.server`), acting as the manager
whose token it holds: the identity is `evo()->getLoginUserID('mgr')`, never an argument. Without eMCP nothing of
`src/Mcp` is loaded; `mcp.enabled = false` (`AVOUCHER_MCP=false`) switches the tools off. The `avoucher` skill in
`skills/avoucher/` teaches the agent the usual cases ("the customer did not get the code", "start a campaign") and
what it must not do. The tools build on aFina's shared admin and MCP layer (K23+): its manager identity, error
results and the write gate that refuses changes on an eMCP too old to gate them. The operations behind the tools
(`ElcreatorVoucher\Admin\Operations`) take aFina's `Access` and `WriteGate`, so the
[manager page](gift-cards.md#the-manager-page) uses the same ones, without eMCP and its gate.

**Permissions.** aVoucher has no permission keys of its own, so the tools use aFina's: `afina_view` to read and
`afina_manage` to change anything. They are checked by eMCP's gate and again inside every tool. Like eMCP's gate, the
Administrator role (1) passes both without an explicit grant.

**No full code in any answer.** Cards are shown by their last 4 characters (`****-WP4C`). `last4` accepts exactly 4
characters, and error messages never repeat an argument. Generated single-use promo codes are written to a new file
under the site's storage directory (`avoucher/promo-codes/`, mode 0600), which the answer names; the codes are never
returned. Only a public promo code the owner chose is shown, in full whatever its shape. Reasons and promotion names
are stored with anything shaped like a code (12 or more code characters, grouped by `-`, `_` or spaces or not) masked
as `[code]`, and journal entries are shown from an allowlist of fields, masked the same way.

**What only a person decides.** How cards are treated in the books cannot be undone, and other packages book by it. So an
agent may only propose a rule, with `avoucher.treatment.propose`; `avoucher.treatment.approve` and
`avoucher.giftcard.classify` always refuse an agent (`refused`, 403), whatever its permissions, scopes or `confirm`. A
person approves or declines the proposal on the [manager page](gift-cards.md#the-manager-page). A rule a person decided
is not taken again from an agent with the same issuer, SKU, treatment and first day (`avoucher.proposal_decided`).

**Audit.** Every change needs a `reason`, except `avoucher.giftcard.release`, where it is optional. It is kept in `avoucher_journal` with the actor `mcp:<user id>`
(`mcp_resend`, `mcp_promo_create`, `promo_disabled`, `voided`, `treatment_proposed`,
`expiry_released`; a person's decisions on the manager page as `treatment_rule`, `classified`, `treatment_proposal_approved` and
`treatment_proposal_declined`, with the actor `manager:<user id>`). Refusals are eMCP `ToolError` results (`forbidden`,
`not_found`, `invalid`, `refused`, `avoucher.conflict`, `avoucher.proposal_decided`, `avoucher.code_taken`, `avoucher.resend_failed`,
`avoucher.generate_failed`).

| Tool | Kind | Permission | Notes |
|---|---|---|---|
| `avoucher.giftcards` | read | `afina_view` | by `order`, `last4`, `review=true` (cards whose treatment is unknown, with their count; at most 20) or `expired=true` (expired cards that still owe money, with `owed_minor` and `expired_on`, their count and the setting; 20 per `page`); nominal, balance, status, treatment, liability, journal and liability movements (the last 20 each; `movements_truncated` when older movements exist, read them with `LiabilityLedger::history()`) |
| `avoucher.promos` | read | `afina_view` | 50 per page; public codes only |
| `avoucher.promo.stats` | read | `afina_view` | one promotion or all |
| `avoucher.giftcard.resend` | write | `afina_manage` | the same codes, to the buyer or recipient only |
| `avoucher.promo.create` | write | `afina_manage` | optional public `code` (echoed) and `generate` (to a file) |
| `avoucher.promo.disable` | write | `afina_manage` | |
| `avoucher.giftcard.void` | destructive | `afina_manage` | unused cards only (balance equals nominal, not held); `confirm=true` |
| `avoucher.treatments` | read | `afina_view` | approved treatment rules, newest first, 50 per `page` (`truncated` when there are more); with `proposals=true` the proposed rules instead, newest first, 10 per `page`, with their status, who decided them and why, and for an open one `unknown_cards`, the cards it would classify now |
| `avoucher.treatment.propose` | write | `afina_manage` | a rule for a person to decide; it classifies nothing. The same open proposal is stored once (`created: false`) |
| `avoucher.treatment.approve` | write | `afina_manage` | people only: always refuses an agent and names the page |
| `avoucher.giftcard.classify` | write | `afina_manage` | people only: always refuses an agent. There is no page for one card yet, so the card waits for a person |
| `avoucher.giftcard.release` | destructive | `afina_manage` | what one expired card still owes; without `confirm=true` it answers with the card, amount and expiry day to confirm; `amount_minor` and `expired_on` are the confirmed amount and expiry day, and another amount owed or another expiry day by now is a conflict. See [Expired cards](accounting.md#expired-cards) |

Write tools need eMCP's write tools enabled and the `mcp:write` scope; the destructive ones
(`avoucher.giftcard.void` and `avoucher.giftcard.release`, neither can be undone) also the destructive switch and
`mcp:destructive`. On an eMCP too old to gate them they are refused.

`avoucher.giftcard.void` follows the rule of `GiftCardVoids`: only a card whose balance still equals its nominal is
voided. A partly spent card is refused, so the owner settles it by hand. A card held by a checkout in progress is a
conflict; the check and the void run under the card row lock.

Make sure the storage directory is not served by the web server before generating codes through MCP. Evolution CMS
keeps it under `core/`, which its `.htaccess` protects on Apache; on nginx, deny `core/` explicitly.
