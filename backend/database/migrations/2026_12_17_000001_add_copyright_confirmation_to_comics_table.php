<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comics', function (Blueprint $table) {
            $table->timestamp('copyright_confirmed_at')->nullable();
            $table->string('copyright_policy_version', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comics', function (Blueprint $table) {
            $table->dropColumn(['copyright_confirmed_at', 'copyright_policy_version']);
        });
    }
};
