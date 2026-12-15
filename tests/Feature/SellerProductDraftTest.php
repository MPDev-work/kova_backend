<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SellerProductDraftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function createSellerWithApprovedStore(): array
    {
        $seller = User::factory()->create();
        $sellerRole = Role::where('slug', 'store_owner')->firstOrFail();
        $seller->roles()->attach($sellerRole->id);
        $seller->refresh();

        $store = Store::create([
            'user_id' => $seller->id,
            'name' => 'Kova Draft Shop',
            'slug' => 'kova-draft-shop',
            'status' => 'approved',
        ]);

        return [$seller, $store];
    }

    public function test_seller_can_save_incomplete_standard_product_as_draft(): void
    {
        [$seller] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $response = $this->postJson('/api/v1/store-owner/products', [
            'name' => '',
            'status' => 'draft',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.name', 'Untitled Draft')
            ->assertJsonPath('data.stock_quantity', 0);

        $this->assertEqualsWithDelta(0.0, (float) $response->json('data.regular_price'), 0.001);
    }

    public function test_seller_can_save_draft_with_incomplete_variants(): void
    {
        [$seller] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $response = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Draft Jacket',
            'status' => 'draft',
            'attributes' => [
                ['name' => 'Size', 'values' => ['S', 'M']],
            ],
            'variants' => [
                [
                    'name' => '',
                    'price' => null,
                    'stock_quantity' => null,
                    'attributes' => ['Size' => 'S'],
                    'is_active' => false,
                ],
                [
                    'name' => 'M',
                    'price' => 0,
                    'stock_quantity' => 5,
                    'attributes' => ['Size' => 'M'],
                    'is_active' => true,
                ],
            ],
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonCount(2, 'data.variants');
    }

    public function test_published_product_still_requires_title_and_positive_price(): void
    {
        [$seller] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $missingBoth = $this->postJson('/api/v1/store-owner/products', [
            'name' => '',
            'status' => 'published',
        ]);

        $missingBoth->assertStatus(422)
            ->assertJsonValidationErrors(['name']);

        $missingPrice = $this->postJson('/api/v1/store-owner/products', [
            'name' => 'Complete Title',
            'status' => 'published',
            'stock_quantity' => 10,
        ]);

        $missingPrice->assertStatus(422)
            ->assertJsonValidationErrors(['regular_price']);
    }

    public function test_draft_can_be_updated_incomplete_then_requires_fields_when_publishing(): void
    {
        [$seller] = $this->createSellerWithApprovedStore();
        Sanctum::actingAs($seller);

        $createRes = $this->postJson('/api/v1/store-owner/products', [
            'name' => '',
            'status' => 'draft',
        ])->assertStatus(201);

        $productId = (int) $createRes->json('data.id');

        // Updating while keeping status=draft with missing inputs succeeds
        $this->putJson("/api/v1/store-owner/products/{$productId}", [
            'name' => '',
            'regular_price' => null,
            'stock_quantity' => null,
            'status' => 'draft',
            'description' => 'Work in progress notes',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.name', 'Untitled Draft');

        // Trying to publish while still missing price fails validation
        $this->putJson("/api/v1/store-owner/products/{$productId}", [
            'name' => 'Finished Sneaker',
            'status' => 'published',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['regular_price']);

        // Filling in required fields and publishing succeeds
        $this->putJson("/api/v1/store-owner/products/{$productId}", [
            'name' => 'Finished Sneaker',
            'regular_price' => 49.50,
            'stock_quantity' => 12,
            'status' => 'published',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.name', 'Finished Sneaker')
            ->assertJsonPath('data.stock_quantity', 12);
    }
}
