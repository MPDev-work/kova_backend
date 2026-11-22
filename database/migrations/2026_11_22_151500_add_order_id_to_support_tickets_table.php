<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            if (! Schema::hasColumn('support_tickets', 'order_id')) {
                $table->foreignId('order_id')
                    ->nullable()
                    ->after('store_id')
                    ->constrained('orders')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            if (Schema::hasColumn('support_tickets', 'order_id')) {
                $table->dropConstrainedForeignId('order_id');
            }
        });
    }
};
