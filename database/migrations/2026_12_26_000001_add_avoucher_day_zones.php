<?php

use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The limits of codes and promotions as seconds since 1970 UTC (`expires_ts`, `starts_ts`, `ends_ts`), and the zone they
 * were written in (`day_zone`). Rows from before get the present `site_timezone`, marked `assumed`.
 *
 * A code not expired yet becomes valid to the end of its day; an expired one keeps the time it expired at. The older
 * columns stay as they are. A promotion's time in the hour repeated in autumn gets no integer: `avoucher:promo:stats`
 * lists such promotions. Every step is checked on its own and a row is done once it has a zone, so a stopped run
 * continues and a second one changes nothing. No-op down().
 *
 * An `expiry` movement keeps its moment and the card's zone too (`occurred_ts`, `day_zone`). Movements recorded before are
 * not touched: they are read, and hashed, as they were.
 */
return new class extends Migration {
    private const COLUMNS = ['avoucher_codes' => ['expires'], 'avoucher_promotions' => ['starts', 'ends']];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $limits) {
            foreach ($limits as $limit) {
                $this->add($table, $limit . '_ts', static fn (Blueprint $t) => $t->bigInteger($limit . '_ts')->nullable());
            }

            $this->add($table, 'day_zone', static fn (Blueprint $t) => $t->string('day_zone', 64)->nullable());
            $this->add($table, 'day_zone_from', static fn (Blueprint $t) => $t->string('day_zone_from', 8)->nullable());
        }

        $this->add('avoucher_liability_movements', 'occurred_ts', static fn (Blueprint $t) => $t->bigInteger('occurred_ts')->nullable());
        $this->add('avoucher_liability_movements', 'day_zone', static fn (Blueprint $t) => $t->string('day_zone', 64)->nullable());

        $zone = SiteZone::name();
        $assumed = ['day_zone' => $zone, 'day_zone_from' => SiteZone::ASSUMED];
        $now = \Carbon\Carbon::now()->getTimestamp();

        DB::table('avoucher_codes')->whereNull('day_zone')->whereNull('expires_at')->update($assumed);
        DB::table('avoucher_codes')->whereNull('day_zone')->select(['id', 'expires_at'])->chunkById(500, function ($rows) use ($zone, $assumed, $now): void {
            foreach ($rows as $row) {
                $end = SiteZone::dayEnd(substr((string) $row->expires_at, 0, 10), $zone);
                // PHP's own reading, as the code was read until now, also in the hour repeated or skipped by the clocks:
                // another one, or none, could make a code that has expired today usable again.
                $at = (new \DateTimeImmutable(substr((string) $row->expires_at, 0, 19), new \DateTimeZone($zone)))->getTimestamp();
                $ts = $at > $now ? $end : $at;
                DB::table('avoucher_codes')->where('id', $row->id)->whereNull('day_zone')->update(['expires_ts' => $ts] + $assumed);
            }
        });

        DB::table('avoucher_promotions')->whereNull('day_zone')->select(['id', 'starts_at', 'ends_at'])->chunkById(500, function ($rows) use ($zone, $assumed): void {
            foreach ($rows as $row) {
                $ts = [];

                foreach (['starts', 'ends'] as $limit) {
                    $moments = $row->{$limit . '_at'} === null ? [] : SiteZone::moments(substr((string) $row->{$limit . '_at'}, 0, 19), $zone);
                    $ts[$limit . '_ts'] = count($moments) === 1 ? $moments[0] : null;
                }

                DB::table('avoucher_promotions')->where('id', $row->id)->whereNull('day_zone')->update($ts + $assumed);
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty, as for the other tables: a rollback under a running shop must not break issuing.
    }

    private function add(string $table, string $column, \Closure $definition): void
    {
        if (!Schema::hasColumn($table, $column)) {
            Schema::table($table, $definition);
        }
    }
};
