# Legal basis

Rules in aVoucher that follow a law, so that a change there can be traced to every place that depends on it: search for
the entry ID. aVoucher applies no tax rule: a manager records which treatment a card has, and the treatment only names
when the voucher itself is taxed.

**unverified** marks an entry, or a part of one, that was not checked against the official text.

## LB-VOUCHER-SPV: single-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. b) and § 9a ods. 2
- **Quote:** § 9a ods. 1 písm. b): "jednoúčelovým poukazom poukaz, pri ktorom je v čase jeho vystavenia známe miesto
  dodania tovaru alebo miesto dodania služby" (the definition goes on with the tax due on that supply);
  § 9a ods. 2: "Každý prevod jednoúčelového poukazu uskutočnený zdaniteľnou osobou, ktorá koná vo vlastnom mene, sa
  považuje za dodanie tovaru alebo dodanie služby, na ktoré sa poukaz vzťahuje."
- **Summary:** a single-purpose voucher is one where the place of supply (and the tax due) is known when it is issued.
  Each transfer of it, the sale included, is the supply itself; handing over the goods for it is not taxed again.
  § 9a ods. 3 covers a transfer made in the name of another taxable person, which aVoucher does not handle.
- **EU basis:** Council Directive 2006/112/EC as amended by Council Directive (EU) 2016/1065
  (https://eur-lex.europa.eu/eli/dir/2016/1065/oj). **unverified:** the articles of the directive were not read; EUR-Lex
  returned no text when this was checked.
- **Version relied on:** text in force on 2026-01-01
- **Checked:** 2026-12-22
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Where used:** `Accounting\Treatment::SINGLE_PURPOSE` and `Treatment::taxPoint()` (`issue`),
  `SCommerce\GiftCardCheckout` (`PaymentCaptured.treatment`); [Accounting](accounting.md#treatments).

## LB-VOUCHER-MPV: multi-purpose voucher

- **Jurisdiction:** SK, transposing EU law
- **Act:** Zákon č. 222/2004 Z. z. o dani z pridanej hodnoty, § 9a ods. 1 písm. c) and § 9a ods. 5
- **Quote:** § 9a ods. 1 písm. c): "viacúčelovým poukazom poukaz iný ako jednoúčelový poukaz."; § 9a ods. 5:
  "Predmetom dane je skutočné odovzdanie tovaru alebo skutočné dodanie služby za viacúčelový poukaz, … každý
  predchádzajúci prevod tohto viacúčelového poukazu nie je predmetom dane."
- **Summary:** any voucher other than a single-purpose one. Its transfers before the goods or services are handed over
  are not taxed; the supply is taxed when the voucher is redeemed.
- **EU basis:** as LB-VOUCHER-SPV (**unverified**).
- **Version relied on:** text in force on 2026-01-01
- **Checked:** 2026-12-22
- **Source:** https://static.slov-lex.sk/static/SK/ZZ/2004/222/20260101.print.html
- **Where used:** `Accounting\Treatment::MULTI_PURPOSE` and `Treatment::taxPoint()` (`redemption`),
  `SCommerce\GiftCardCheckout` (`PaymentCaptured.treatment`); [Accounting](accounting.md#treatments).

`promotional`, `customer_credit` and `unknown` follow no law in aVoucher: they name what happened (nothing was paid for
the card, or it holds money owed to the customer), and their tax follows the order or the correction they belong to.
Other countries' rules are not covered: the treatments are the EU notions, and a manager records them per entity.
