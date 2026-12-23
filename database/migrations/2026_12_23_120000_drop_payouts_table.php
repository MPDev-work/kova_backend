<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('payouts');
    }

    public function down(): void
    {
        if (! Schema::hasTable('payouts')) {
            Schema::create('payouts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('store_id')->constrained('stores')->cascadeOnDelete();
                $table->string('payout_reference')->unique();
                $table->decimal('amount', 12, 2);
                $table->enum('status', ['requested', 'processing', 'completed', 'rejected'])->default('requested')->index();
                $table->string('payment_method')->default('bakong');
                $table->json('payout_details')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }
};
