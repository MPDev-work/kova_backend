<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Review;
use App\Models\ReviewImage;
use App\Models\Role;
use App\Models\Store;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Models\User;
use App\Services\Cloudinary\CloudinaryService;
use App\Services\Cloudinary\MediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionMediaSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'root_admin'], ['name' => 'Root Admin']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        Role::firstOrCreate(['slug' => 'store_owner'], ['name' => 'Store Owner']);
        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
    }

    private function createSellerWithStore(string $name, string $slug): array
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->roles()->attach(Role::where('slug', 'store_owner')->firstOrFail()->id);

        $store = Store::create([
            'user_id' => $user->id,
            'name' => $name,
            'slug' => $slug,
            'status' => 'approved',
        ]);

        return [$user->fresh(['roles', 'store']), $store];
    }

    public function test_svg_extension_removed_and_svg_uploads_rejected_with_422(): void
    {
        $allowed = explode(',', MediaService::BROWSER_IMAGE_EXTENSIONS);
        $this->assertNotContains('svg', $allowed);

        $customer = User::factory()->create(['status' => 'active']);
        $customer->roles()->attach(Role::where('slug', 'customer')->firstOrFail()->id);
        Sanctum::actingAs($customer);

        $svgContent = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $svgFile = UploadedFile::fake()->createWithContent('payload.svg', $svgContent);

        $this->post('/api/v1/media/upload', [
            'file' => $svgFile,
            'folder' => 'products',
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $this->post('/api/v1/users/avatar', [
            'avatar' => UploadedFile::fake()->createWithContent('avatar.svg', $svgContent),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);
    }

    public function test_cross_store_media_id_hijack_is_blocked_on_product_create_and_update(): void
    {
        $category = Category::create(['name' => 'Apparel', 'slug' => 'apparel']);
        [$sellerA, $storeA] = $this->createSellerWithStore('Store Alpha', 'store-alpha');
        [$sellerB, $storeB] = $this->createSellerWithStore('Store Beta', 'store-beta');

        $victimMedia = Media::create([
            'user_id' => $sellerB->id,
            'store_id' => $storeB->id,
            'file_name' => 'secret-beta.jpg',
            'public_id' => 'kova/products/secret-beta',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/kova/products/secret-beta.jpg',
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 1024,
            'folder' => 'kova/products',
        ]);

        $ownMedia = Media::create([
            'user_id' => $sellerA->id,
            'store_id' => $storeA->id,
            'file_name' => 'own-alpha.jpg',
            'public_id' => 'kova/products/own-alpha',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/kova/products/own-alpha.jpg',
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 1024,
            'folder' => 'kova/products',
        ]);

        Sanctum::actingAs($sellerA);

        // Attempt hijack on product creation
        $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Hijacked Tee',
            'sku' => 'HIJACK-001',
            'category_id' => $category->id,
            'regular_price' => 25.00,
            'stock_quantity' => 5,
            'status' => 'published',
            'images' => [
                [
                    'image_url' => $victimMedia->secure_url,
                    'media_id' => $victimMedia->id,
                    'is_primary' => true,
                ],
            ],
        ])->assertStatus(403);

        $this->assertDatabaseMissing('products', ['sku' => 'HIJACK-001']);
        $this->assertDatabaseMissing('product_images', ['media_id' => $victimMedia->id]);

        // Create legitimate product with own media
        $createRes = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Legit Tee',
            'sku' => 'LEGIT-001',
            'category_id' => $category->id,
            'regular_price' => 25.00,
            'stock_quantity' => 5,
            'status' => 'published',
            'images' => [
                [
                    'image_url' => $ownMedia->secure_url,
                    'media_id' => $ownMedia->id,
                    'is_primary' => true,
                ],
            ],
        ])->assertStatus(201);

        $productId = $createRes->json('data.id');

        // Attempt hijack on product update
        $this->putJson("/api/v1/store-owner/products/{$productId}", [
            'images' => [
                [
                    'image_url' => $victimMedia->secure_url,
                    'media_id' => $victimMedia->id,
                    'is_primary' => true,
                ],
            ],
        ])->assertStatus(403);

        // Original image must remain intact (transaction rolled back)
        $this->assertDatabaseHas('product_images', [
            'product_id' => $productId,
            'media_id' => $ownMedia->id,
        ]);
        $this->assertDatabaseMissing('product_images', [
            'product_id' => $productId,
            'media_id' => $victimMedia->id,
        ]);

        // Non-existent media_id returns 422
        $this->putJson("/api/v1/store-owner/products/{$productId}", [
            'images' => [
                [
                    'image_url' => 'https://res.cloudinary.com/demo/image/upload/nonexistent.jpg',
                    'media_id' => 999999,
                    'is_primary' => true,
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['images.0.media_id']);
    }

    public function test_cross_user_media_deletion_is_blocked_across_media_review_and_ticket_cleanup(): void
    {
        $deletedPublicIds = [];
        $mockCloudinary = $this->createMock(CloudinaryService::class);
        $mockCloudinary->method('delete')
            ->willReturnCallback(function (string $publicId) use (&$deletedPublicIds): bool {
                $deletedPublicIds[] = $publicId;

                return true;
            });
        $this->app->instance(CloudinaryService::class, $mockCloudinary);

        $category = Category::create(['name' => 'Gadgets', 'slug' => 'gadgets']);
        [, $store] = $this->createSellerWithStore('Gadget Shop', 'gadget-shop');
        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Mouse',
            'slug' => 'mouse',
            'sku' => 'MS-01',
            'regular_price' => 15.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $victim = User::factory()->create(['status' => 'active']);
        $victim->roles()->attach(Role::where('slug', 'customer')->firstOrFail()->id);

        $attacker = User::factory()->create(['status' => 'active']);
        $attacker->roles()->attach(Role::where('slug', 'customer')->firstOrFail()->id);

        $victimMedia = Media::create([
            'user_id' => $victim->id,
            'store_id' => null,
            'file_name' => 'victim-photo.jpg',
            'public_id' => 'kova/reviews/victim-photo',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/kova/reviews/victim-photo.jpg',
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 512,
            'folder' => 'kova/reviews',
        ]);

        $attackerMedia = Media::create([
            'user_id' => $attacker->id,
            'store_id' => null,
            'file_name' => 'attacker-photo.jpg',
            'public_id' => 'kova/reviews/attacker-photo',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/kova/reviews/attacker-photo.jpg',
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 512,
            'folder' => 'kova/reviews',
        ]);

        Sanctum::actingAs($attacker);

        // 1. Direct media DELETE blocked with 403
        $this->deleteJson("/api/v1/media/{$victimMedia->id}")->assertStatus(403);
        $this->assertDatabaseHas('media', ['id' => $victimMedia->id, 'deleted_at' => null]);

        // 2. Cleanup endpoint ignores unowned media
        $this->postJson('/api/v1/media/cleanup', [
            'media_ids' => [$victimMedia->id],
            'urls' => [$victimMedia->secure_url],
        ])->assertOk()
            ->assertJsonPath('data.scheduled', 0);

        $this->assertDatabaseHas('media', ['id' => $victimMedia->id, 'deleted_at' => null]);

        // 3. Review destroy only deletes attacker's own media, never victim's media
        $review = Review::create([
            'user_id' => $attacker->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating' => 5,
            'comment' => 'Testing review media isolation.',
            'status' => 'approved',
        ]);
        ReviewImage::create([
            'review_id' => $review->id,
            'media_id' => $victimMedia->id,
            'image_url' => $victimMedia->secure_url,
        ]);
        ReviewImage::create([
            'review_id' => $review->id,
            'media_id' => $attackerMedia->id,
            'image_url' => $attackerMedia->secure_url,
        ]);

        $this->deleteJson("/api/v1/reviews/{$review->id}")->assertOk();

        $this->assertContains('kova/reviews/attacker-photo', $deletedPublicIds);
        $this->assertNotContains('kova/reviews/victim-photo', $deletedPublicIds);
        $this->assertDatabaseHas('media', ['id' => $victimMedia->id, 'deleted_at' => null]);

        // 4. SupportTicket::cleanupAttachments skips foreign user's media
        $ticketMediaOwn = Media::create([
            'user_id' => $attacker->id,
            'store_id' => null,
            'file_name' => 'ticket-own.jpg',
            'public_id' => 'kova/messages/ticket-own',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/kova/messages/ticket-own.jpg',
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 512,
            'folder' => 'kova/messages',
        ]);

        $ticket = SupportTicket::create([
            'user_id' => $attacker->id,
            'store_id' => null,
            'ticket_number' => 'TCK-MEDIA-ISO',
            'subject' => 'Media isolation',
            'message' => 'Ticket body',
            'attachments' => [$victimMedia->secure_url, $ticketMediaOwn->secure_url],
            'status' => 'open',
        ]);

        $deletedPublicIds = [];
        $ticket->attachments = [];
        $ticket->save();
        $ticket->attachments = [$victimMedia->secure_url, $ticketMediaOwn->secure_url];

        // Detach attachments in DB before calling cleanupAttachments so isAssetStillReferenced allows own media cleanup
        SupportTicket::where('id', $ticket->id)->update(['attachments' => json_encode([])]);
        $ticket->cleanupAttachments(app(MediaService::class));

        // Flush afterResponse queued closures
        app()->terminate();

        $this->assertContains('kova/messages/ticket-own', $deletedPublicIds);
        $this->assertNotContains('kova/reviews/victim-photo', $deletedPublicIds);
        $this->assertDatabaseHas('media', ['id' => $victimMedia->id, 'deleted_at' => null]);
    }

    public function test_javascript_urls_are_rejected_with_422_on_product_review_and_media_cleanup(): void
    {
        $category = Category::create(['name' => 'Shoes', 'slug' => 'shoes']);
        [$seller, $store] = $this->createSellerWithStore('Shoe Store', 'shoe-store');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Runner',
            'slug' => 'runner',
            'sku' => 'RUN-01',
            'regular_price' => 50.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        Sanctum::actingAs($seller);

        // Product store rejects javascript: video_url, images.*.image_url, variants.*.image_url
        $this->postJson('/api/v1/store-owner/products', [
            'name' => 'XSS Product',
            'sku' => 'XSS-001',
            'category_id' => $category->id,
            'regular_price' => 30.00,
            'stock_quantity' => 5,
            'status' => 'published',
            'video_url' => 'javascript:alert(document.cookie)',
            'images' => [
                ['image_url' => 'javascript:alert(1)'],
            ],
            'variants' => [
                [
                    'sku' => 'XSS-VAR-1',
                    'name' => 'Red',
                    'price' => 30.00,
                    'stock_quantity' => 2,
                    'image_url' => 'javascript:alert(2)',
                ],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'video_url',
                'images.0.image_url',
                'variants.0.image_url',
            ]);

        // Product update rejects javascript: URLs
        $this->putJson("/api/v1/store-owner/products/{$product->id}", [
            'video_url' => 'javascript:alert(1)',
            'images' => [
                ['image_url' => 'javascript:alert(2)'],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['video_url', 'images.0.image_url']);

        // Media cleanup rejects javascript: URLs
        $this->postJson('/api/v1/media/cleanup', [
            'urls' => ['javascript:alert(1)'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['urls.0']);

        // Review store rejects javascript: image_urls.*
        $customer = User::factory()->create(['status' => 'active']);
        $customer->roles()->attach(Role::where('slug', 'customer')->firstOrFail()->id);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/reviews', [
            'product_id' => $product->id,
            'rating' => 5,
            'comment' => 'Great shoes but testing XSS URL rejection.',
            'image_urls' => ['javascript:alert(1)'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['image_urls.0']);
    }

    public function test_is_asset_still_referenced_protects_review_variant_and_ticket_assets(): void
    {
        $category = Category::create(['name' => 'Books', 'slug' => 'books']);
        [$seller, $store] = $this->createSellerWithStore('Book Store', 'book-store');
        $customer = User::factory()->create(['status' => 'active']);

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Novel',
            'slug' => 'novel',
            'sku' => 'BK-01',
            'regular_price' => 12.00,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        $variantUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/products/variant-cover.jpg';
        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'BK-01-HARD',
            'name' => 'Hardcover',
            'price' => 18.00,
            'stock_quantity' => 5,
            'image_url' => $variantUrl,
        ]);

        $reviewUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/reviews/review-pic.jpg';
        $reviewMedia = Media::create([
            'user_id' => $customer->id,
            'file_name' => 'review-pic.jpg',
            'public_id' => 'kova/reviews/review-pic',
            'secure_url' => $reviewUrl,
            'resource_type' => 'image',
            'file_format' => 'jpg',
            'file_size' => 100,
            'folder' => 'kova/reviews',
        ]);
        $review = Review::create([
            'user_id' => $customer->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating' => 5,
            'comment' => 'Awesome book.',
            'status' => 'approved',
        ]);
        ReviewImage::create([
            'review_id' => $review->id,
            'media_id' => $reviewMedia->id,
            'image_url' => $reviewUrl,
        ]);

        $ticketAttachmentUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/messages/ticket-attach.jpg';
        $msgAttachmentUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/messages/msg-attach.jpg';
        $voiceUrl = 'https://res.cloudinary.com/demo/video/upload/v1/kova/messages/voice-note.mp3';
        $receiptUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/messages/receipt-img.jpg';
        $customMetaUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/messages/custom-nested.jpg';

        $ticket = SupportTicket::create([
            'user_id' => $customer->id,
            'store_id' => $store->id,
            'ticket_number' => 'TCK-REF-001',
            'subject' => 'Order question',
            'message' => 'See attachment',
            'attachments' => [$ticketAttachmentUrl],
            'status' => 'open',
        ]);

        SupportTicketMessage::create([
            'ticket_id' => $ticket->id,
            'user_id' => $customer->id,
            'message' => 'Voice and receipt',
            'attachments' => [$msgAttachmentUrl],
            'metadata' => [
                'voice' => ['url' => $voiceUrl],
                'receipt' => ['image_url' => $receiptUrl],
                'nested' => ['preview' => ['url' => $customMetaUrl]],
            ],
            'is_admin_reply' => false,
        ]);

        $unreferencedUrl = 'https://res.cloudinary.com/demo/image/upload/v1/kova/products/unused.jpg';

        $mediaService = app(MediaService::class);

        $this->assertTrue($mediaService->isAssetStillReferenced($variantUrl));
        $this->assertTrue($mediaService->isAssetStillReferenced($reviewUrl, $reviewMedia->id));
        $this->assertTrue($mediaService->isAssetStillReferenced(null, $reviewMedia->id));
        $this->assertTrue($mediaService->isAssetStillReferenced($ticketAttachmentUrl));
        $this->assertTrue($mediaService->isAssetStillReferenced($msgAttachmentUrl));
        $this->assertTrue($mediaService->isAssetStillReferenced($voiceUrl));
        $this->assertTrue($mediaService->isAssetStillReferenced($receiptUrl));
        $this->assertTrue($mediaService->isAssetStillReferenced($customMetaUrl));
        $this->assertFalse($mediaService->isAssetStillReferenced($unreferencedUrl));
    }

    public function test_per_page_is_clamped_to_1_through_100_on_store_products_and_reviews(): void
    {
        $category = Category::create(['name' => 'Tech', 'slug' => 'tech']);
        [$seller, $store] = $this->createSellerWithStore('Tech Store', 'tech-store');

        $product = Product::create([
            'store_id' => $store->id,
            'category_id' => $category->id,
            'name' => 'Keyboard',
            'slug' => 'keyboard',
            'sku' => 'KB-01',
            'regular_price' => 45.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $this->getJson("/api/v1/reviews/products/{$product->id}?per_page=999")
            ->assertOk()
            ->assertJsonPath('data.reviews.per_page', 100);

        $this->getJson("/api/v1/reviews/products/{$product->id}?per_page=0")
            ->assertOk()
            ->assertJsonPath('data.reviews.per_page', 1);

        Sanctum::actingAs($seller);

        $this->getJson('/api/v1/store-owner/products?per_page=999')
            ->assertOk()
            ->assertJsonPath('data.per_page', 100);

        $this->getJson('/api/v1/store-owner/products?per_page=-10')
            ->assertOk()
            ->assertJsonPath('data.per_page', 1);
    }
}
