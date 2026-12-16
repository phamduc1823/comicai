<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Quota + billing state of every AI post-writer request (CAI-AI-POST-P1).
        // The topic is never stored; a draft is kept encrypted for a short time only.
        Schema::create('ai_post_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('client_request_id', 64);
            $table->char('payload_hash', 64);
            $table->string('mode', 10);
            $table->date('quota_date');
            // 1 while this request owns the daily free generation, NULL otherwise.
            // The unique index below makes "one free generation per day" a database guarantee.
            $table->unsignedTinyInteger('free_slot')->nullable();
            $table->string('charge_type', 10);
            $table->unsignedInteger('coin_cost')->default(0);
            $table->string('status', 20)->default('processing');
            $table->string('outcome', 40)->nullable();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('refund_transaction_id')->nullable();
            // Encrypted JSON is several times the size of the draft, more than TEXT can hold in the worst case.
            $table->mediumText('result')->nullable();
            $table->timestamp('result_expires_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id', 'fk_ai_post_requests_user')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('debit_transaction_id', 'fk_ai_post_requests_debit')->references('id')->on('coin_transactions')->onDelete('set null');
            $table->foreign('refund_transaction_id', 'fk_ai_post_requests_refund')->references('id')->on('coin_transactions')->onDelete('set null');

            $table->unique(['user_id', 'client_request_id'], 'uk_ai_post_requests_client');
            $table->unique(['user_id', 'quota_date', 'free_slot'], 'uk_ai_post_requests_free_slot');
            $table->index(['status', 'updated_at'], 'idx_ai_post_requests_status');
            $table->index('created_at', 'idx_ai_post_requests_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_post_requests');
    }
};
