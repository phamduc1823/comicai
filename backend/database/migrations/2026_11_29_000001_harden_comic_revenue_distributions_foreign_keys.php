<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Hardens financial ledger integrity: Replaces CASCADE with RESTRICT
     * on comic_revenue_distributions foreign keys to prevent deletion
     * of users, comics, or purchases from erasing financial audit trails.
     */
    public function up(): void
    {
        // SQLite in-memory does not support dropping foreign keys by constraint name
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        if (Schema::hasTable('comic_revenue_distributions')) {
            Schema::table('comic_revenue_distributions', function (Blueprint $table) {
                // Drop existing cascade foreign keys
                $table->dropForeign('comic_revenue_distributions_comic_id_foreign');
                $table->dropForeign('comic_revenue_distributions_creator_id_foreign');
                $table->dropForeign('comic_revenue_distributions_reader_id_foreign');
                $table->dropForeign('comic_revenue_distributions_purchase_id_foreign');

                // Re-add foreign keys with RESTRICT to protect financial history
                $table->foreign('comic_id', 'comic_revenue_distributions_comic_id_foreign')
                      ->references('id')->on('comics')
                      ->restrictOnDelete();

                $table->foreign('creator_id', 'comic_revenue_distributions_creator_id_foreign')
                      ->references('id')->on('users')
                      ->restrictOnDelete();

                $table->foreign('reader_id', 'comic_revenue_distributions_reader_id_foreign')
                      ->references('id')->on('users')
                      ->restrictOnDelete();

                $table->foreign('purchase_id', 'comic_revenue_distributions_purchase_id_foreign')
                      ->references('id')->on('comic_purchases')
                      ->restrictOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        if (Schema::hasTable('comic_revenue_distributions')) {
            Schema::table('comic_revenue_distributions', function (Blueprint $table) {
                $table->dropForeign('comic_revenue_distributions_comic_id_foreign');
                $table->dropForeign('comic_revenue_distributions_creator_id_foreign');
                $table->dropForeign('comic_revenue_distributions_reader_id_foreign');
                $table->dropForeign('comic_revenue_distributions_purchase_id_foreign');

                $table->foreign('comic_id', 'comic_revenue_distributions_comic_id_foreign')
                      ->references('id')->on('comics')
                      ->cascadeOnDelete();

                $table->foreign('creator_id', 'comic_revenue_distributions_creator_id_foreign')
                      ->references('id')->on('users')
                      ->cascadeOnDelete();

                $table->foreign('reader_id', 'comic_revenue_distributions_reader_id_foreign')
                      ->references('id')->on('users')
                      ->cascadeOnDelete();

                $table->foreign('purchase_id', 'comic_revenue_distributions_purchase_id_foreign')
                      ->references('id')->on('comic_purchases')
                      ->cascadeOnDelete();
            });
        }
    }
};
