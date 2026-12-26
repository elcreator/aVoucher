<?php

namespace Elcreator\aVoucher\Codes;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Until when a code is valid: to the END of the day printed on it, in the zone kept with the code. `expires_ts` is the
 * last second it is valid, so it still falls on that day.
 *
 * `expires_at` names the printed day. If its day is not the one of `expires_ts`, the column was changed alone (a card
 * extended by hand) or an older worker wrote it: then the end of its own day counts. Codes that had expired before
 * `expires_ts` was kept have the exact time they expired at there.
 */
final class CodeExpiry
{
    /** @return array{expires_at: string|null, expires_ts: int|null, day_zone: string, day_zone_from: string} */
    public static function columns(?CarbonInterface $at): array
    {
        $zone = SiteZone::name();
        $end = $at === null ? null : SiteZone::dayEnd(substr(SiteZone::wall($at->getTimestamp(), $zone), 0, 10), $zone);

        return [
            'expires_at' => $end === null ? null : SiteZone::wall($end, $zone),
            'expires_ts' => $end,
            'day_zone' => $zone,
            'day_zone_from' => SiteZone::RECORDED,
        ];
    }

    /** The day printed on the code (Y-m-d); null when it does not expire. */
    public static function day(object $row): ?string
    {
        return $row->expires_at === null ? null : substr((string) $row->expires_at, 0, 10);
    }

    /** The last second the code is valid, in PHP's zone as the older columns are written; null when it does not expire. */
    public static function until(object $row): ?Carbon
    {
        if (($day = self::day($row)) === null) {
            return null;
        }

        $zone = SiteZone::of($row);
        $kept = $row->expires_ts ?? null;
        $until = $kept !== null && substr(SiteZone::wall((int) $kept, $zone), 0, 10) === $day ? (int) $kept : SiteZone::dayEnd($day, $zone);

        return Carbon::createFromTimestamp($until, date_default_timezone_get());
    }

    public static function passed(object $row, ?CarbonInterface $now = null): bool
    {
        $until = self::until($row);

        return $until !== null && ($now ?? Carbon::now())->getTimestamp() > $until->getTimestamp();
    }

    /** passed() as a condition on `avoucher_codes as c`. */
    public static function wherePassed(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $now = ($now ?? Carbon::now())->getTimestamp();
        // One zone, unless the site moved.
        $zones = DB::table('avoucher_codes')->whereNotNull('expires_at')->distinct()->pluck('day_zone')->all();

        return $query->whereNotNull('c.expires_at')->where(static function (Builder $any) use ($zones, $now): void {
            $any->whereRaw('1 = 0');

            foreach ($zones as $kept) {
                $zone = $kept ?? SiteZone::name();
                $today = substr(SiteZone::wall($now, $zone), 0, 10);
                $start = SiteZone::dayStart($today, $zone);
                $tomorrow = substr(SiteZone::wall(SiteZone::dayEnd($today, $zone) + 1, $zone), 0, 10);

                $any->orWhere(static fn (Builder $q) => ($kept === null ? $q->whereNull('c.day_zone') : $q->where('c.day_zone', $kept))
                    ->where(static fn (Builder $q) => $q->where('c.expires_at', '<', $today . ' 00:00:00')
                        // Expired earlier today: only a code that had expired before `expires_ts` was kept.
                        ->orWhere(static fn (Builder $q) => $q->where('c.expires_at', '<', $tomorrow . ' 00:00:00')
                            ->where('c.expires_ts', '>=', $start)->where('c.expires_ts', '<', $now))));
            }
        });
    }
}
