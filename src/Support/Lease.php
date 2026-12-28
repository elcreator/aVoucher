<?php

namespace Elcreator\aVoucher\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;

/**
 * Until when a checkout holds money of a gift card or a slot of a promo code (`expires_ts`, seconds since 1970 UTC).
 * `expires_at` is still written; where it says something else (an older worker extended it alone) or stands alone, the
 * later moment it can mean counts, so nothing held is freed early.
 */
final class Lease
{
    /** @return array{expires_at: CarbonInterface, expires_ts: int} */
    public static function columns(CarbonInterface $until): array
    {
        return ['expires_at' => $until, 'expires_ts' => $until->getTimestamp()];
    }

    /** The last second it holds; null when it has no limit. */
    public static function until(object $row): ?int
    {
        if ($row->expires_at === null) {
            return null;
        }

        $zone = SiteZone::of($row);
        $wall = substr((string) $row->expires_at, 0, 19);
        $kept = isset($row->expires_ts) ? (int) $row->expires_ts : null;

        if ($kept !== null && SiteZone::wall($kept, $zone) === $wall) {
            return $kept;
        }

        $moments = SiteZone::moments($wall, $zone);
        $read = $moments === [] ? Carbon::parse($wall, $zone)->getTimestamp() : end($moments);

        return max($read, $kept ?? $read);
    }

    public static function over(object $row): bool
    {
        $until = self::until($row);

        return $until !== null && Carbon::now()->getTimestamp() > $until;
    }

    /** Rows that may be over; over() decides each. */
    public static function whereMaybeOver(Builder $query): Builder
    {
        $now = Carbon::now();

        return $query->where(static fn (Builder $q) => $q->where('expires_ts', '<', $now->getTimestamp())
            ->orWhere(static fn (Builder $q) => $q->whereNull('expires_ts')->where('expires_at', '<', $now)));
    }
}
