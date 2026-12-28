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
    /** From UTC-12 to UTC+14: how far two local times of one moment can be apart. */
    private const ZONES_APART_SECONDS = 26 * 3600;
    private const PAGE = 200;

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

    /**
     * The first $limit rows that are over, by id. The query only narrows them: a local time alone may be in another zone
     * than the website's of now. Rows that turn out to hold do not count, so they never keep later ones from being freed.
     *
     * @return list<object>
     */
    public static function overdue(Builder $query, int $limit): array
    {
        $now = Carbon::now();
        $query->where(static fn (Builder $q) => $q->where('expires_ts', '<', $now->getTimestamp())
            ->orWhere(static fn (Builder $q) => $q->whereNull('expires_ts')->where('expires_at', '<', $now->copy()->addSeconds(self::ZONES_APART_SECONDS))))
            ->orderBy('id')->limit(self::PAGE);
        $found = [];
        $after = 0;

        do {
            $page = (clone $query)->where('id', '>', $after)->get(['id', 'uuid', 'expires_at', 'expires_ts', 'day_zone']);

            foreach ($page as $row) {
                $after = (int) $row->id;

                if (self::over($row) && count($found) < $limit) {
                    $found[] = $row;
                }
            }
        } while (count($found) < $limit && $page->count() === self::PAGE);

        return $found;
    }
}
