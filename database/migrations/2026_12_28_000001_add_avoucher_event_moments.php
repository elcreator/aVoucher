<?php

use Elcreator\aVoucher\Support\SiteZone;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seconds since 1970 UTC beside the site's wall time of gift card redemptions and promo uses, and the zone their latest
 * event was recorded in (`day_zone`). `expires_ts` is a limit of the checkout, not an event: no zone.
 *
 * Rows from before, liability movements too, only get the present `site_timezone`, marked `assumed`. Their moments stay
 * NULL and are read from the older column in that zone: the hour repeated in autumn cannot be told apart, and a movement
 * keeps its `payload_hash`. Every step is checked on its own, so a stopped run continues and a second one changes nothing.
 * No-op down().
 */
return new class extends Migration {
    private const MOMENTS = [
        'avoucher_redemptions' => ['created_ts', 'expires_ts', 'captured_ts', 'released_ts'],
        'avoucher_promo_uses' => ['created_ts', 'expires_ts', 'attached_ts', 'used_ts', 'released_ts'],
        'avoucher_liability_movements' => [], // has occurred_ts
    ];

    public function up(): void
    {
        $assumed = ['day_zone' => SiteZone::name(), 'day_zone_from' => SiteZone::ASSUMED];

        foreach (self::MOMENTS as $table => $moments) {
            foreach ($moments as $column) {
                $this->add($table, $column, static fn (Blueprint $t) => $t->bigInteger($column)->nullable());
            }

            $this->add($table, 'day_zone', static fn (Blueprint $t) => $t->string('day_zone', 64)->nullable());
            $this->add($table, 'day_zone_from', static fn (Blueprint $t) => $t->string('day_zone_from', 8)->nullable());

            DB::table($table)->whereNull('day_zone')->update($assumed);
        }
    }

    public function down(): void
    {
        // Intentionally empty, as for the other tables: a rollback under a running shop must not break checkouts.
    }

    private function add(string $table, string $column, \Closure $definition): void
    {
        if (!Schema::hasColumn($table, $column)) {
            Schema::table($table, $definition);
        }
    }
};
