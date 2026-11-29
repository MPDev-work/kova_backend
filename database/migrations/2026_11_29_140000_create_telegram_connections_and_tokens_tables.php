<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('chat_id', 64)->unique();
            $table->string('telegram_user_id', 64)->nullable();
            $table->string('telegram_username', 100)->nullable();
            $table->string('telegram_first_name', 150)->nullable();
            $table->string('role_scope', 20)->default('seller'); // admin | seller
            $table->boolean('is_active')->default(true);
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'role_scope']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_connections');
    }
};
