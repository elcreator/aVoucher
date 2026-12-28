<?php

namespace Elcreator\aVoucher\Support;

use Carbon\CarbonInterface;
use EvolutionCMS\Support\SiteTimezone;

/**
 * Moments (seconds since 1970 UTC) and the wall time of a zone. The older timestamp columns hold the site's wall time
 * without a zone; a row keeps the zone it was written in as `day_zone`, so a later change of `site_timezone` moves nothing.
 */
final class SiteZone
{
    public const RECORDED = 'recorded';
    public const ASSUMED = 'assumed'; // rows from before the zone was kept

    /** The website's zone now, an IANA name (the EVO setting `site_timezone`). */
    public static function name(): string
    {
        return SiteTimezone::resolve(function_exists('evo') ? evo()->getConfig('site_timezone') : null);
    }

    /**
     * The columns of an event recorded now: the site's wall time, the moment, and the zone the row keeps.
     *
     * @return array<string, CarbonInterface|int|string>
     */
    public static function event(string $name, CarbonInterface $at): array
    {
        return [$name . '_at' => $at, $name . '_ts' => $at->getTimestamp(), 'day_zone' => self::name(), 'day_zone_from' => self::RECORDED];
    }

    /**
     * event() for a row that has earlier events. Those without a moment are read in the zone the row keeps, so before that
     * is replaced they get theirs; one in the hour repeated in autumn cannot, and the row keeps its zone.
     *
     * @return array<string, CarbonInterface|int|string>
     */
    public static function next(object $row, string $name, CarbonInterface $at): array
    {
        $columns = self::event($name, $at);

        if (self::of($row) === $columns['day_zone']) {
            return $columns;
        }

        foreach (['created', 'attached', 'used', 'captured', 'released'] as $earlier) {
            if ($earlier === $name || ($row->{$earlier . '_at'} ?? null) === null || isset($row->{$earlier . '_ts'})) {
                continue;
            }

            $moments = self::moments(substr((string) $row->{$earlier . '_at'}, 0, 19), self::of($row));

            if (count($moments) === 1) {
                $columns[$earlier . '_ts'] = $moments[0];
            } else {
                unset($columns['day_zone'], $columns['day_zone_from']);
            }
        }

        return $columns;
    }

    /** The zone kept with the row, else the website's. */
    public static function of(object $row): string
    {
        $zone = (string) ($row->day_zone ?? '');

        return $zone !== '' ? $zone : self::name();
    }

    /** The wall time of a moment, as the older columns hold it. */
    public static function wall(int $moment, string $zone): string
    {
        return (new \DateTimeImmutable('@' . $moment))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s');
    }

    /** The first moment of a day (Y-m-d); where the clocks skip midnight, the first one that exists. */
    public static function dayStart(string $day, string $zone): int
    {
        return (new \DateTimeImmutable($day . ' 00:00:00', new \DateTimeZone($zone)))->getTimestamp();
    }

    /** The last second of a day (Y-m-d). */
    public static function dayEnd(string $day, string $zone): int
    {
        return self::dayStart((new \DateTimeImmutable($day . ' 00:00:00 UTC'))->modify('+1 day')->format('Y-m-d'), $zone) - 1;
    }

    /**
     * The moments a wall time (Y-m-d H:i:s) can mean, earliest first: two in the hour repeated in autumn, none in the
     * hour skipped in spring.
     *
     * @return list<int>
     */
    public static function moments(string $wall, string $zone): array
    {
        $utc = (new \DateTimeImmutable($wall . ' UTC'))->getTimestamp();
        $moments = [];

        // The offsets in force around that time; the first entry is the one at the start of the range.
        foreach ((new \DateTimeZone($zone))->getTransitions($utc - 172800, $utc + 172800) ?: [] as $transition) {
            $moment = $utc - $transition['offset'];

            if (self::wall($moment, $zone) === $wall) {
                $moments[] = $moment;
            }
        }

        $moments = array_values(array_unique($moments));
        sort($moments);

        return $moments;
    }
}
