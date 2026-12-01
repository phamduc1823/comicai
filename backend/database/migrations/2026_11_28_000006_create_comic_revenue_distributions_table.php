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
        if (! Schema::hasTable('comic_revenue_distributions')) {
            Schema::create('comic_revenue_distributions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('purchase_id')->constrained('comic_purchases')->cascadeOnDelete();
                $table->foreignId('comic_id')->constrained('comics')->cascadeOnDelete();
                $table->foreignId('reader_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('creator_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedInteger('gross_amount');
                $table->unsignedInteger('creator_share_rate'); // Basis points (e.g. 7000 = 70.00%)
                $table->unsignedInteger('creator_amount');     // Exact coins credited to creator
                $table->unsignedInteger('platform_amount');    // Exact coins retained by platform
                $table->foreignId('creator_transaction_id')->nullable()->constrained('coin_transactions')->nullOnDelete();
                $table->string('status', 20)->default('settled'); // 'settled', 'refunded'
                $table->timestamps();

                // Index for looking up distributions by purchase (non-unique to support repurchases after refund)
                $table->index('purchase_id', 'idx_rev_dist_purchase');
                $table->index(['creator_id', 'created_at'], 'idx_rev_dist_creator');
                $table->index(['comic_id', 'created_at'], 'idx_rev_dist_comic');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('comic_revenue_distributions');
    }
};
