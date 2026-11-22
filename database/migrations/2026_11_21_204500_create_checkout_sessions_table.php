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
        Schema::create('checkout_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('session_token', 64)->unique();
            $table->foreignId('parent_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('payment_method')->default('bakong_khqr');
            $table->string('coupon_code', 50)->nullable();
            $table->text('notes')->nullable();
            $table->json('shipping_address');
            $table->json('billing_address')->nullable();
            $table->json('shipping_methods')->nullable();
            $table->json('checkout_snapshot');
            $table->enum('status', ['pending', 'completed', 'timed_out', 'cancelled'])->default('pending')->index();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::table('bakong_transactions', function (Blueprint $table) {
            $table->dropForeign(['parent_order_id']);
            $table->dropForeign(['child_order_id']);
        });

        Schema::table('bakong_transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_order_id')->nullable()->change();
            $table->unsignedBigInteger('child_order_id')->nullable()->change();
            $table->foreignId('checkout_session_id')->nullable()->after('child_order_id')->constrained('checkout_sessions')->nullOnDelete();

            $table->foreign('parent_order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('child_order_id')->references('id')->on('orders')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('bakong_transactions', function (Blueprint $table) {
            $table->dropForeign(['checkout_session_id']);
            $table->dropColumn('checkout_session_id');
        });

        Schema::dropIfExists('checkout_sessions');
    }
};
