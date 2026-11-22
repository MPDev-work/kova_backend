<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bakong_accounts', function (Blueprint $table) {
            $table->string('registered_email')->nullable()->change();
            $table->longText('encrypted_token')->nullable()->change();
        });

        // Ensure centralized platform Bakong settings exist in platform_settings
        $now = now();

        // If any store already had an encrypted Bakong token saved, migrate it to the platform setting
        // so existing KHQR checkout flows continue seamlessly without requiring re-entry.
        $existingStoreEncryptedToken = DB::table('bakong_accounts')
            ->whereNotNull('encrypted_token')
            ->where('encrypted_token', '!=', '')
            ->orderByDesc('updated_at')
            ->value('encrypted_token');

        $tokenSetting = DB::table('platform_settings')->where('key', 'bakong_api_token')->first();
        if (! $tokenSetting) {
            DB::table('platform_settings')->insert([
                'key' => 'bakong_api_token',
                'value' => $existingStoreEncryptedToken ?: '',
                'group' => 'bakong',
                'type' => 'string',
                'is_public' => false,
                'description' => 'Centralized NBC Bakong Open API JWT token (encrypted at rest) used to generate and verify KHQR payments for all stores.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } elseif (empty($tokenSetting->value) && ! empty($existingStoreEncryptedToken)) {
            DB::table('platform_settings')
                ->where('id', $tokenSetting->id)
                ->update([
                    'value' => $existingStoreEncryptedToken,
                    'group' => 'bakong',
                    'is_public' => false,
                    'updated_at' => $now,
                ]);
        }

        if (! DB::table('platform_settings')->where('key', 'bakong_environment')->exists()) {
            DB::table('platform_settings')->insert([
                'key' => 'bakong_environment',
                'value' => (string) config('bakong.environment', 'production'),
                'group' => 'bakong',
                'type' => 'string',
                'is_public' => false,
                'description' => 'NBC Bakong Open API environment (production or sit).',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! DB::table('platform_settings')->where('key', 'bakong_api_url')->exists()) {
            DB::table('platform_settings')->insert([
                'key' => 'bakong_api_url',
                'value' => (string) config('bakong.api_url', 'https://api-bakong.nbc.gov.kh'),
                'group' => 'bakong',
                'type' => 'string',
                'is_public' => false,
                'description' => 'NBC Bakong Open API base URL used for KHQR verification.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('platform_settings')->where('key', 'bakong_api_token')->delete();
    }
};
