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
        if (! Schema::hasTable('ai_usage_logs')) {
            return;
        }

        $hasColumn = Schema::hasColumn('ai_usage_logs', 'request_id');
        $hasIndex = Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id');

        if ($hasColumn && $hasIndex) {
            return;
        }

        Schema::table('ai_usage_logs', function (Blueprint $table) use ($hasColumn, $hasIndex) {
            if (! $hasColumn) {
                $table->string('request_id', 64)->nullable()->after('id');
            }

            if (! $hasIndex) {
                $table->index('request_id', 'idx_ai_usage_request_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('ai_usage_logs')) {
            return;
        }

        $hasColumn = Schema::hasColumn('ai_usage_logs', 'request_id');
        $hasIndex = Schema::hasIndex('ai_usage_logs', 'idx_ai_usage_request_id');

        if (! $hasColumn && ! $hasIndex) {
            return;
        }

        Schema::table('ai_usage_logs', function (Blueprint $table) use ($hasColumn, $hasIndex) {
            if ($hasIndex) {
                $table->dropIndex('idx_ai_usage_request_id');
            }

            if ($hasColumn) {
                $table->dropColumn('request_id');
            }
        });
    }
};
