<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Add debt_balance to wallets table if not exists
        if (Schema::hasTable('wallets') && ! Schema::hasColumn('wallets', 'debt_balance')) {
            Schema::table('wallets', function (Blueprint $table) {
                $table->unsignedInteger('debt_balance')->default(0)->after('balance');
            });
        }

        // 2. Create comic_refunds table
        if (! Schema::hasTable('comic_refunds')) {
            Schema::create('comic_refunds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_id')->constrained('comic_purchases')->restrictOnDelete();
                $table->foreignId('comic_id')->constrained('comics')->restrictOnDelete();
                $table->foreignId('reader_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('admin_id')->constrained('users')->restrictOnDelete();
                $table->unsignedInteger('gross_refund_amount');
                $table->unsignedInteger('creator_reversal_amount');
                $table->unsignedInteger('creator_clawback_amount');
                $table->unsignedInteger('creator_debt_created');
                $table->unsignedInteger('platform_reversal_amount');
                $table->text('reason');
                $table->string('status', 30)->default('completed');
                $table->string('idempotency_key', 64)->nullable()->unique('uk_comic_refunds_idempotency');
                $table->foreignId('reader_transaction_id')->nullable()->constrained('coin_transactions')->restrictOnDelete();
                $table->foreignId('creator_transaction_id')->nullable()->constrained('coin_transactions')->restrictOnDelete();
                $table->timestamps();

                $table->index('purchase_id', 'idx_comic_refunds_purchase');
                $table->index(['reader_id', 'created_at'], 'idx_comic_refunds_reader');
                $table->index(['creator_id', 'created_at'], 'idx_comic_refunds_creator');
                $table->index(['comic_id', 'created_at'], 'idx_comic_refunds_comic');
            });
        }

        // 3. Create creator_debt_ledgers table
        if (! Schema::hasTable('creator_debt_ledgers')) {
            Schema::create('creator_debt_ledgers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('refund_id')->nullable()->constrained('comic_refunds')->restrictOnDelete();
                $table->string('type', 30); // 'debt_incurred', 'debt_recovered'
                $table->unsignedInteger('amount');
                $table->unsignedInteger('debt_before');
                $table->unsignedInteger('debt_after');
                $table->string('reference_type', 80)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                $table->string('description', 255)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['creator_id', 'created_at'], 'idx_debt_ledgers_creator');
                $table->index(['refund_id'], 'idx_debt_ledgers_refund');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_debt_ledgers');
        Schema::dropIfExists('comic_refunds');

        if (Schema::hasTable('wallets') && Schema::hasColumn('wallets', 'debt_balance')) {
            Schema::table('wallets', function (Blueprint $table) {
                $table->dropColumn('debt_balance');
            });
        }
    }
};
