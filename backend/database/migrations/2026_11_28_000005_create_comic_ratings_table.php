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
        Schema::create('comic_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('comic_id')->constrained('comics')->onDelete('cascade');
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->unsignedTinyInteger('rating'); // 1 to 5 stars
            $table->timestamps();

            // Enforce each user can only rate each comic once
            $table->unique(['comic_id', 'user_id'], 'uq_comic_ratings_comic_user');

            // Index for high-performance aggregate queries (avg, count, distribution)
            $table->index(['comic_id', 'rating'], 'idx_comic_ratings_comic_rating');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('comic_ratings');
    }
};
