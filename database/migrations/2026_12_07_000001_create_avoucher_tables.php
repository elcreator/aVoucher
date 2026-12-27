<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Code engine, gift cards, optional recipients and the action journal. Idempotent, no foreign
 * keys and a no-op down(), like the kernel migrations. No code is ever stored in clear: only a
 * keyed hash for lookup, an encrypted copy for the buyer and the last 4 characters for managers.
 */
return new class extends Migration {
    public function up(): void
    {
        // Package keys, encrypted with the aFina secret.
        if (!Schema::hasTable('avoucher_keys')) {
            Schema::create('avoucher_keys', function (Blueprint $table) {
                $table->string('name', 32)->primary();
                $table->text('value');
                $table->timestamp('created_at', 3)->nullable();
            });
        }

        if (!Schema::hasTable('avoucher_codes')) {
            Schema::create('avoucher_codes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('uuid', 36)->unique();
                $table->string('type', 16); // gift_card|promo
                $table->string('issuer', 64);
                $table->string('environment', 8); // live|test
                $table->string('status', 16); // active|void
                $table->char('code_hash', 64)->unique(); // HMAC-SHA256 of the normalised code, hex
                $table->text('code_cipher');
                $table->char('code_last4', 4);
                $table->timestamp('expires_at', 3)->nullable();
                $table->timestamps(3);

                $table->index(['type', 'status'], 'avoucher_codes_type_status');
            });
        }

        if (!Schema::hasTable('avoucher_gift_cards')) {
            Schema::create('avoucher_gift_cards', function (Blueprint $table) {
                $table->unsignedBigInteger('code_id')->primary();
                $table->string('environment', 8);
                $table->bigInteger('amount_minor');
                $table->char('currency', 3);
                $table->bigInteger('balance_minor');
                $table->string('order_source', 32);
                $table->string('order_local_id', 64);
                $table->string('line_key', 191);
                $table->unsignedInteger('unit_index'); // 1..quantity
                $table->string('customer_id', 64)->nullable(); // the shop's user id of the buyer, for the account page
                $table->char('event_id', 36); // the PaymentCaptured event that issued it
                $table->timestamp('mailed_at', 3)->nullable();
                $table->timestamps(3);

                // Exactly once per unit: a repeated event or webhook finds the row instead of issuing again.
                $table->unique(['environment', 'order_source', 'order_local_id', 'line_key', 'unit_index'], 'avoucher_gift_cards_unit');
                $table->index(['order_source', 'order_local_id'], 'avoucher_gift_cards_order');
                $table->index('customer_id', 'avoucher_gift_cards_customer');
            });
        }

        // Personal data, kept apart so it can be erased on request without touching the card.
        if (!Schema::hasTable('avoucher_recipients')) {
            Schema::create('avoucher_recipients', function (Blueprint $table) {
                $table->unsignedBigInteger('code_id')->primary();
                $table->char('email_index', 64)->nullable(); // keyed hash of the normalised email, for erasure
                $table->text('name_cipher')->nullable();
                $table->text('email_cipher')->nullable();
                $table->text('message_cipher')->nullable();
                $table->timestamp('created_at', 3)->nullable();

                $table->index('email_index', 'avoucher_recipients_email');
            });
        }

        if (!Schema::hasTable('avoucher_journal')) {
            Schema::create('avoucher_journal', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('code_id')->nullable();
                $table->string('action', 32);
                $table->string('actor', 64);
                $table->text('data')->nullable(); // JSON, never a code or personal data
                $table->timestamp('created_at', 3)->useCurrent();

                $table->index('code_id', 'avoucher_journal_code');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: gift cards are money owed to customers and are never dropped by a rollback.
    }
};
