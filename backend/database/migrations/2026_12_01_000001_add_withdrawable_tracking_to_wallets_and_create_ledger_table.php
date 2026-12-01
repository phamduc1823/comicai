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
        if (Schema::hasTable('wallets')) {
            Schema::table('wallets', function (Blueprint $table) {
                if (! Schema::hasColumn('wallets', 'withdrawable_balance')) {
                    $table->unsignedInteger('withdrawable_balance')->default(0)->after('balance');
                }
                if (! Schema::hasColumn('wallets', 'needs_withdrawal_reconciliation')) {
                    $table->boolean('needs_withdrawal_reconciliation')->default(false)->after('debt_balance');
                }
                if (! Schema::hasColumn('wallets', 'reconciliation_reason')) {
                    $table->text('reconciliation_reason')->nullable()->after('needs_withdrawal_reconciliation');
                }
            });
        }

        if (! Schema::hasTable('creator_withdrawable_ledgers')) {
            Schema::create('creator_withdrawable_ledgers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('wallet_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('coin_transaction_id')->nullable();
                $table->string('type', 32);
                $table->unsignedInteger('amount');
                $table->unsignedInteger('withdrawable_before');
                $table->unsignedInteger('withdrawable_after');
                $table->string('reference_type', 80)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                $table->unsignedBigInteger('admin_id')->nullable();
                $table->string('idempotency_key', 64)->nullable();
                $table->string('unique_marker', 80)->nullable();
                $table->json('metadata')->nullable();
                $table->string('description', 255);
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('wallet_id', 'fk_cwl_wallet')
                    ->references('id')
                    ->on('wallets')
                    ->onDelete('cascade');

                $table->foreign('user_id', 'fk_cwl_user')
                    ->references('id')
                    ->on('users')
                    ->onDelete('restrict');

                $table->foreign('coin_transaction_id', 'fk_cwl_coin_tx')
                    ->references('id')
                    ->on('coin_transactions')
                    ->nullOnDelete();

                $table->foreign('admin_id', 'fk_cwl_admin')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->unique(['user_id', 'idempotency_key'], 'uk_cwl_user_idempotency');
                $table->unique('unique_marker', 'uk_cwl_unique_marker');

                $table->index(['wallet_id', 'created_at'], 'idx_cwl_wallet_created');
                $table->index(['user_id', 'type', 'created_at'], 'idx_cwl_user_type_created');
                $table->index(['reference_type', 'reference_id'], 'idx_cwl_reference');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_withdrawable_ledgers');

        if (Schema::hasTable('wallets')) {
            Schema::table('wallets', function (Blueprint $table) {
                $columns = array_values(array_filter([
                    Schema::hasColumn('wallets', 'reconciliation_reason') ? 'reconciliation_reason' : null,
                    Schema::hasColumn('wallets', 'needs_withdrawal_reconciliation') ? 'needs_withdrawal_reconciliation' : null,
                    Schema::hasColumn('wallets', 'withdrawable_balance') ? 'withdrawable_balance' : null,
                ]));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
