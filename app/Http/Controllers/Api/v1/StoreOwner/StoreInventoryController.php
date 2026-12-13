<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StoreInventoryController extends Controller
{
    public function movements(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $movements = InventoryMovement::where('store_id', $store->id)
            ->with(['product:id,name,sku', 'variant:id,name,sku'])
            ->latest()
            ->paginate($perPage);

        return $this->successResponse($movements);
    }

    public function adjustStock(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'quantity_change' => ['required', 'integer', 'not_in:0'],
            'type' => ['required', 'string', 'in:restock,adjustment'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $store = $request->user()->store;
        $product = Product::where('store_id', $store->id)->findOrFail($validated['product_id']);

        $movement = DB::transaction(function () use ($store, $product, $validated) {
            $lockedProduct = Product::where('store_id', $store->id)->lockForUpdate()->findOrFail($product->id);
            $variant = null;

            $hasActiveVariants = $lockedProduct->variants()->where('is_active', true)->exists();
            if ($hasActiveVariants && empty($validated['variant_id'])) {
                throw ValidationException::withMessages([
                    'variant_id' => ['Please select a product variant to adjust stock.'],
                ]);
            }

            if (! empty($validated['variant_id'])) {
                $variant = ProductVariant::where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->findOrFail($validated['variant_id']);

                $newVariantStock = $variant->stock_quantity + $validated['quantity_change'];
                if ($newVariantStock < 0) {
                    throw ValidationException::withMessages([
                        'quantity_change' => ["Adjustment would result in negative variant stock ({$newVariantStock})."],
                    ]);
                }

                $variant->stock_quantity = $newVariantStock;
                $variant->save();

                $lockedProduct->stock_quantity = (int) $lockedProduct->variants()
                    ->where('is_active', true)
                    ->sum('stock_quantity');
                $lockedProduct->save();
            } else {
                $newProductStock = $lockedProduct->stock_quantity + $validated['quantity_change'];
                if ($newProductStock < 0) {
                    throw ValidationException::withMessages([
                        'quantity_change' => ["Adjustment would result in negative product stock ({$newProductStock})."],
                    ]);
                }

                $lockedProduct->stock_quantity = $newProductStock;
                $lockedProduct->save();
            }

            $product->refresh();

            return [
                'movement' => InventoryMovement::create([
                    'store_id' => $store->id,
                    'product_id' => $lockedProduct->id,
                    'product_variant_id' => $variant?->id,
                    'quantity_change' => $validated['quantity_change'],
                    'type' => $validated['type'],
                    'notes' => $validated['notes'] ?? 'Manual stock adjustment',
                ]),
                'variant_stock' => $variant?->stock_quantity,
            ];
        });

        return $this->successResponse([
            'movement' => $movement['movement'],
            'current_stock' => $product->stock_quantity,
            'variant_stock' => $movement['variant_stock'],
        ], 'Inventory adjusted successfully.');
    }
}
