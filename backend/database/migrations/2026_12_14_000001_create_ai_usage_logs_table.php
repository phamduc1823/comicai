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
        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_type', 20)->default('guest');
            $table->string('actor_key_hash', 64)->nullable();
            $table->string('task_type', 50);
            $table->string('prompt_version', 32)->nullable();
            $table->string('provider', 30)->default('gemini');
            $table->string('model', 80);
            $table->string('reference_type', 80)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('coin_transaction_id')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('candidates_tokens')->default(0);
            $table->unsignedInteger('thoughts_tokens')->default(0);
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->decimal('estimated_cost_usd', 12, 8)->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('status', 20)->default('success');
            $table->string('error_code', 50)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('user_id', 'fk_ai_usage_user')
                ->references('id')
                ->on('users')
                ->onDelete('set null');

            $table->foreign('coin_transaction_id', 'fk_ai_usage_coin_tx')
                ->references('id')
                ->on('coin_transactions')
                ->onDelete('set null');

            $table->index('created_at', 'idx_ai_usage_created_at');
            $table->index(['model', 'created_at'], 'idx_ai_usage_model_time');
            $table->index(['user_id', 'created_at'], 'idx_ai_usage_user_time');
            $table->index(['task_type', 'created_at'], 'idx_ai_usage_task_time');
            $table->index(['user_id', 'task_type', 'created_at'], 'idx_ai_usage_user_task_time');
            $table->index(['actor_key_hash', 'task_type', 'created_at'], 'idx_ai_usage_actor_task_time');
            $table->index(['status', 'created_at'], 'idx_ai_usage_status_time');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
    }
};
