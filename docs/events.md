# Events for external listeners

aVoucher fires and answers a few string events with array payloads for packages it does not depend on: an edge cache
(aCloudflare), a security and analytics package (aAnalytics) and aFina's data subject commands. They go through the
site's event dispatcher (`app('events')->listen('aVoucher.CodeRejected', fn (array $payload) => ...)`). Without
listeners they cost nothing. No payload carries a gift card or promo code, any part of one, or the guest link token.
With an aFina older than K30, `aVoucher.CodeRejected` is not fired and export and erase are not answered.

| Event | Direction | Payload or answer |
|---|---|---|
| `aCloudflare.CollectBypass` | aVoucher answers | `{paths: ["/avoucher/*"], cookies: [], query_params: [], waf_skip: false}` |
| `aVoucher.CodeRejected` | aVoucher fires | `{kind, reason, ip, at}` |
| `evo.SubjectData` | aFina fires, aVoucher answers | `{package: "aVoucher", locations: ["avoucher_recipients"], found, exported?, erased?}` or null |

- **`aCloudflare.CollectBypass`.** Everything under `avoucher/` is personal or tied to a session: the guest link page
  shows clear codes, and the code fields hold a checkout. The path sits under the site's base URL (`EVO_BASE_URL`).
  `waf_skip` is false: these are public entry points that a guessing client hits, so the WAF stays on.
- **`aVoucher.CodeRejected`** fires when a code entry at the gift card or promo code field is refused, also for a
  `giftcard_code` sent to a pay link. It does not fire when a placed order or a payment refuses a code entered
  earlier. `kind` is `giftcard` or `promo`. `reason` is one of:
  - `unknown`: no usable code of that kind (unknown, voided or expired). These are the entries a guessing client makes.
  - `rate_limited`: too many failed entries from the session or IP; the code was not checked.
  - `no_session`: no checkout session.
  - gift cards: `currency`, `no_balance`, `too_many` (cards in the checkout).
  - promo codes: `unavailable` (promotion not running, or the code is used up), `exhausted`, `customer_limit`,
    `not_stackable`, `too_many`, `currency`, `min_subtotal`, `not_applicable`; `invalid` when a code was lost to a
    concurrent checkout.

  The customer still gets one answer for `unknown`, `rate_limited`, `no_session` and `unavailable` (see
  [Brute-force protection](paying-with-gift-cards.md#brute-force-protection)). `ip` is the address the attempt limiter counts: `request()->ip()`, so
  configure trusted proxies, and `REMOTE_ADDR` only where no request object exists; null when unknown. `at` is the UTC time in the protocol format
  (`2026-12-07T10:00:00.000Z`). A listener that throws is skipped and never changes the answer to the customer.
- **`evo.SubjectData`** `{action: find|export|erase, subject: {email, user_id, external_ids[]}, dry_run}` comes from
  aFina's `afina:subject:*` commands. aVoucher answers only for the gift card recipient data held under
  `subject.email`, and answers null when it holds none.
  - `find` always counts (`found`); nothing is decrypted.
  - `export` adds the data under `exported`: name, email and message per card, as `RecipientData::export()` returns
    it but without the card's last 4 characters.
  - `erase` with `dry_run: false` deletes it and answers `erased`. It needs `actor` and `reason`, and keeps aFina's
    `erasure_id` in the journal. A missing `dry_run` counts as a dry run. Without an actor or a reason the listener
    throws, and aFina lists the package as failed.

  Export and erase are answered only while the owner has switched on aFina's `privacy.shared_subject` (off by
  default). This holds whoever fires the event. aVoucher reads the switch through aFina and has no switch of its own.
