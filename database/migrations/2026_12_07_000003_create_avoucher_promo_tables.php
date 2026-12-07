<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promo codes: promotions (the discount rule), their codes, per-customer counters and the uses
 * (a reservation during checkout that becomes a use once the order is paid). Idempotent, no
 * foreign keys and a no-op down(). Counters change only by conditional updates.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('avoucher_promotions')) {
            Schema::create('avoucher_promotions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->string('issuer', 64);
                $table->string('name', 191);
                $table->string('status', 16); // active|disabled
                $table->string('discount_type', 16); // percent|fixed
                $table->unsignedInteger('percent_bp')->nullable(); // basis points: 1000 = 10 %
                $table->bigInteger('amount_minor')->nullable();
                $table->char('currency', 3)->nullable(); // of amount_minor and min_subtotal_minor
                $table->bigInteger('min_subtotal_minor')->nullable();
                $table->text('skus')->nullable(); // JSON list, uppercase
                $table->text('category_ids')->nullable(); // JSON list of sCommerce category ids
                $table->unsignedInteger('max_uses')->nullable();
                $table->unsignedInteger('max_uses_per_customer')->nullable();
                $table->unsignedInteger('used_count')->default(0);
                $table->unsignedInteger('reserved_count')->default(0);
                $table->timestamp('starts_at', 3)->nullable();
                $table->timestamp('ends_at', 3)->nullable();
                $table->boolean('stackable')->default(false);
                $table->boolean('include_shipping')->default(false);
                $table->string('created_by', 64);
                $table->timestamps(3);
            });
        }

        // The promo side of an `avoucher_codes` row of type promo.
        if (!Schema::hasTable('avoucher_promo_codes')) {
            Schema::create('avoucher_promo_codes', function (Blueprint $table) {
                $table->unsignedBigInteger('code_id')->primary();
                $table->unsignedBigInteger('promotion_id');
                $table->string('display', 32)->nullable(); // a chosen public code as typed; null for generated codes
                $table->unsignedInteger('max_uses')->nullable(); // 1 for generated single-use codes
                $table->unsignedInteger('used_count')->default(0);
                $table->unsignedInteger('reserved_count')->default(0);
                $table->char('batch', 36)->nullable();
                $table->timestamp('created_at', 3)->nullable();

                $table->index('promotion_id', 'avoucher_promo_codes_promotion');
            });
        }

        if (!Schema::hasTable('avoucher_promo_customers')) {
            Schema::create('avoucher_promo_customers', function (Blueprint $table) {
                $table->unsignedBigInteger('promotion_id');
                $table->char('customer_key', 64); // keyed hash of the user id, email or session
                $table->unsignedInteger('used_count')->default(0);
                $table->unsignedInteger('reserved_count')->default(0);

                $table->primary(['promotion_id', 'customer_key']);
            });
        }

        if (!Schema::hasTable('avoucher_promo_uses')) {
            Schema::create('avoucher_promo_uses', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->unsignedBigInteger('promotion_id');
                $table->unsignedBigInteger('code_id');
                $table->string('status', 16); // reserved|attached|used|released|expired|cancelled
                $table->char('customer_key', 64);
                $table->char('session_hash', 64)->nullable();
                $table->string('environment', 8)->nullable(); // of the order
                $table->string('order_source', 32)->nullable();
                $table->string('order_local_id', 64)->nullable();
                $table->string('order_ref', 191)->nullable(); // the order identifier, known before the order has an id
                $table->bigInteger('discount_minor')->default(0);
                $table->char('currency', 3)->nullable();
                $table->timestamp('expires_at', 3)->nullable(); // null once attached to an order
                $table->timestamp('attached_at', 3)->nullable();
                $table->timestamp('used_at', 3)->nullable();
                $table->timestamp('released_at', 3)->nullable();
                $table->timestamps(3);

                // One use of a promotion per order: a repeated event or apply cannot count twice.
                $table->unique(['order_source', 'order_local_id', 'promotion_id'], 'avoucher_promo_uses_order');
                $table->index(['status', 'expires_at'], 'avoucher_promo_uses_status');
                $table->index('promotion_id', 'avoucher_promo_uses_promotion');
                $table->index('session_hash', 'avoucher_promo_uses_session');
                $table->index('order_ref', 'avoucher_promo_uses_order_ref');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: uses are the history of the discounts given.
    }
};
