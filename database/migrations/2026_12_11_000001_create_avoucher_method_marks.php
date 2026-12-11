<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package-owned marker: the gift card payment method row was switched off by sync(), not by an admin.
 * Kept out of the sCommerce row because its manager rewrites `settings` on save. Idempotent, no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('avoucher_method_marks')) {
            Schema::create('avoucher_method_marks', function (Blueprint $table) {
                $table->unsignedBigInteger('payment_method_id')->primary();
                $table->timestamp('created_at')->nullable();
                $table->string('row_updated_at')->nullable(); // the row's updated_at when we switched it off
            });
        } elseif (!Schema::hasColumn('avoucher_method_marks', 'row_updated_at')) {
            Schema::table('avoucher_method_marks', function (Blueprint $table) {
                $table->string('row_updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
    }
};
