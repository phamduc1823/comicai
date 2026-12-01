<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Allow multiple revenue distributions per comic purchase (for repurchases after refund)
        if (Schema::hasTable('comic_revenue_distributions')) {
            if (! Schema::hasIndex('comic_revenue_distributions', 'idx_rev_dist_purchase')) {
                Schema::table('comic_revenue_distributions', function (Blueprint $table) {
                    $table->index('purchase_id', 'idx_rev_dist_purchase');
                });
            }

            if (Schema::hasIndex('comic_revenue_distributions', 'uk_rev_dist_purchase')) {
                if (DB::getDriverName() === 'mysql') {
                    DB::statement('ALTER TABLE comic_revenue_distributions DROP INDEX uk_rev_dist_purchase');
                } else {
                    Schema::table('comic_revenue_distributions', function (Blueprint $table) {
                        $table->dropUnique('uk_rev_dist_purchase');
                    });
                }
            }
        }

        // 2. Allow multiple refund audit records per comic purchase (for future repurchases and refunds)
        if (Schema::hasTable('comic_refunds')) {
            if (! Schema::hasIndex('comic_refunds', 'idx_comic_refunds_purchase')) {
                Schema::table('comic_refunds', function (Blueprint $table) {
                    $table->index('purchase_id', 'idx_comic_refunds_purchase');
                });
            }

            if (Schema::hasIndex('comic_refunds', 'uk_comic_refunds_purchase')) {
                if (DB::getDriverName() === 'mysql') {
                    DB::statement('ALTER TABLE comic_refunds DROP INDEX uk_comic_refunds_purchase');
                } else {
                    Schema::table('comic_refunds', function (Blueprint $table) {
                        $table->dropUnique('uk_comic_refunds_purchase');
                    });
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('comic_revenue_distributions')) {
            Schema::table('comic_revenue_distributions', function (Blueprint $table) {
                $table->unique('purchase_id', 'uk_rev_dist_purchase');
                $table->dropIndex('idx_rev_dist_purchase');
            });
        }

        if (Schema::hasTable('comic_refunds')) {
            Schema::table('comic_refunds', function (Blueprint $table) {
                $table->unique('purchase_id', 'uk_comic_refunds_purchase');
                $table->dropIndex('idx_comic_refunds_purchase');
            });
        }
    }
};
