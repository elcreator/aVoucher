<?php

namespace Elcreator\aVoucher\Promo;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Elcreator\aVoucher\Support\SiteZone;

/**
 * When a promotion starts and ends (`ends` is exclusive), as exact moments: `starts_ts` and `ends_ts`, beside the older
 * columns with the wall time of `day_zone`. An older column that no longer says the same was changed alone: then it counts.
 */
final class PromoWindow
{
    /**
     * A time a person typed. One without an offset is the site's time.
     *
     * @throws \InvalidArgumentException when it is no time, or one that happens twice or never
     */
    public static function read(string $text): Carbon
    {
        $zone = SiteZone::name();

        try {
            $at = Carbon::parse($text, $zone);
        } catch (\Throwable) {
            throw new \InvalidArgumentException("\"{$text}\" is not a date and time, such as 2026-12-10 00:00.");
        }

        if (self::skipped($text, $at)) {
            throw new \InvalidArgumentException("\"{$text}\" does not exist in {$at->getTimezone()->getName()}, as the clocks go forward; give a time that does, such as {$at->format('Y-m-d H:i')}.");
        }

        $in = $at->getTimezone()->getName();

        if ((self::namesZone($text) || !self::hasOffset($text)) && count(SiteZone::moments($at->format('Y-m-d H:i:s'), $in)) > 1) {
            throw new \InvalidArgumentException("\"{$text}\" happens twice in {$in}, as the clocks go back; give the offset, such as {$at->format('Y-m-d\TH:i:sP')}.");
        }

        return $at;
    }

    /** What to tell the person whose times had no offset; null when all had one. */
    public static function note(?string $starts, ?string $ends): ?string
    {
        $assumed = array_keys(array_filter(['starts' => $starts, 'ends' => $ends], static fn (?string $text) => $text !== null && $text !== '' && !self::hasOffset($text)));

        return $assumed === [] ? null : sprintf('No offset was given for %s: read as the site\'s time, %s.', implode(' and ', $assumed), SiteZone::name());
    }

    /** @return array<string, string|int|null> */
    public static function columns(?CarbonInterface $starts, ?CarbonInterface $ends): array
    {
        $zone = SiteZone::name();

        return [
            'starts_at' => $starts === null ? null : SiteZone::wall($starts->getTimestamp(), $zone),
            'starts_ts' => $starts?->getTimestamp(),
            'ends_at' => $ends === null ? null : SiteZone::wall($ends->getTimestamp(), $zone),
            'ends_ts' => $ends?->getTimestamp(),
            'day_zone' => $zone,
            'day_zone_from' => SiteZone::RECORDED,
        ];
    }

    public static function starts(object $row): ?Carbon
    {
        return self::moment($row, 'starts');
    }

    public static function ends(object $row): ?Carbon
    {
        return self::moment($row, 'ends');
    }

    public static function contains(object $row, CarbonInterface $now): bool
    {
        $starts = self::starts($row);
        $ends = self::ends($row);

        return ($starts === null || $starts->getTimestamp() <= $now->getTimestamp()) && ($ends === null || $ends->getTimestamp() > $now->getTimestamp());
    }

    /**
     * The limits whose stored wall time does not say which moment is meant (the hour repeated in autumn). PHP's
     * reading counts, as before; a person decides.
     *
     * @return list<string> of `starts` and `ends`
     */
    public static function unclear(object $row): array
    {
        return array_values(array_filter(['starts', 'ends'], static fn (string $name) => $row->{$name . '_at'} !== null && self::kept($row, $name) === null
            && count(SiteZone::moments(self::wall($row, $name), SiteZone::of($row))) > 1));
    }

    private static function moment(object $row, string $name): ?Carbon
    {
        if ($row->{$name . '_at'} === null) {
            return null;
        }

        $zone = SiteZone::of($row);
        $wall = self::wall($row, $name);

        return Carbon::createFromTimestamp(self::kept($row, $name) ?? Carbon::parse($wall, $zone)->getTimestamp(), $zone);
    }

    private static function kept(object $row, string $name): ?int
    {
        $kept = $row->{$name . '_ts'} ?? null;

        return $kept !== null && SiteZone::wall((int) $kept, SiteZone::of($row)) === self::wall($row, $name) ? (int) $kept : null;
    }

    private static function wall(object $row, string $name): string
    {
        return substr((string) $row->{$name . '_at'}, 0, 19);
    }

    /**
     * Whether the time of day in the text is one the clocks skip: it was then read as a later one. A day alone starts at
     * its first moment, and hours added to a time may cross the change.
     */
    private static function skipped(string $text, Carbon $at): bool
    {
        $typed = date_parse($text);
        $added = $typed['relative'] ?? [];

        // Hour 24 is the next midnight.
        return $typed['hour'] !== false && ($added['hour'] ?? 0) === 0 && ($added['minute'] ?? 0) === 0 && ($added['second'] ?? 0) === 0
            && sprintf('%02d:%02d', $typed['hour'] % 24, $typed['minute']) !== $at->format('H:i');
    }

    /** Whether the text names a zone such as Europe/Bratislava, which leaves the repeated hour open; an offset or CEST does not. */
    private static function namesZone(string $text): bool
    {
        return (date_parse($text)['zone_type'] ?? 0) === 3;
    }

    /** Whether the text fixes the moment by itself: it then means the same in any zone. */
    private static function hasOffset(string $text): bool
    {
        return Carbon::parse($text, 'UTC')->getTimestamp() === Carbon::parse($text, 'Pacific/Auckland')->getTimestamp();
    }
}
