<?php

namespace Database\Seeders;

use App\Models\PlatformSetting;
use Illuminate\Database\Seeder;

class PlatformSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = [
            // General & Branding
            ['key' => 'site_name', 'value' => 'Kova Global', 'group' => 'general', 'type' => 'string', 'is_public' => true, 'description' => 'Marketplace platform name'],
            ['key' => 'site_description', 'value' => 'Premier multi-vendor e-commerce marketplace powered by dynamic Bakong KHQR payments', 'group' => 'general', 'type' => 'string', 'is_public' => true, 'description' => 'Platform description'],
            ['key' => 'site_logo', 'value' => '', 'group' => 'branding', 'type' => 'string', 'is_public' => true, 'description' => 'Platform logo URL'],
            ['key' => 'site_favicon', 'value' => '', 'group' => 'branding', 'type' => 'string', 'is_public' => true, 'description' => 'Platform favicon URL'],
            ['key' => 'contact_email', 'value' => 'support@kovaglobal.com', 'group' => 'general', 'type' => 'string', 'is_public' => true, 'description' => 'Official contact email'],
            ['key' => 'contact_phone', 'value' => '+855 23 999 888', 'group' => 'general', 'type' => 'string', 'is_public' => true, 'description' => 'Official contact phone number'],
            ['key' => 'social_links', 'value' => json_encode(['facebook' => 'https://facebook.com/kovaglobal', 'telegram' => 'https://t.me/kovaglobal']), 'group' => 'general', 'type' => 'json', 'is_public' => true, 'description' => 'Platform social links'],

            // Financial & Currency
            ['key' => 'default_currency', 'value' => 'USD', 'group' => 'financial', 'type' => 'string', 'is_public' => true, 'description' => 'Platform base currency (USD or KHR)'],
            ['key' => 'supported_currencies', 'value' => json_encode(['USD', 'KHR']), 'group' => 'financial', 'type' => 'json', 'is_public' => true, 'description' => 'Supported currencies'],
            ['key' => 'khr_exchange_rate', 'value' => '4100', 'group' => 'financial', 'type' => 'number', 'is_public' => true, 'description' => 'USD to KHR exchange rate'],
            ['key' => 'global_commission_percentage', 'value' => '10.00', 'group' => 'financial', 'type' => 'number', 'is_public' => false, 'description' => 'Platform default commission percentage'],
            ['key' => 'commission_enabled', 'value' => 'true', 'group' => 'financial', 'type' => 'boolean', 'is_public' => false, 'description' => 'Enable or disable marketplace commissions'],
            ['key' => 'tax_percentage', 'value' => '0.00', 'group' => 'financial', 'type' => 'number', 'is_public' => true, 'description' => 'Default tax percentage'],

            // Operational & Registration
            ['key' => 'maintenance_mode', 'value' => 'false', 'group' => 'general', 'type' => 'boolean', 'is_public' => true, 'description' => 'Platform maintenance mode flag'],
            ['key' => 'allow_store_registration', 'value' => 'true', 'group' => 'general', 'type' => 'boolean', 'is_public' => true, 'description' => 'Allow customers to apply to become store owners'],
            ['key' => 'auto_approve_stores', 'value' => 'false', 'group' => 'general', 'type' => 'boolean', 'is_public' => false, 'description' => 'Auto approve store applications without admin review'],

            // Telegram Notifications
            ['key' => 'telegram_bot_token', 'value' => '', 'group' => 'notification', 'type' => 'string', 'is_public' => false, 'description' => 'Telegram Bot API Token'],
            ['key' => 'telegram_admin_chat_id', 'value' => '', 'group' => 'notification', 'type' => 'string', 'is_public' => false, 'description' => 'Telegram Admin Chat ID for platform notifications'],
            ['key' => 'telegram_notifications_enabled', 'value' => 'false', 'group' => 'notification', 'type' => 'boolean', 'is_public' => false, 'description' => 'Enable Telegram notifications'],

            // Bakong Global Defaults
            ['key' => 'bakong_environment', 'value' => 'sit', 'group' => 'financial', 'type' => 'string', 'is_public' => false, 'description' => 'Bakong environment (sit or production)'],
            ['key' => 'bakong_api_url', 'value' => 'https://api-bakong.nbc.gov.kh', 'group' => 'financial', 'type' => 'string', 'is_public' => false, 'description' => 'Bakong API URL'],
        ];

        foreach ($settings as $setting) {
            PlatformSetting::updateOrCreate(['key' => $setting['key']], $setting);
        }
    }
}
