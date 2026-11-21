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
        Schema::create('store_payment_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained('stores')->cascadeOnDelete();
            $table->string('payment_method')->default('bakong');
            $table->boolean('is_enabled')->default(true);
            $table->boolean('is_connected')->default(false);
            $table->timestamp('connected_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bakong_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained('stores')->cascadeOnDelete();
            $table->string('bakong_account_id');
            $table->string('registered_email');
            $table->string('merchant_name');
            $table->string('merchant_city')->default('Phnom Penh');
            $table->string('merchant_category_code')->nullable();
            $table->longText('encrypted_token');
            $table->timestamp('token_expires_at')->nullable();
            $table->enum('connection_status', ['connected', 'disconnected', 'expired', 'invalid'])->default('disconnected');
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bakong_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
            $table->foreignId('parent_order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('child_order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('bill_number')->unique();
            $table->string('transaction_reference')->index();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('USD');
            $table->longText('khqr_payload');
            $table->string('qr_md5')->index();
            $table->enum('payment_status', ['pending', 'successful', 'failed', 'expired'])->default('pending')->index();
            $table->string('bakong_hash')->nullable()->index();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at');
            $table->json('raw_response')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->nullable()->constrained('stores')->cascadeOnDelete();
            $table->foreignId('parent_order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('child_order_id')->nullable()->constrained('orders')->cascadeOnDelete();
            $table->enum('transaction_type', ['payment', 'refund', 'payout'])->default('payment');
            $table->string('payment_method')->default('bakong_khqr');
            $table->string('transaction_reference')->unique();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('USD');
            $table->enum('status', ['pending', 'completed', 'failed'])->default('pending')->index();
            $table->json('gateway_response')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');
        Schema::dropIfExists('bakong_transactions');
        Schema::dropIfExists('bakong_accounts');
        Schema::dropIfExists('store_payment_configurations');
    }
};
