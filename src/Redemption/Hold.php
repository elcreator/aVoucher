<?php

namespace Elcreator\aVoucher\Redemption;

use Carbon\Carbon;
use Elcreator\aVoucher\Support\Lease;
use Elcreator\aVoucher\Support\SiteZone;

/** Money of one card held for one checkout until it is captured, released or expires. */
final readonly class Hold
{
    public function __construct(
        public string $uuid,
        public int $codeId,
        public string $last4,
        public int $heldMinor,
        public string $currency,
        public string $environment,
        public string $issuer,
        public string $expiresAt,
    ) {
    }

    /** @param object $row a GiftCardBalance::find() row */
    public static function fromRow(object $row): self
    {
        return new self((string) $row->uuid, (int) $row->code_id, (string) $row->code_last4, (int) $row->held_minor, (string) $row->currency,
            (string) $row->environment, (string) $row->issuer, Carbon::createFromTimestamp((int) Lease::until($row), SiteZone::name())->toIso8601String());
    }
}
