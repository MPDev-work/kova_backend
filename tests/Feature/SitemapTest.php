<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_xml_includes_public_routes_approved_stores_and_published_products(): void
    {
        $owner = User::factory()->create();
        $approvedStore = Store::create([
            'user_id' => $owner->id,
            'name' => 'Weyoung Store',
            'slug' => 'weyoung-store',
            'status' => 'approved',
        ]);

        $pendingOwner = User::factory()->create();
        $pendingStore = Store::create([
            'user_id' => $pendingOwner->id,
            'name' => 'Hidden Pending Store',
            'slug' => 'hidden-pending-store',
            'status' => 'pending',
        ]);

        $category = Category::create([
            'name' => 'Skincare',
            'slug' => 'skincare',
            'is_active' => true,
        ]);

        Product::create([
            'store_id' => $approvedStore->id,
            'category_id' => $category->id,
            'name' => 'Sunscreen SPF 50',
            'slug' => 'sunscreen-spf-50',
            'sku' => 'SKU-SUN-50',
            'regular_price' => 12.99,
            'stock_quantity' => 10,
            'status' => 'published',
        ]);

        Product::create([
            'store_id' => $approvedStore->id,
            'category_id' => $category->id,
            'name' => 'Draft Product',
            'slug' => 'draft-product-hidden',
            'sku' => 'SKU-DRAFT-1',
            'regular_price' => 10.00,
            'stock_quantity' => 5,
            'status' => 'draft',
        ]);

        Product::create([
            'store_id' => $pendingStore->id,
            'category_id' => $category->id,
            'name' => 'Pending Store Product',
            'slug' => 'pending-store-product',
            'sku' => 'SKU-PEND-1',
            'regular_price' => 15.00,
            'stock_quantity' => 5,
            'status' => 'published',
        ]);

        $response = $this->get('/sitemap.xml');

        $response->assertStatus(200);
        $this->assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));

        $xml = $response->getContent();
        $this->assertStringContainsString('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">', $xml);
        $this->assertStringContainsString('/products</loc>', $xml);
        $this->assertStringContainsString('/store/weyoung-store</loc>', $xml);
        $this->assertStringContainsString('/product/sunscreen-spf-50</loc>', $xml);
        $this->assertStringNotContainsString('hidden-pending-store', $xml);
        $this->assertStringNotContainsString('draft-product-hidden', $xml);
        $this->assertStringNotContainsString('pending-store-product', $xml);

        $this->get('/api/v1/sitemap.xml')->assertStatus(200);
    }
}
