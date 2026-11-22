<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->timestamp('customer_last_read_at')->nullable()->after('status');
            $table->timestamp('staff_last_read_at')->nullable()->after('customer_last_read_at');
            $table->timestamp('customer_deleted_at')->nullable()->after('staff_last_read_at');
            $table->timestamp('staff_deleted_at')->nullable()->after('customer_deleted_at');
            $table->foreignId('blocked_by_user_id')->nullable()->after('staff_deleted_at')->constrained('users')->nullOnDelete();
            $table->timestamp('blocked_at')->nullable()->after('blocked_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropForeign(['blocked_by_user_id']);
            $table->dropColumn([
                'customer_last_read_at',
                'staff_last_read_at',
                'customer_deleted_at',
                'staff_deleted_at',
                'blocked_by_user_id',
                'blocked_at',
            ]);
        });
    }
};
