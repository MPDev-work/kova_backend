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
        Schema::table('store_applications', function (Blueprint $table) {
            $table->string('province', 100)->nullable()->after('store_address');
            $table->string('district', 100)->nullable()->after('province');
            $table->string('commune', 100)->nullable()->after('district');
            $table->string('google_maps_url', 1000)->nullable()->after('commune');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('store_applications', function (Blueprint $table) {
            $table->dropColumn(['province', 'district', 'commune', 'google_maps_url']);
        });
    }
};
