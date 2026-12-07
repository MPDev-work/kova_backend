<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_verification_codes')) {
            return;
        }

        Schema::table('user_verification_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('user_verification_codes', 'attempts')) {
                $table->unsignedTinyInteger('attempts')->default(0)->after('code_hash');
            }

            if (! Schema::hasColumn('user_verification_codes', 'locked_until')) {
                $table->timestamp('locked_until')->nullable()->after('attempts');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_verification_codes')) {
            return;
        }

        Schema::table('user_verification_codes', function (Blueprint $table) {
            $columns = [];

            if (Schema::hasColumn('user_verification_codes', 'locked_until')) {
                $columns[] = 'locked_until';
            }

            if (Schema::hasColumn('user_verification_codes', 'attempts')) {
                $columns[] = 'attempts';
            }

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
