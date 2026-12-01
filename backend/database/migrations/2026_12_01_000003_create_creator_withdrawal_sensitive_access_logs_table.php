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
        if (! Schema::hasTable('creator_withdrawal_sensitive_access_logs')) {
            Schema::create('creator_withdrawal_sensitive_access_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('withdrawal_request_id');
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('actor_role', 32);
                $table->string('action', 64);
                $table->text('reason');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->foreign('withdrawal_request_id', 'fk_cwsal_request')
                    ->references('id')
                    ->on('creator_withdrawal_requests')
                    ->onDelete('cascade');

                $table->foreign('actor_id', 'fk_cwsal_actor')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->index(['withdrawal_request_id', 'created_at'], 'idx_cwsal_req_created');
                $table->index(['actor_id', 'created_at'], 'idx_cwsal_actor_created');
                $table->index(['action', 'created_at'], 'idx_cwsal_action_created');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('creator_withdrawal_sensitive_access_logs');
    }
};
