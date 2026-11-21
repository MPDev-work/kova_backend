<?php

namespace Tests\Unit;

use App\Models\ShippingMethod;
use App\Models\ShippingRate;
use App\Models\Store;
use App\Models\User;
use App\Services\Notification\TelegramNotificationService;
use App\Services\Shipping\ShippingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ServicesUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_shipping_service_calculates_fixed_weight_free_threshold_and_province_rates(): void
    {
        $owner = User::factory()->create();
        $store = Store::create([
            'user_id' => $owner->id,
            'name' => 'Shipping Test Store',
            'slug' => 'shipping-test-store',
            'status' => 'approved',
        ]);

        $service = app(ShippingService::class);

        // 1. Free calculation_type always yields $0 even if base_cost > 0
        $freeMethod = ShippingMethod::create([
            'store_id' => $store->id,
            'name' => 'Always Free',
            'calculation_type' => 'free',
            'base_cost' => 10.00,
            'is_active' => true,
        ]);
        $resFree = $service->calculateStoreShipping($store, $freeMethod->id, 'Phnom Penh', 20.00, 3.0);
        $this->assertEquals(0.00, $resFree['shipping_fee']);

        // 2. Weight-based with province override & free threshold
        $weightMethod = ShippingMethod::create([
            'store_id' => $store->id,
            'name' => 'Weight Express',
            'calculation_type' => 'weight_based',
            'base_cost' => 2.50,
            'cost_per_kg' => 1.50,
            'free_shipping_threshold' => 100.00,
            'is_active' => true,
        ]);
        ShippingRate::create([
            'shipping_method_id' => $weightMethod->id,
            'province' => 'Kampot',
            'rate' => 4.00,
            'is_active' => true,
        ]);

        // Default province: 2.50 + (2kg * 1.50) = 5.50
        $resPP = $service->calculateStoreShipping($store, $weightMethod->id, 'Phnom Penh', 50.00, 2.0);
        $this->assertEquals(5.50, $resPP['shipping_fee']);

        // Region override (Kampot): 4.00 + (2kg * 1.50) = 7.00
        $resKampot = $service->calculateStoreShipping($store, $weightMethod->id, 'Kampot', 50.00, 2.0);
        $this->assertEquals(7.00, $resKampot['shipping_fee']);

        // Free shipping threshold (>= $100)
        $resThreshold = $service->calculateStoreShipping($store, $weightMethod->id, 'Kampot', 120.00, 2.0);
        $this->assertEquals(0.00, $resThreshold['shipping_fee']);
    }

    public function test_telegram_notification_service_handles_http_errors_gracefully(): void
    {
        Http::fake([
            'https://api.telegram.org/*' => Http::response(['ok' => false], 500),
        ]);

        $service = app(TelegramNotificationService::class);
        $this->assertFalse($service->sendMessage('12345', 'Test', 'fake-token'));
        $this->assertFalse($service->sendMessage('', 'Test', 'fake-token'));
    }
}
