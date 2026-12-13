<?php

namespace App\Services\Cart;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CartService
{
    public function getOrCreateCart(?User $user = null, ?string $sessionId = null): Cart
    {
        if ($user) {
            return Cart::firstOrCreate(['user_id' => $user->id]);
        }

        if ($sessionId) {
            return Cart::firstOrCreate(['session_id' => $sessionId]);
        }

        throw ValidationException::withMessages([
            'cart' => ['Either an authenticated user or a session ID is required.'],
        ]);
    }

    public function addItem(
        Cart $cart,
        int $productId,
        int $quantity = 1,
        ?int $variantId = null
    ): CartItem {
        return DB::transaction(function () use ($cart, $productId, $quantity, $variantId): CartItem {
            Cart::whereKey($cart->id)->lockForUpdate()->first();

            $product = Product::with('store')->lockForUpdate()->findOrFail($productId);

            if ($product->status !== 'published' || ! $product->store || ! $product->store->isApproved()) {
                throw ValidationException::withMessages([
                    'product' => ['This product is not currently available for purchase.'],
                ]);
            }

            $variant = null;
            if ($variantId) {
                $variant = ProductVariant::where('product_id', $productId)
                    ->lockForUpdate()
                    ->findOrFail($variantId);

                if (! $variant->is_active) {
                    throw ValidationException::withMessages([
                        'variant_id' => ['Selected option is currently unavailable.'],
                    ]);
                }

                $maxStock = (int) $variant->stock_quantity;
            } else {
                if ($product->variants()->where('is_active', true)->exists()) {
                    throw ValidationException::withMessages([
                        'variant_id' => ['Please select a product option before adding to cart.'],
                    ]);
                }

                $maxStock = (int) $product->stock_quantity;
            }

            if ($maxStock < $quantity) {
                throw ValidationException::withMessages([
                    'stock' => ["Only {$maxStock} item(s) available in stock."],
                ]);
            }

            $matchingQuery = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $productId);
            if ($variantId === null) {
                $matchingQuery->whereNull('product_variant_id');
            } else {
                $matchingQuery->where('product_variant_id', $variantId);
            }

            $matchingItems = $matchingQuery->orderBy('id')->lockForUpdate()->get();
            $existingTotal = (int) $matchingItems->sum('quantity');
            $newQuantity = $existingTotal + $quantity;

            if ($newQuantity > $maxStock) {
                throw ValidationException::withMessages([
                    'stock' => ["Requested total quantity ({$newQuantity}) exceeds available stock ({$maxStock})."],
                ]);
            }

            if ($matchingItems->isNotEmpty()) {
                $cartItem = $matchingItems->first();
                $cartItem->quantity = $newQuantity;
                $cartItem->save();

                if ($matchingItems->count() > 1) {
                    $duplicateIds = $matchingItems->slice(1)->pluck('id')->all();
                    CartItem::whereIn('id', $duplicateIds)->delete();
                }
            } else {
                $cartItem = CartItem::create([
                    'cart_id' => $cart->id,
                    'store_id' => $product->store_id,
                    'product_id' => $productId,
                    'product_variant_id' => $variantId,
                    'quantity' => $quantity,
                ]);
            }

            return $cartItem->load(['product.primaryImage', 'variant', 'store']);
        });
    }

    public function updateItemQuantity(Cart $cart, int $cartItemId, int $quantity): ?CartItem
    {
        return DB::transaction(function () use ($cart, $cartItemId, $quantity): ?CartItem {
            Cart::whereKey($cart->id)->lockForUpdate()->first();

            $item = CartItem::where('cart_id', $cart->id)->lockForUpdate()->findOrFail($cartItemId);

            if ($quantity <= 0) {
                $item->delete();

                return null;
            }

            $product = $item->product;
            $maxStock = $item->variant ? (int) $item->variant->stock_quantity : (int) $product->stock_quantity;

            $siblingQuery = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $item->product_id)
                ->where('id', '!=', $item->id);
            if ($item->product_variant_id === null) {
                $siblingQuery->whereNull('product_variant_id');
            } else {
                $siblingQuery->where('product_variant_id', $item->product_variant_id);
            }
            $otherRowsQty = (int) $siblingQuery->sum('quantity');

            if ($quantity + $otherRowsQty > $maxStock) {
                throw ValidationException::withMessages([
                    'quantity' => ["Cannot exceed available stock of {$maxStock}."],
                ]);
            }

            $item->quantity = $quantity;
            $item->save();

            return $item->load(['product.primaryImage', 'variant', 'store']);
        });
    }

    public function removeItem(Cart $cart, int $cartItemId): bool
    {
        return (bool) CartItem::where('cart_id', $cart->id)->where('id', $cartItemId)->delete();
    }

    public function removeItems(Cart $cart, array $cartItemIds): int
    {
        $ids = array_values(array_unique(array_map('intval', $cartItemIds)));
        if (empty($ids)) {
            return 0;
        }

        return CartItem::where('cart_id', $cart->id)->whereIn('id', $ids)->delete();
    }

    public function clearCart(Cart $cart): bool
    {
        return (bool) CartItem::where('cart_id', $cart->id)->delete();
    }

    public function getCartSummary(Cart $cart): array
    {
        $items = CartItem::where('cart_id', $cart->id)
            ->with(['product.primaryImage', 'product.category', 'product.activeVariants', 'variant', 'store'])
            ->get();

        $storesGrouped = [];
        $totalAmount = 0.0;
        $totalItems = 0;

        foreach ($items as $item) {
            if (! $item->product || ! $item->store) {
                continue;
            }

            $storeId = $item->store_id;
            if (! isset($storesGrouped[$storeId])) {
                $storesGrouped[$storeId] = [
                    'store' => [
                        'id' => $item->store->id,
                        'name' => $item->store->name,
                        'slug' => $item->store->slug,
                        'logo' => $item->store->logo,
                    ],
                    'items' => [],
                    'store_subtotal' => 0.0,
                    'all_free_shipping' => true,
                ];
            }

            $unitPrice = $item->variant ? (float) $item->variant->price : (float) $item->product->effective_price;
            $lineSubtotal = round($unitPrice * $item->quantity, 2);
            $itemFreeShipping = (bool) $item->product->free_shipping;
            if (! $itemFreeShipping) {
                $storesGrouped[$storeId]['all_free_shipping'] = false;
            }

            $stockAvailable = $item->variant ? (int) $item->variant->stock_quantity : (int) $item->product->stock_quantity;
            $missingRequiredVariant = $item->product_variant_id === null && $item->product->activeVariants->isNotEmpty();
            $inactiveVariant = $item->variant !== null && ! $item->variant->is_active;
            $isOutOfStock = $stockAvailable <= 0
                || $item->product->status !== 'published'
                || ! $item->store->isApproved()
                || $missingRequiredVariant
                || $inactiveVariant;

            $storesGrouped[$storeId]['items'][] = [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product->name,
                'product_slug' => $item->product->slug,
                'product_image' => $item->variant?->image_url ?: $item->product->primaryImage?->image_url,
                'category_slug' => $item->product->category?->slug,
                'category_name' => $item->product->category?->name,
                'variant_id' => $item->product_variant_id,
                'variant_name' => $item->variant?->name,
                'variant_sku' => $item->variant?->sku,
                'variant_attributes' => $item->variant?->attributes,
                'unit_price' => $unitPrice,
                'quantity' => $item->quantity,
                'subtotal' => $lineSubtotal,
                'stock_available' => $stockAvailable,
                'is_out_of_stock' => $isOutOfStock,
                'free_shipping' => $itemFreeShipping,
            ];

            $storesGrouped[$storeId]['store_subtotal'] += $lineSubtotal;
            $totalAmount += $lineSubtotal;
            $totalItems += $item->quantity;
        }

        return [
            'cart_id' => $cart->id,
            'total_items' => $totalItems,
            'total_amount' => round($totalAmount, 2),
            'stores' => array_values($storesGrouped),
        ];
    }

    public function syncGuestCartToUser(string $sessionId, User $user): Cart
    {
        $guestCart = Cart::where('session_id', $sessionId)->first();
        $userCart = Cart::firstOrCreate(['user_id' => $user->id]);

        if ($guestCart) {
            $guestItems = CartItem::where('cart_id', $guestCart->id)->with(['product', 'variant'])->get();
            $existingByKey = CartItem::where('cart_id', $userCart->id)
                ->get()
                ->keyBy(static fn (CartItem $item) => $item->product_id.':'.($item->product_variant_id ?? 'none'));

            foreach ($guestItems as $guestItem) {
                if (! $guestItem->product) {
                    $guestItem->delete();

                    continue;
                }

                $maxStock = $guestItem->variant ? $guestItem->variant->stock_quantity : $guestItem->product->stock_quantity;
                $key = $guestItem->product_id.':'.($guestItem->product_variant_id ?? 'none');
                $existing = $existingByKey->get($key);

                if ($maxStock <= 0) {
                    if (! $existing) {
                        $guestItem->cart_id = $userCart->id;
                        $guestItem->save();
                        $existingByKey->put($key, $guestItem);
                    }

                    continue;
                }

                if ($existing) {
                    $existing->quantity = min($existing->quantity + $guestItem->quantity, $maxStock);
                    $existing->save();
                } else {
                    $guestItem->cart_id = $userCart->id;
                    $guestItem->quantity = min($guestItem->quantity, $maxStock);
                    $guestItem->save();
                    $existingByKey->put($key, $guestItem);
                }
            }

            $guestCart->delete();
        }

        return $userCart;
    }
}
