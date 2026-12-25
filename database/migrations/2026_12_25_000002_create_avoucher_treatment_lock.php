<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The one row that orders issuing a card against approving a treatment rule. Idempotent and a no-op down(). */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('avoucher_treatment_lock')) {
            Schema::create('avoucher_treatment_lock', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
            });
        }

        DB::table('avoucher_treatment_lock')->insertOrIgnore(['id' => 1]);
    }

    public function down(): void
    {
        // Intentionally empty, as for the other tables: a rollback under a running shop must not break issuing.
    }
};
