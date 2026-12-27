<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Voucher treatment and liability movements: approved classification rules, the classification
 * history of each card and one movement per change of what a card owes. All append-only.
 * Idempotent, no foreign keys and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        // A manager's approved rule: cards of `entity` whose SKU matches, issued from `effective_from` on.
        if (!Schema::hasTable('avoucher_treatment_rules')) {
            Schema::create('avoucher_treatment_rules', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->string('entity', 64);
                $table->string('sku', 191); // `*`, an exact SKU, or a prefix ending in `*`
                $table->string('treatment', 32);
                $table->date('effective_from');
                $table->string('source', 32);
                $table->string('reason', 191);
                $table->string('actor', 64);
                $table->timestamp('created_at', 3)->useCurrent();
                $table->index(['entity', 'effective_from'], 'avoucher_treatment_rules_entity');
            });
        }

        // How one card is classified from `effective_from` on; a later row never rewrites an earlier one.
        if (!Schema::hasTable('avoucher_card_treatments')) {
            Schema::create('avoucher_card_treatments', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('code_id');
                $table->string('treatment', 32);
                $table->date('effective_from');
                $table->string('entity', 64);
                $table->string('sku', 191)->nullable();
                $table->text('skus')->nullable(); // JSON: every SKU of the issuing line, matched against rules
                $table->string('source', 32); // rule|manager|none
                $table->char('rule_uuid', 36)->nullable();
                $table->string('reason', 191)->nullable();
                $table->string('actor', 64);
                $table->timestamp('created_at', 3)->useCurrent();
                $table->index('code_id', 'avoucher_card_treatments_code');
            });
        }

        // Signed changes of what a card owes its holder, each once (unique reference).
        if (!Schema::hasTable('avoucher_liability_movements')) {
            Schema::create('avoucher_liability_movements', function (Blueprint $table) {
                $table->bigIncrements('id');
                // The consumer's cursor: given once the row is committed, so a late commit never falls behind a cursor.
                $table->unsignedBigInteger('sequence')->nullable()->unique();
                $table->char('uuid', 36)->unique();
                $table->string('reference', 191)->unique(); // e.g. redemption:<uuid>; a retry finds the row
                $table->unsignedBigInteger('code_id');
                $table->char('card_uuid', 36);
                $table->string('card_mask', 16); // ****-WP4C
                $table->string('entity', 64);
                $table->string('environment', 8);
                $table->string('kind', 16);
                $table->bigInteger('amount_minor');
                $table->bigInteger('liability_minor'); // after this movement
                $table->char('currency', 3);
                $table->string('treatment', 32);
                $table->char('classification_uuid', 36)->nullable();
                $table->text('mapping')->nullable(); // JSON snapshot of the configured mapping
                $table->char('redemption_uuid', 36)->nullable();
                $table->char('credit_uuid', 36)->nullable();
                $table->string('order_source', 32)->nullable();
                $table->string('order_local_id', 64)->nullable();
                $table->string('actor', 64);
                $table->timestamp('occurred_at', 3)->useCurrent();
                $table->index('code_id', 'avoucher_liability_movements_code');
                $table->index(['environment', 'sequence'], 'avoucher_liability_movements_env');
            });
        }

        // One row: the last sequence given to a movement; its row lock lets one reader number at a time.
        if (!Schema::hasTable('avoucher_liability_sequence')) {
            Schema::create('avoucher_liability_sequence', function (Blueprint $table) {
                $table->unsignedTinyInteger('id')->primary();
                $table->unsignedBigInteger('last');
            });
        }

        DB::table('avoucher_liability_sequence')->insertOrIgnore(['id' => 1, 'last' => 0]);
    }

    public function down(): void
    {
        // Intentionally empty: these rows are accounting evidence and are never dropped by a rollback.
    }
};
