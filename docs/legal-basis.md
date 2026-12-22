# Legal basis

Rules in aVoucher that follow a law, so that a change there can be traced to every place that depends on it: search for
the entry ID. aVoucher applies no tax rule: a manager records which treatment a card has, and the treatment only names
when the voucher itself is taxed.

**unverified** marks an entry, or a part of one, that was not checked against the official text.

## LB-VOUCHER-SPV: single-purpose voucher

- **Jurisdiction:** EU
- **Act:** Council Directive 2006/112/EC on the common system of value added tax, as amended by Council Directive (EU)
  2016/1065 on the treatment of vouchers. **unverified:** the articles (the definitions, then the rule for transfers of
  single-purpose vouchers) and the national transpositions (in Slovakia Act No. 222/2004 Coll.) were not read at the
  source; EUR-Lex returned no text when this was checked.
- **Summary:** a single-purpose voucher is one where the place of supply of the goods or services and the VAT due on
  them are known when it is issued. Each transfer of it, the sale included, is taxed as the supply itself; handing over
  the goods for it is not taxed again.
- **Version relied on:** Directive (EU) 2016/1065, applying to vouchers issued after 31 December 2018 (**unverified**)
- **Checked:** 2026-12-22 (not read at the source)
- **Source:** https://eur-lex.europa.eu/eli/dir/2016/1065/oj
- **Where used:** `Accounting\Treatment::SINGLE_PURPOSE` and `Treatment::taxPoint()` (`issue`); [Accounting](accounting.md#treatments).

## LB-VOUCHER-MPV: multi-purpose voucher

- **Jurisdiction:** EU
- **Act:** as LB-VOUCHER-SPV. **unverified** in the same way.
- **Summary:** any voucher other than a single-purpose voucher. Its transfers before the goods or services are handed
  over are not taxed; the supply is taxed when the voucher is redeemed.
- **Version relied on:** as LB-VOUCHER-SPV (**unverified**)
- **Checked:** 2026-12-22 (not read at the source)
- **Source:** https://eur-lex.europa.eu/eli/dir/2016/1065/oj
- **Where used:** `Accounting\Treatment::MULTI_PURPOSE` and `Treatment::taxPoint()` (`redemption`); [Accounting](accounting.md#treatments).

`promotional`, `customer_credit` and `unknown` follow no law in aVoucher: they name what happened (nothing was paid for
the card, or it holds money owed to the customer), and their tax follows the order or the correction they belong to.
