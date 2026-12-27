<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redeeming gift cards: holds and captures (one row per card and checkout), credits back to a
 * card, and the brute-force attempt log. Idempotent, no foreign keys and a no-op down().
 */
return new class extends Migration {
    public function up(): void
    {
        // Money held by checkouts in progress; the available balance is balance_minor - held_minor.
        if (!Schema::hasColumn('avoucher_gift_cards', 'held_minor')) {
            Schema::table('avoucher_gift_cards', function (Blueprint $table) {
                $table->bigInteger('held_minor')->default(0);
            });
        }

        if (!Schema::hasTable('avoucher_redemptions')) {
            Schema::create('avoucher_redemptions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique(); // the providerRef of the shop's payment row
                $table->unsignedBigInteger('code_id');
                $table->string('issuer', 64);
                $table->string('environment', 8); // of the card: live|test
                $table->string('status', 16); // held|captured|released|expired
                $table->bigInteger('held_minor');
                $table->bigInteger('amount_minor')->default(0); // captured
                $table->bigInteger('refunded_minor')->default(0); // credited back
                $table->char('currency', 3);
                $table->char('session_hash', 64)->nullable(); // keyed hash of the checkout session id
                $table->string('order_source', 32)->nullable();
                $table->string('order_local_id', 64)->nullable();
                $table->string('ledger_kind', 16)->nullable();
                $table->timestamp('expires_at', 3)->useCurrent();
                $table->timestamp('captured_at', 3)->nullable();
                $table->timestamp('released_at', 3)->nullable();
                $table->timestamps(3);

                $table->index('code_id', 'avoucher_redemptions_code');
                $table->index(['status', 'expires_at'], 'avoucher_redemptions_status');
                $table->index(['order_source', 'order_local_id'], 'avoucher_redemptions_order');
                $table->index('session_hash', 'avoucher_redemptions_session');
            });
        }

        if (!Schema::hasTable('avoucher_credits')) {
            Schema::create('avoucher_credits', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique(); // the providerRef of the shop's refund row
                $table->unsignedBigInteger('redemption_id');
                $table->unsignedBigInteger('code_id');
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->string('reference', 191)->unique(); // the caller's idempotency key
                $table->string('actor', 64);
                $table->string('reason', 191)->nullable();
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index('redemption_id', 'avoucher_credits_redemption');
            });
        }

        // Failed code entries per keyed hash of the session id or IP address; never the code.
        if (!Schema::hasTable('avoucher_attempts')) {
            Schema::create('avoucher_attempts', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('scope', 8); // session|ip
                $table->char('key_hash', 64);
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index(['scope', 'key_hash', 'created_at'], 'avoucher_attempts_key');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: redemptions are the payment history of gift cards.
    }
};
