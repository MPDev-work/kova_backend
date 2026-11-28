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
        Schema::create('acleda_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('store_id')->nullable()->constrained('stores')->nullOnDelete();
            $table->foreignId('parent_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('child_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('checkout_session_id')->nullable()->constrained('checkout_sessions')->nullOnDelete();
            $table->foreignId('bakong_transaction_id')->nullable()->constrained('bakong_transactions')->nullOnDelete();
            $table->string('order_reference', 120)->index();
            $table->string('transaction_id', 100)->unique();
            $table->string('gateway_transaction_id', 120)->nullable()->index();
            $table->string('gateway_mode', 32)->default('xpay');
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3)->default('USD');
            $table->text('deeplink');
            $table->longText('qr_string')->nullable();
            $table->text('return_url')->nullable();
            $table->text('callback_url')->nullable();
            $table->enum('status', ['pending', 'successful', 'failed', 'expired'])->default('pending')->index();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->json('gateway_request')->nullable();
            $table->json('gateway_response')->nullable();
            $table->json('webhook_payload')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('acleda_transactions');
    }
};
