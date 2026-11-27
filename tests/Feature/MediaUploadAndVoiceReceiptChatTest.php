<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Services\Cloudinary\CloudinaryService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class MediaUploadAndVoiceReceiptChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_files_over_20mb_are_rejected_and_browser_images_and_audio_are_accepted(): void
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::where('slug', 'customer')->first()->id);
        Sanctum::actingAs($user);

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('upload')
            ->andReturnUsing(function ($file, string $folder, array $options = []) {
                $ext = strtolower($file instanceof UploadedFile ? $file->getClientOriginalExtension() : 'jpg');
                $isAudio = in_array($ext, ['webm', 'ogg', 'mp3', 'wav', 'm4a'], true);

                return [
                    'public_id' => $folder.'/mock-'.uniqid(),
                    'secure_url' => 'https://res.cloudinary.com/demo/'.($isAudio ? 'video' : 'image').'/upload/mock.'.$ext,
                    'resource_type' => $isAudio ? 'video' : 'image',
                    'format' => $ext,
                    'bytes' => $file instanceof UploadedFile ? $file->getSize() : 1024,
                    'original_filename' => $file instanceof UploadedFile ? $file->getClientOriginalName() : 'file.'.$ext,
                ];
            });
        $this->app->instance(CloudinaryService::class, $mock);

        // > 20MB (20481 KB) should be rejected with 422
        $tooBig = UploadedFile::fake()->create('huge.jpg', 20481, 'image/jpeg');
        $this->postJson('/api/v1/media/upload', [
            'file' => $tooBig,
            'folder' => 'messages',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        // Avatar > 20MB rejected
        $this->postJson('/api/v1/users/avatar', [
            'avatar' => UploadedFile::fake()->create('huge-avatar.png', 20481, 'image/png'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        // WebP / AVIF / GIF browser image uploads accepted
        foreach ([['photo.webp', 'image/webp'], ['photo.avif', 'image/avif'], ['anim.gif', 'image/gif']] as [$name, $mime]) {
            $this->postJson('/api/v1/media/upload', [
                'file' => UploadedFile::fake()->create($name, 200, $mime),
                'folder' => 'messages',
            ])->assertStatus(201)
                ->assertJsonPath('success', true);
        }

        // Chat voice audio uploads accepted in messages folder (Chrome webm, Firefox ogg, Safari mp4)
        foreach ([
            ['voice-note.webm', 'audio/webm'],
            ['voice-note.ogg', 'audio/ogg'],
            ['voice-note.m4a', 'audio/mp4'],
        ] as [$name, $mime]) {
            $this->postJson('/api/v1/media/upload', [
                'file' => UploadedFile::fake()->create($name, 150, $mime),
                'folder' => 'messages',
            ])->assertStatus(201)
                ->assertJsonPath('data.resource_type', 'video');
        }
    }

    public function test_preset_transformations_for_avatar_logo_banner_and_standard_720p(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        Store::create([
            'user_id' => $owner->id,
            'name' => 'Preset Test Store',
            'slug' => 'preset-test-store',
            'status' => 'approved',
        ]);
        Sanctum::actingAs($owner);

        $capturedCalls = [];
        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('upload')
            ->andReturnUsing(function ($file, string $folder, array $options = []) use (&$capturedCalls) {
                $capturedCalls[] = ['folder' => $folder, 'options' => $options];

                return [
                    'public_id' => $folder.'/mock-'.count($capturedCalls),
                    'secure_url' => 'https://res.cloudinary.com/demo/image/upload/mock-'.count($capturedCalls).'.jpg',
                    'resource_type' => 'image',
                    'format' => 'jpg',
                    'bytes' => 5000,
                    'original_filename' => 'test.jpg',
                ];
            });
        $this->app->instance(CloudinaryService::class, $mock);

        // Avatar -> 256x256 limit
        $this->postJson('/api/v1/users/avatar', [
            'avatar' => UploadedFile::fake()->create('avatar.jpg', 100, 'image/jpeg'),
        ])->assertStatus(200);

        // Branding logo -> 256x256 limit, banner -> full resolution (no transformation)
        $this->postJson('/api/v1/store-owner/branding', [
            'logo' => UploadedFile::fake()->create('logo.png', 100, 'image/png'),
            'banner' => UploadedFile::fake()->create('banner.jpg', 100, 'image/jpeg'),
        ])->assertStatus(200);

        // Standard product image -> 720p limit
        $this->postJson('/api/v1/media/upload', [
            'file' => UploadedFile::fake()->create('product.jpg', 100, 'image/jpeg'),
            'folder' => 'products',
        ])->assertStatus(201);

        $this->assertCount(4, $capturedCalls);

        // 0: avatar -> 256x256 limit
        $this->assertSame(256, $capturedCalls[0]['options']['transformation'][0]['width'] ?? null);
        $this->assertSame(256, $capturedCalls[0]['options']['transformation'][0]['height'] ?? null);
        $this->assertSame('limit', $capturedCalls[0]['options']['transformation'][0]['crop'] ?? null);

        // 1: logo -> 256x256 limit
        $this->assertSame(256, $capturedCalls[1]['options']['transformation'][0]['width'] ?? null);
        $this->assertSame(256, $capturedCalls[1]['options']['transformation'][0]['height'] ?? null);
        $this->assertSame('limit', $capturedCalls[1]['options']['transformation'][0]['crop'] ?? null);

        // 2: banner -> full resolution (no downscale transformation)
        $this->assertArrayNotHasKey('transformation', $capturedCalls[2]['options']);

        // 3: standard -> 1280x720 limit
        $this->assertSame(1280, $capturedCalls[3]['options']['transformation'][0]['width'] ?? null);
        $this->assertSame(720, $capturedCalls[3]['options']['transformation'][0]['height'] ?? null);
        $this->assertSame('limit', $capturedCalls[3]['options']['transformation'][0]['crop'] ?? null);
    }

    public function test_seller_can_start_conversation_for_order_and_send_receipt_and_voice(): void
    {
        $seller = User::factory()->create(['name' => 'Seller One']);
        $seller->roles()->attach(Role::where('slug', 'store_owner')->first()->id);
        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Kova Flagship',
            'slug' => 'kova-flagship',
            'status' => 'approved',
        ]);

        $customer = User::factory()->create(['name' => 'Customer One']);
        $customer->roles()->attach(Role::where('slug', 'customer')->first()->id);

        $parentOrder = Order::create([
            'user_id' => $customer->id,
            'customer_name' => 'Customer One',
            'customer_email' => $customer->email,
            'customer_phone' => '012345678',
            'order_number' => 'KOVA-TEST-1001',
            'subtotal_amount' => 25.00,
            'shipping_amount' => 2.00,
            'discount_amount' => 0,
            'total_amount' => 27.00,
            'status' => 'processing',
            'payment_method' => 'bakong_khqr',
            'payment_status' => 'paid',
            'shipping_address' => ['full_name' => 'Customer One', 'phone' => '012345678'],
        ]);

        $childOrder = Order::create([
            'user_id' => $customer->id,
            'customer_name' => 'Customer One',
            'customer_email' => $customer->email,
            'customer_phone' => '012345678',
            'store_id' => $store->id,
            'parent_id' => $parentOrder->id,
            'order_number' => 'KOVA-TEST-1001-S1',
            'subtotal_amount' => 25.00,
            'shipping_amount' => 2.00,
            'discount_amount' => 0,
            'total_amount' => 27.00,
            'status' => 'processing',
            'payment_method' => 'bakong_khqr',
            'payment_status' => 'paid',
            'shipping_address' => ['full_name' => 'Customer One', 'phone' => '012345678'],
        ]);

        Sanctum::actingAs($seller);

        // Start conversation from child order
        $startRes = $this->postJson('/api/v1/store-owner/tickets/start', [
            'order_id' => $childOrder->id,
        ])->assertStatus(200)
            ->assertJsonPath('success', true);

        $ticketId = $startRes->json('data.id');
        $this->assertNotNull($ticketId);

        // Reply with voice metadata
        $this->postJson("/api/v1/store-owner/tickets/{$ticketId}/reply", [
            'message' => '',
            'metadata' => [
                'voice' => [
                    'url' => 'https://res.cloudinary.com/demo/video/upload/voice-note.webm',
                    'duration_seconds' => 12,
                    'mime_type' => 'audio/webm',
                ],
            ],
        ])->assertStatus(201)
            ->assertJsonPath('data.message.metadata.voice.duration_seconds', 12);

        // Customer notification preview says "Sent a voice message"
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $customer->id,
            'body' => 'Sent a voice message',
        ]);
    }
}
