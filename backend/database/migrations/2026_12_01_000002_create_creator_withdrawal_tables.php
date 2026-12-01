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
        if (! Schema::hasTable('creator_bank_accounts')) {
            Schema::create('creator_bank_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('bank_name', 100);
                $table->string('bank_code', 32)->nullable();
                $table->string('account_holder_name', 150);
                $table->text('account_number_encrypted');
                $table->string('account_number_last4', 4);
                $table->string('branch', 150)->nullable();
                $table->string('qr_image_path', 255)->nullable();
                $table->boolean('is_default')->default(false);
                $table->unsignedTinyInteger('default_slot')->nullable();
                $table->timestamps();

                $table->foreign('user_id', 'fk_cba_user')
                    ->references('id')
                    ->on('users')
                    ->onDelete('cascade');

                $table->index(['user_id', 'is_default'], 'idx_cba_user_default');
                $table->unique(['user_id', 'default_slot'], 'uk_cba_user_default_slot');
            });
        }

        if (! Schema::hasTable('creator_withdrawal_requests')) {
            Schema::create('creator_withdrawal_requests', function (Blueprint $table) {
                $table->id();
                $table->string('withdrawal_code', 32)->unique('uk_cwr_withdrawal_code');
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('wallet_id');
                $table->unsignedBigInteger('bank_account_id')->nullable();

                // Immutable bank snapshot at submission time
                $table->string('bank_name', 100);
                $table->string('bank_code', 32)->nullable();
                $table->string('account_holder_name', 150);
                $table->text('account_number_encrypted');
                $table->string('account_number_last4', 4);
                $table->string('branch', 150)->nullable();
                $table->string('qr_image_path', 255)->nullable();

                // Financial amounts
                $table->unsignedInteger('amount_vnd');
                $table->unsignedInteger('amount_coin');
                $table->unsignedInteger('exchange_rate');
                $table->unsignedInteger('fee_vnd')->default(0);
                $table->unsignedInteger('net_amount_vnd');

                // State machine & idempotency
                $table->string('status', 24)->default('pending');
                $table->string('idempotency_key', 64)->nullable();

                // Coin ledger references
                $table->unsignedBigInteger('hold_transaction_id');
                $table->unsignedBigInteger('refund_transaction_id')->nullable();

                // Processing & Audit fields
                $table->unsignedBigInteger('processed_by')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->unsignedBigInteger('paid_by')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->unsignedBigInteger('rejected_by')->nullable();
                $table->timestamp('rejected_at')->nullable();
                $table->unsignedBigInteger('failed_by')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->text('reason')->nullable();
                $table->string('bank_transaction_reference', 120)->nullable();
                $table->string('bank_error_code', 50)->nullable();
                $table->string('failure_proof_path', 255)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->foreign('user_id', 'fk_cwr_user')
                    ->references('id')
                    ->on('users')
                    ->onDelete('restrict');

                $table->foreign('wallet_id', 'fk_cwr_wallet')
                    ->references('id')
                    ->on('wallets')
                    ->onDelete('restrict');

                $table->foreign('bank_account_id', 'fk_cwr_bank_account')
                    ->references('id')
                    ->on('creator_bank_accounts')
                    ->nullOnDelete();

                $table->foreign('hold_transaction_id', 'fk_cwr_hold_tx')
                    ->references('id')
                    ->on('coin_transactions')
                    ->onDelete('restrict');

                $table->foreign('refund_transaction_id', 'fk_cwr_refund_tx')
                    ->references('id')
                    ->on('coin_transactions')
                    ->onDelete('restrict');

                $table->foreign('processed_by', 'fk_cwr_processed_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->foreign('paid_by', 'fk_cwr_paid_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->foreign('rejected_by', 'fk_cwr_rejected_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->foreign('failed_by', 'fk_cwr_failed_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->unique(['user_id', 'idempotency_key'], 'uk_cwr_user_idempotency');
                $table->index(['user_id', 'status', 'created_at'], 'idx_cwr_user_status_created');
                $table->index(['status', 'created_at'], 'idx_cwr_status_created');
            });
        }

        if (! Schema::hasTable('creator_withdrawal_status_histories')) {
            Schema::create('creator_withdrawal_status_histories', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('withdrawal_request_id');
                $table->string('old_status', 24)->nullable();
                $table->string('new_status', 24);
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_role', 32);
                $table->text('reason')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('withdrawal_request_id', 'fk_cwsh_request')
                    ->references('id')
                    ->on('creator_withdrawal_requests')
                    ->onDelete('cascade');

                $table->foreign('actor_id', 'fk_cwsh_actor')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->index(['withdrawal_request_id', 'created_at'], 'idx_cwsh_req_created');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_withdrawal_status_histories');
        Schema::dropIfExists('creator_withdrawal_requests');
        Schema::dropIfExists('creator_bank_accounts');
    }
};
