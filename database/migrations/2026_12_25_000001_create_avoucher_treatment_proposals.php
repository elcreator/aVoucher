<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Treatment rules proposed for a person to approve or decline. Idempotent and a no-op down(). */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('avoucher_treatment_proposals')) {
            Schema::create('avoucher_treatment_proposals', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                // Hash of the four terms: one proposal per rule, ever. An index over the columns would be too long for MySQL.
                $table->char('terms_key', 64)->unique();
                $table->string('entity', 64);
                $table->string('sku', 191); // `*`, an exact SKU, or a prefix ending in `*`
                $table->string('treatment', 32);
                $table->date('effective_from');
                $table->string('reason', 191);
                $table->string('actor', 64);
                $table->string('status', 16); // open|approved|declined
                $table->string('decided_by', 64)->nullable();
                $table->timestamp('decided_at', 3)->nullable();
                $table->string('decision_reason', 191)->nullable();
                $table->char('rule_uuid', 36)->nullable(); // the rule an approval saved
                $table->timestamp('created_at', 3);
                $table->index('status', 'avoucher_treatment_proposals_status');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: who decided what is accounting evidence and is never dropped by a rollback.
    }
};
