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
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `users` MODIFY COLUMN `status` ENUM('active', 'suspended', 'deactivated', 'pending_deletion', 'deleted') NOT NULL DEFAULT 'active'");
        }

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('deactivated_at')->nullable()->after('status');
            $table->timestamp('deletion_scheduled_at')->nullable()->index()->after('deactivated_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['deletion_scheduled_at']);
            $table->dropColumn(['deactivated_at', 'deletion_scheduled_at']);
        });

        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::table('users')
                ->whereIn('status', ['deactivated', 'pending_deletion'])
                ->update(['status' => 'active']);
            DB::statement("ALTER TABLE `users` MODIFY COLUMN `status` ENUM('active', 'suspended', 'deleted') NOT NULL DEFAULT 'active'");
        }
    }
};
