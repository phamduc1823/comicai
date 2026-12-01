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
        // 1. Settings table for manual bank transfer QR payments
        Schema::create('coin_payment_settings', function (Blueprint $table) {
            $table->id();
            $table->string('bank_name', 100)->default('MBBank');
            $table->string('bank_bin', 20)->default('970422');
            $table->string('account_number', 64)->default('0383389807');
            $table->string('account_name', 128)->default('PHAM VIET DUC');
            $table->string('qr_image_path', 255)->nullable();
            $table->string('email_notification', 190)->nullable();
            $table->boolean('email_notification_enabled')->default(true);
            $table->unsignedSmallInteger('qr_expiration_minutes')->default(10);
            $table->text('payment_notice')->nullable();
            $table->string('policy_version', 32)->default('v1.0');
            $table->text('policy_content')->nullable();
            $table->timestamps();
        });

        // 2. Orders table for coin top-up payments
        Schema::create('coin_payment_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('order_code', 16)->unique();
            $table->string('package_id', 32);
            $table->unsignedInteger('coin_amount');
            $table->unsignedInteger('payment_amount');
            $table->string('bank_code', 32)->nullable();
            $table->string('bank_bin', 20)->nullable();
            $table->string('bank_account_number', 64);
            $table->string('bank_account_name', 128);
            $table->string('transfer_content', 128);
            $table->string('status', 32)->default('pending');
            $table->text('qr_url')->nullable();
            $table->string('policy_version', 32)->default('v1.0');
            $table->timestamp('policy_accepted_at');
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('bank_reference', 128)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            // Indexes
            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']);
            $table->index('expires_at');
            $table->index('created_at');
        });

        // 3. Audit trail table for admin actions on payment orders
        Schema::create('coin_payment_audits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_order_id')->constrained('coin_payment_orders')->cascadeOnDelete();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 64);
            $table->string('old_status', 32)->nullable();
            $table->string('new_status', 32);
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['payment_order_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('coin_payment_audits');
        Schema::dropIfExists('coin_payment_orders');
        Schema::dropIfExists('coin_payment_settings');
    }
};
