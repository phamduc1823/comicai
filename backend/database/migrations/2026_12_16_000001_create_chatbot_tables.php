<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Quota + billing state of every AI chat request. Holds no message text.
        Schema::create('chatbot_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('client_request_id', 64);
            $table->char('message_hash', 64);
            $table->date('quota_date');
            // 1 while this request owns the daily free message, NULL otherwise.
            // The unique index below makes "one free message per day" a database guarantee.
            $table->unsignedTinyInteger('free_slot')->nullable();
            $table->string('charge_type', 10);
            $table->unsignedInteger('coin_cost')->default(0);
            $table->string('status', 20)->default('processing');
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('refund_transaction_id')->nullable();
            $table->string('error_code', 50)->nullable();
            $table->timestamps();

            $table->foreign('user_id', 'fk_chatbot_requests_user')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('debit_transaction_id', 'fk_chatbot_requests_debit')->references('id')->on('coin_transactions')->onDelete('set null');
            $table->foreign('refund_transaction_id', 'fk_chatbot_requests_refund')->references('id')->on('coin_transactions')->onDelete('set null');

            $table->unique(['user_id', 'client_request_id'], 'uk_chatbot_requests_client');
            $table->unique(['user_id', 'quota_date', 'free_slot'], 'uk_chatbot_requests_free_slot');
            $table->index(['status', 'updated_at'], 'idx_chatbot_requests_status');
        });

        // Today-only conversation history (purged daily).
        Schema::create('chatbot_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('chatbot_request_id');
            $table->string('role', 10);
            $table->text('content');
            $table->json('comics')->nullable();
            $table->date('chat_date');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('user_id', 'fk_chatbot_messages_user')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('chatbot_request_id', 'fk_chatbot_messages_request')->references('id')->on('chatbot_requests')->onDelete('cascade');

            $table->index(['user_id', 'chat_date', 'id'], 'idx_chatbot_messages_user_day');
            $table->index('chat_date', 'idx_chatbot_messages_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_messages');
        Schema::dropIfExists('chatbot_requests');
    }
};
