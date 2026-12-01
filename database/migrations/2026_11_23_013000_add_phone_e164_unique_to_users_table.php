<?php

use App\Services\Notification\PhoneNumberService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_e164', 20)->nullable()->unique()->after('phone');
        });

        $phoneService = new PhoneNumberService;
        $seen = [];

        $users = DB::table('users')
            ->whereNull('deleted_at')
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->orderByRaw('CASE WHEN phone_verified_at IS NOT NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->select(['id', 'phone'])
            ->get();

        foreach ($users as $user) {
            $normalized = $phoneService->normalize($user->phone);
            if ($normalized === null || isset($seen[$normalized])) {
                continue;
            }
            $seen[$normalized] = true;
            DB::table('users')
                ->where('id', $user->id)
                ->update(['phone_e164' => $normalized]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone_e164']);
            $table->dropColumn('phone_e164');
        });
    }
};
