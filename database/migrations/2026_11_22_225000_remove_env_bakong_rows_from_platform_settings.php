<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('platform_settings')
            ->whereIn('key', ['bakong_environment', 'bakong_api_url'])
            ->delete();

        Cache::forget('platform_setting_bakong_environment');
        Cache::forget('platform_setting_bakong_api_url');
    }

    public function down(): void
    {
        // Managed in .env (BAKONG_ENVIRONMENT and BAKONG_API_URL)
    }
};
