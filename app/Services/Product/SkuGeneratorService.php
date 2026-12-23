<?php

namespace App\Services\Product;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use Illuminate\Support\Str;

class SkuGeneratorService
{
    private const COLOR_CODES = [
        'black' => 'BLK',
        'white' => 'WHT',
        'blue' => 'BLU',
        'red' => 'RED',
        'green' => 'GRN',
        'silver' => 'SLV',
        'gray' => 'GRY',
        'grey' => 'GRY',
        'gold' => 'GLD',
        'pink' => 'PNK',
        'purple' => 'PRP',
        'orange' => 'ORG',
        'brown' => 'BRN',
        'beige' => 'BGE',
        'navy' => 'NVY',
        'yellow' => 'YLW',
        'titanium' => 'TIT',
    ];

    public function generateProductSku(string $productName, int $storeId, ?string $storeSlug = null): string
    {
        $rawPrefix = trim((string) ($storeSlug ?? ''));
        if ($rawPrefix === '') {
            $rawPrefix = trim((string) (Store::withTrashed()->whereKey($storeId)->value('slug') ?? ''));
        }
        $sanitized = (string) preg_replace('/[^A-Za-z0-9\-]/', '', Str::ascii($rawPrefix));
        $prefix = Str::limit($sanitized, 80, '');
        if ($prefix === '') {
            $prefix = (string) $storeId;
        }

        $order = Product::withTrashed()->where('store_id', $storeId)->count() + 1;

        do {
            $padded = str_pad((string) $order, 3, '0', STR_PAD_LEFT);
            $candidate = "{$prefix}-PD-{$padded}";
            $order++;
        } while (Product::withTrashed()->where('sku', $candidate)->exists());

        return $candidate;
    }

    /**
     * @param  array<string, string>  $attributes
     * @param  array<int, string>  $reserved
     */
    public function generateVariantSku(
        string $productSku,
        string $variantName,
        array $attributes = [],
        array &$reserved = []
    ): string {
        $rawParts = ! empty($attributes)
            ? array_values($attributes)
            : (preg_split('/[\s\/\-|]+/', $variantName, -1, PREG_SPLIT_NO_EMPTY) ?: [$variantName]);

        $codes = [];
        foreach ($rawParts as $part) {
            $trimmed = trim((string) $part);
            if ($trimmed === '') {
                continue;
            }
            $lower = strtolower(Str::ascii($trimmed));
            if (isset(self::COLOR_CODES[$lower])) {
                $codes[] = self::COLOR_CODES[$lower];

                continue;
            }

            $alnum = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($trimmed)));
            if ($alnum !== '') {
                $codes[] = substr($alnum, 0, 5);
            }
        }

        if (empty($codes)) {
            $codes[] = strtoupper(Str::random(4));
        }

        $baseProduct = (string) preg_replace('/[^A-Za-z0-9\-]/', '', Str::ascii($productSku));
        if ($baseProduct === '') {
            $baseProduct = 'PRD';
        }

        $base = Str::limit($baseProduct, 50, '').'-'.implode('-', $codes);
        $base = Str::limit($base, 90, '');

        $candidate = $base;
        $counter = 2;
        while (
            in_array($candidate, $reserved, true)
            || ProductVariant::withTrashed()->where('sku', $candidate)->exists()
        ) {
            if ($counter <= 10) {
                $candidate = Str::limit($base, 86, '').'-'.$counter;
            } else {
                $candidate = Str::limit($base, 85, '').'-'.strtoupper(Str::random(3));
            }
            $counter++;
        }

        $reserved[] = $candidate;

        return $candidate;
    }
}
