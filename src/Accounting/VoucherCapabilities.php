<?php

namespace Elcreator\aVoucher\Accounting;

use Elcreator\aFina\Capabilities\Capability;
use Elcreator\aFina\Capabilities\CapabilityArea;
use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityEvidence;
use Elcreator\aFina\Capabilities\CapabilityLevel;
use Elcreator\aFina\Capabilities\TransactionType;

/**
 * What aVoucher does with vouchers in the books, for aFina's capability overview (aFina 0.1.85+).
 * aVoucher has no connection, so it answers for the site: its line replaces the kernel's voucher line.
 */
final class VoucherCapabilities
{
    /** Not a connection: the id of aVoucher's own declaration. */
    public const PROVIDER = 'avoucher';

    public static function declaration(): CapabilityDeclaration
    {
        return new CapabilityDeclaration(self::PROVIDER, 'elcreator/avoucher', 1, [
            new Capability(CapabilityArea::VOUCHER, TransactionType::ANY, CapabilityLevel::ASSISTED,
                evidence: new CapabilityEvidence(
                    'docs/accounting.md#treatments',
                    'tests/Unit/VoucherTreatmentTest.php::keeps an unknown card for review until a manager classifies it, from its own effective date',
                    ['aFina 0.1.85', 'PHP 8.3', 'SQLite'],
                    '2026-12-23',
                ),
                effectiveFrom: '2026-12-23',
                limits: [
                    'aVoucher classifies each gift card by the rules a person approved. A card no rule covers stays unknown; nothing is assumed.',
                    'aVoucher computes no tax. It passes the treatment on with each payment by card; whether an accounting service uses it is up to its connector.',
                    'Payments recorded before the treatment was passed on carry none.',
                ],
                manualRoute: 'Let your accountant decide how each kind of voucher is treated and record it as a rule in the manager: aFina module, tab Gift cards. An AI agent can list the cards still unknown with avoucher.giftcards (review=true) and propose a rule with avoucher.treatment.propose; only a person approves it.'),
        ]);
    }
}
