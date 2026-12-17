<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('creator_applications', function (Blueprint $table) {
            $table->text('phone')->nullable(); // Lưu dạng mã hóa.
            $table->timestamp('phone_verified_at')->nullable();
            $table->timestamp('commitment_accepted_at')->nullable();
            $table->string('commitment_version', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('creator_applications', function (Blueprint $table) {
            $table->dropColumn(['phone', 'phone_verified_at', 'commitment_accepted_at', 'commitment_version']);
        });
    }
};
