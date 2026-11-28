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
        if (! Schema::hasTable('platform_revenue_ledgers')) {
            Schema::create('platform_revenue_ledgers', function (Blueprint $table) {
                $table->id();
                $table->string('transaction_type', 40); // 'platform_revenue', 'platform_reversal', 'platform_adjustment'
                $table->unsignedInteger('amount');     // Exact coins reversed or retained
                $table->foreignId('purchase_id')->constrained('comic_purchases')->restrictOnDelete();
                $table->foreignId('distribution_id')->nullable()->constrained('comic_revenue_distributions')->restrictOnDelete();
                $table->foreignId('refund_id')->nullable()->constrained('comic_refunds')->restrictOnDelete();
                $table->foreignId('comic_id')->constrained('comics')->restrictOnDelete();
                $table->foreignId('reader_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('admin_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('status', 30)->default('completed'); // 'completed', 'reversed', 'pending'
                $table->string('idempotency_key', 80)->nullable()->unique('uk_plat_rev_ledger_idemp');
                $table->string('description', 255)->nullable();
                $table->timestamp('recorded_at')->useCurrent();

                // Unique constraints & indexes
                // At most one platform reversal per refund
                $table->unique('refund_id', 'uk_plat_rev_ledger_refund');
                $table->index(['transaction_type', 'recorded_at'], 'idx_plat_rev_type_time');
                $table->index(['comic_id', 'recorded_at'], 'idx_plat_rev_comic');
                $table->index(['creator_id', 'recorded_at'], 'idx_plat_rev_creator');
                $table->index(['purchase_id', 'transaction_type'], 'idx_plat_rev_purchase_type');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('platform_revenue_ledgers');
    }
};
