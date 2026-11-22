<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->dropForeign(['store_id']);
        });

        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->change();
            $table->foreign('store_id')->references('id')->on('stores')->nullOnDelete();
        });

        // Consolidate existing shipping methods under Root Admin global management
        DB::table('shipping_methods')->update(['store_id' => null]);
    }

    public function down(): void
    {
        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->dropForeign(['store_id']);
        });

        Schema::table('shipping_methods', function (Blueprint $table) {
            $table->foreignId('store_id')->nullable()->change();
            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();
        });
    }
};
