<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The index behind the search of a card by the last 4 characters of its code. Idempotent and a no-op down(). */
return new class extends Migration {
    private const INDEX = 'avoucher_codes_last4';

    public function up(): void
    {
        if (Schema::hasTable('avoucher_codes') && !Schema::hasIndex('avoucher_codes', self::INDEX)) {
            Schema::table('avoucher_codes', static fn (Blueprint $table) => $table->index('code_last4', self::INDEX));
        }
    }

    public function down(): void
    {
        // Intentionally empty, as for the other tables.
    }
};
