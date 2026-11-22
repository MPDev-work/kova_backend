<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $existingSlugs = DB::table('categories')
            ->pluck('slug')
            ->map(fn ($s) => strtolower((string) $s))
            ->all();
        $existingNames = DB::table('categories')
            ->pluck('name')
            ->map(fn ($n) => strtolower(trim((string) $n)))
            ->all();

        $nextOrder = ((int) DB::table('categories')->max('order')) + 1;

        $defaults = [
            [
                'name' => 'Fashion & Apparel',
                'slug' => 'fashion-apparel',
                'description' => 'Clothing, outerwear, everyday wear, and seasonal fashion.',
            ],
            [
                'name' => 'Phones & Accessories',
                'slug' => 'phones-accessories',
                'description' => 'Smartphones, cases, chargers, audio, and mobile accessories.',
            ],
            [
                'name' => 'Computers & Laptops',
                'slug' => 'computers-laptops',
                'description' => 'Laptops, desktops, monitors, keyboards, and office tech.',
            ],
            [
                'name' => 'Home & Living',
                'slug' => 'home-living',
                'description' => 'Furniture, kitchenware, lighting, and home essentials.',
            ],
            [
                'name' => 'Bags & Shoes',
                'slug' => 'bags-shoes',
                'description' => 'Sneakers, footwear, backpacks, handbags, and luggage.',
            ],
            [
                'name' => 'Sports & Outdoors',
                'slug' => 'sports-outdoors',
                'description' => 'Fitness equipment, activewear, cycling, and outdoor gear.',
            ],
            [
                'name' => 'Health & Wellness',
                'slug' => 'health-wellness',
                'description' => 'Personal care, supplements, and wellness essentials.',
            ],
            [
                'name' => 'Food & Beverages',
                'slug' => 'food-beverages',
                'description' => 'Snacks, coffee, tea, and local Cambodian specialties.',
            ],
            [
                'name' => 'Toys & Kids',
                'slug' => 'toys-kids',
                'description' => 'Baby essentials, educational toys, and kids apparel.',
            ],
            [
                'name' => 'Automotive & Motorbike',
                'slug' => 'automotive-motorbike',
                'description' => 'Helmets, riding gear, and vehicle accessories.',
            ],
        ];

        foreach ($defaults as $item) {
            $nameLower = strtolower($item['name']);
            $slug = Str::slug($item['slug']);
            if (in_array($nameLower, $existingNames, true) || in_array($slug, $existingSlugs, true)) {
                continue;
            }

            DB::table('categories')->insert([
                'store_id' => null,
                'parent_id' => null,
                'name' => $item['name'],
                'slug' => $slug,
                'description' => $item['description'],
                'image' => null,
                'order' => $nextOrder++,
                'is_active' => true,
                'commission_rate' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $existingSlugs[] = $slug;
            $existingNames[] = $nameLower;
        }
    }

    public function down(): void
    {
        // Keep seeded categories intact on rollback
    }
};
