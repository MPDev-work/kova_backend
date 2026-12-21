<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('addresses') && ! Schema::hasColumn('addresses', 'shipping_method_id')) {
            Schema::table('addresses', function (Blueprint $table) {
                $table->foreignId('shipping_method_id')
                    ->nullable()
                    ->after('postal_code')
                    ->constrained('shipping_methods')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('addresses') && Schema::hasColumn('addresses', 'shipping_method_id')) {
            Schema::table('addresses', function (Blueprint $table) {
                $table->dropForeign(['shipping_method_id']);
                $table->dropColumn('shipping_method_id');
            });
        }
    }
};
