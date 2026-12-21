<?php

namespace App\Services\Order;

use App\Models\BakongTransaction;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CheckoutSession;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionUsage;
use App\Models\Store;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Notification\TelegramNotificationService;
use App\Services\Shipping\ShippingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(
        protected ShippingService $shippingService,
        protected BakongKhqrService $khqrService,
        protected TelegramNotificationService $telegramNotificationService
    ) {}

    protected function resolveCheckoutItems(
        User $user,
        ?array $cartItemIds = null,
        ?array $buyNowItem = null,
        bool $lockCart = false
    ): array {
        if ($buyNowItem !== null) {
            $product = Product::findOrFail((int) $buyNowItem['product_id']);
            $item = (object) [
                'id' => null,
                'store_id' => $product->store_id,
                'product_id' => $product->id,
                'product_variant_id' => ! empty($buyNowItem['variant_id']) ? (int) $buyNowItem['variant_id'] : null,
                'quantity' => max(1, (int) $buyNowItem['quantity']),
            ];

            return [
                'items' => collect([$item]),
                'is_buy_now' => true,
                'cart' => null,
                'cart_item_ids' => [],
            ];
        }

        $cartQuery = Cart::where('user_id', $user->id);
        if ($lockCart) {
            $cartQuery->lockForUpdate();
        }
        $cart = $cartQuery->first();

        if (! $cart) {
            throw ValidationException::withMessages([
                'cart' => ['Shopping cart is empty.'],
            ]);
        }

        $itemsQuery = CartItem::where('cart_id', $cart->id)
            ->with(['product', 'variant', 'store.bakongAccount']);

        if (! empty($cartItemIds)) {
            $itemsQuery->whereIn('id', $cartItemIds);
        }

        $cartItems = $itemsQuery->get();

        if ($cartItems->isEmpty()) {
            throw ValidationException::withMessages([
                'cart' => [! empty($cartItemIds) ? 'Selected cart items were not found.' : 'Shopping cart is empty.'],
            ]);
        }

        return [
            'items' => $cartItems,
            'is_buy_now' => false,
            'cart' => $cart,
            'cart_item_ids' => $cartItems->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    public function checkout(
        User $user,
        array $shippingAddressData,
        array $billingAddressData,
        string $paymentMethod = 'bakong_khqr',
        ?string $couponCode = null,
        ?string $notes = null,
        array $shippingMethodPreferences = [],
        ?array $cartItemIds = null,
        ?array $buyNowItem = null,
        ?int $defaultShippingMethodId = null
    ): Order {
        $promotion = null;
        if (! empty($couponCode)) {
            $normalizedCode = strtoupper(trim($couponCode));
            $promotion = Promotion::where('code', $normalizedCode)->first();
            if (! $promotion || ! $promotion->isValid()) {
                throw ValidationException::withMessages([
                    'coupon' => ['Coupon code is invalid or has expired.'],
                ]);
            }

            if ($promotion->per_customer_limit !== null) {
                $userUsageCount = PromotionUsage::where('promotion_id', $promotion->id)
                    ->where('user_id', $user->id)
                    ->count();

                if ($userUsageCount >= $promotion->per_customer_limit) {
                    throw ValidationException::withMessages([
                        'coupon' => ['You have already reached the usage limit for this promotion code.'],
                    ]);
                }
            }
        }

        $province = $shippingAddressData['province'] ?? 'Phnom Penh';

        return DB::transaction(function () use (
            $user,
            $shippingAddressData,
            $billingAddressData,
            $paymentMethod,
            $notes,
            $shippingMethodPreferences,
            $defaultShippingMethodId,
            $province,
            $promotion,
            $cartItemIds,
            $buyNowItem
        ) {
            $resolved = $this->resolveCheckoutItems($user, $cartItemIds, $buyNowItem, true);
            $cartItems = $resolved['items'];
            $isBuyNow = $resolved['is_buy_now'];
            $cart = $resolved['cart'];
            $checkedOutCartItemIds = $resolved['cart_item_ids'];
            $reserved = $this->getActiveReservedQuantities();

            $storeGroups = $cartItems->groupBy('store_id');
            $parentOrderNumber = 'ORD-'.date('Ymd').'-'.strtoupper(Str::random(6));

            $parentOrder = Order::create([
                'user_id' => $user->id,
                'order_number' => $parentOrderNumber,
                'customer_name' => $shippingAddressData['full_name'] ?? $user->name,
                'customer_email' => $shippingAddressData['email'] ?? $user->email,
                'customer_phone' => $shippingAddressData['phone'] ?? $user->phone ?? 'N/A',
                'shipping_address' => $shippingAddressData,
                'billing_address' => $billingAddressData,
                'payment_method' => $paymentMethod,
                'subtotal_amount' => 0.00,
                'discount_amount' => 0.00,
                'shipping_amount' => 0.00,
                'tax_amount' => 0.00,
                'total_amount' => 0.00,
                'currency' => 'USD',
                'payment_status' => 'pending',
                'status' => 'pending',
                'notes' => $notes,
            ]);

            $parentSubtotal = 0.00;
            $parentShipping = 0.00;
            $parentDiscount = 0.00;
            $parentTotal = 0.00;

            $childOrders = [];

            foreach ($storeGroups as $storeId => $items) {
                $store = Store::findOrFail($storeId);
                if (! $store->isApproved()) {
                    throw ValidationException::withMessages([
                        'store' => ["Store '{$store->name}' is currently unavailable for checkout."],
                    ]);
                }

                $childOrderNumber = $parentOrderNumber.'-S'.$store->id;
                $childSubtotal = 0.00;
                $totalWeight = 0.00;

                $processedItems = [];
                $cumulativeQtyBySku = [];
                foreach ($items as $item) {
                    $product = Product::lockForUpdate()->findOrFail($item->product_id);
                    if ($product->status !== 'published') {
                        throw ValidationException::withMessages([
                            'product' => ["Product '{$product->name}' is no longer available for purchase."],
                        ]);
                    }

                    $skuKey = $product->id.':'.($item->product_variant_id ?? '0');
                    $cumulativeQtyBySku[$skuKey] = ($cumulativeQtyBySku[$skuKey] ?? 0) + (int) $item->quantity;
                    $neededQty = $cumulativeQtyBySku[$skuKey];

                    $variant = null;
                    if ($item->product_variant_id) {
                        $variant = ProductVariant::where('product_id', $product->id)
                            ->lockForUpdate()
                            ->findOrFail($item->product_variant_id);
                        if (! $variant->is_active) {
                            throw ValidationException::withMessages([
                                'variant' => ["Selected option {$variant->name} for {$product->name} is no longer available."],
                            ]);
                        }
                        $availableQty = max(0, (int) $variant->stock_quantity - ($reserved['variants'][$variant->id] ?? 0));
                        if ($availableQty < $neededQty) {
                            throw ValidationException::withMessages([
                                'stock' => ["Not enough stock for variant {$variant->name} of {$product->name}."],
                            ]);
                        }
                    } else {
                        if ($product->variants()->where('is_active', true)->exists()) {
                            throw ValidationException::withMessages([
                                'variant' => ["Please select an option for {$product->name}."],
                            ]);
                        }
                        $availableQty = max(0, (int) $product->stock_quantity - ($reserved['products'][$product->id] ?? 0));
                        if ($availableQty < $neededQty) {
                            throw ValidationException::withMessages([
                                'stock' => ["Not enough stock for product {$product->name}."],
                            ]);
                        }
                    }

                    $unitPrice = $variant ? (float) $variant->price : (float) $product->effective_price;
                    $lineTotal = round($unitPrice * $item->quantity, 2);
                    $childSubtotal += $lineTotal;

                    $itemWeight = (float) ($product->weight ?? 0.0) * $item->quantity;
                    $totalWeight += $itemWeight;

                    $processedItems[] = [
                        'product' => $product,
                        'variant' => $variant,
                        'unit_price' => $unitPrice,
                        'quantity' => $item->quantity,
                        'line_total' => $lineTotal,
                    ];
                }

                $allItemsFreeShipping = count($processedItems) > 0
                    && collect($processedItems)->every(fn ($pItem) => (bool) $pItem['product']->free_shipping);

                $shippingMethodId = $shippingMethodPreferences[$store->id] ?? $defaultShippingMethodId;
                $shippingInfo = $this->shippingService->calculateStoreShipping(
                    $store,
                    $shippingMethodId,
                    $province,
                    $childSubtotal,
                    $totalWeight
                );

                if ($allItemsFreeShipping) {
                    $childShippingAmount = 0.00;
                    if (! str_contains(strtolower((string) $shippingInfo['shipping_method_name']), 'free')) {
                        $shippingInfo['shipping_method_name'] = trim((string) $shippingInfo['shipping_method_name']).' (Free Shipping)';
                    }
                } else {
                    $childShippingAmount = (float) $shippingInfo['shipping_fee'];
                }

                $childDiscountAmount = 0.00;
                if ($promotion && (! $promotion->store_id || $promotion->store_id === $store->id)) {
                    if ($promotion->min_order_amount !== null && $childSubtotal < (float) $promotion->min_order_amount) {
                        throw ValidationException::withMessages([
                            'coupon' => ["Minimum order amount of \${$promotion->min_order_amount} is required for coupon {$promotion->code}."],
                        ]);
                    }

                    if ($promotion->discount_type === 'percentage') {
                        $childDiscountAmount = round(($childSubtotal * (float) $promotion->discount_value) / 100, 2);
                    } elseif ($promotion->discount_type === 'fixed_amount') {
                        $childDiscountAmount = min((float) $promotion->discount_value, $childSubtotal);
                    } elseif ($promotion->discount_type === 'free_shipping') {
                        $childDiscountAmount = $childShippingAmount;
                    }

                    if ($promotion->max_discount_amount && $childDiscountAmount > (float) $promotion->max_discount_amount) {
                        $childDiscountAmount = (float) $promotion->max_discount_amount;
                    }
                }

                $childTotalAmount = max(0, round($childSubtotal + $childShippingAmount - $childDiscountAmount, 2));

                $childOrder = Order::create([
                    'parent_id' => $parentOrder->id,
                    'store_id' => $store->id,
                    'user_id' => $user->id,
                    'order_number' => $childOrderNumber,
                    'customer_name' => $shippingAddressData['full_name'] ?? $user->name,
                    'customer_email' => $shippingAddressData['email'] ?? $user->email,
                    'customer_phone' => $shippingAddressData['phone'] ?? $user->phone ?? 'N/A',
                    'shipping_address' => $shippingAddressData,
                    'billing_address' => $billingAddressData,
                    'shipping_method_name' => $shippingInfo['shipping_method_name'],
                    'payment_method' => $paymentMethod,
                    'subtotal_amount' => $childSubtotal,
                    'discount_amount' => $childDiscountAmount,
                    'shipping_amount' => $childShippingAmount,
                    'tax_amount' => 0.00,
                    'total_amount' => $childTotalAmount,
                    'currency' => 'USD',
                    'payment_status' => 'pending',
                    'status' => 'pending',
                ]);

                foreach ($processedItems as $pItem) {
                    $prod = $pItem['product'];
                    $v = $pItem['variant'];

                    OrderItem::create([
                        'order_id' => $childOrder->id,
                        'store_id' => $store->id,
                        'product_id' => $prod->id,
                        'product_variant_id' => $v?->id,
                        'product_name' => $prod->name.($v ? " ({$v->name})" : ''),
                        'product_sku' => $v?->sku ?? $prod->sku,
                        'unit_price' => $pItem['unit_price'],
                        'quantity' => $pItem['quantity'],
                        'subtotal' => $pItem['line_total'],
                        'discount' => 0.00,
                        'tax' => 0.00,
                        'total' => $pItem['line_total'],
                        'attributes_snapshot' => $this->buildAttributesSnapshot($v),
                    ]);

                    $this->deductStockAtomically($prod, $v, (int) $pItem['quantity']);

                    InventoryMovement::create([
                        'store_id' => $store->id,
                        'product_id' => $prod->id,
                        'product_variant_id' => $v?->id,
                        'quantity_change' => -$pItem['quantity'],
                        'type' => 'sale',
                        'reference_type' => Order::class,
                        'reference_id' => $childOrder->id,
                        'notes' => "Sold via order #{$childOrder->order_number}",
                    ]);
                }

                OrderStatusHistory::create([
                    'order_id' => $childOrder->id,
                    'status' => 'pending',
                    'notes' => 'Child order created awaiting payment verification.',
                ]);

                $parentSubtotal += $childSubtotal;
                $parentShipping += $childShippingAmount;
                $parentDiscount += $childDiscountAmount;
                $parentTotal += $childTotalAmount;

                $childOrders[] = $childOrder;
                $this->notifySellerNewOrder($childOrder, $parentOrder, $store, $user, count($processedItems));
            }

            $parentOrder->update([
                'subtotal_amount' => $parentSubtotal,
                'discount_amount' => $parentDiscount,
                'shipping_amount' => $parentShipping,
                'total_amount' => $parentTotal,
            ]);

            OrderStatusHistory::create([
                'order_id' => $parentOrder->id,
                'status' => 'pending',
                'notes' => 'Parent order created for checkout.',
            ]);

            if ($promotion && $parentDiscount > 0) {
                PromotionUsage::create([
                    'promotion_id' => $promotion->id,
                    'user_id' => $user->id,
                    'order_id' => $parentOrder->id,
                    'discount_applied' => $parentDiscount,
                ]);
                $promotion->increment('total_used');
            }

            if ($paymentMethod === 'bakong_khqr') {
                foreach ($childOrders as $childOrder) {
                    $this->khqrService->generateForChildOrder($childOrder, $parentOrder);
                }
            }

            if ($paymentMethod !== 'bakong_khqr' && ! $isBuyNow && $cart && ! empty($checkedOutCartItemIds)) {
                CartItem::where('cart_id', $cart->id)
                    ->whereIn('id', $checkedOutCartItemIds)
                    ->delete();
            }

            return $parentOrder->load([
                'children.store',
                'children.items',
                'children.bakongTransaction',
            ]);
        });
    }

    public function initiateKhqrCheckoutSession(
        User $user,
        array $shippingAddressData,
        array $billingAddressData,
        ?string $couponCode = null,
        ?string $notes = null,
        array $shippingMethodPreferences = [],
        ?array $cartItemIds = null,
        ?array $buyNowItem = null,
        ?int $defaultShippingMethodId = null
    ): array {
        $promotion = null;
        if (! empty($couponCode)) {
            $normalizedCode = strtoupper(trim($couponCode));
            $promotion = Promotion::where('code', $normalizedCode)->first();
            if (! $promotion || ! $promotion->isValid()) {
                throw ValidationException::withMessages([
                    'coupon' => ['Coupon code is invalid or has expired.'],
                ]);
            }

            if ($promotion->per_customer_limit !== null) {
                $userUsageCount = PromotionUsage::where('promotion_id', $promotion->id)
                    ->where('user_id', $user->id)
                    ->count();

                if ($userUsageCount >= $promotion->per_customer_limit) {
                    throw ValidationException::withMessages([
                        'coupon' => ['You have already reached the usage limit for this promotion code.'],
                    ]);
                }
            }
        }

        $province = $shippingAddressData['province'] ?? 'Phnom Penh';

        return DB::transaction(function () use (
            $user,
            $shippingAddressData,
            $billingAddressData,
            $couponCode,
            $notes,
            $shippingMethodPreferences,
            $defaultShippingMethodId,
            $province,
            $promotion,
            $cartItemIds,
            $buyNowItem
        ) {
            $resolved = $this->resolveCheckoutItems($user, $cartItemIds, $buyNowItem, false);
            $cartItems = $resolved['items'];
            $isBuyNow = $resolved['is_buy_now'];
            $checkedOutCartItemIds = $resolved['cart_item_ids'];

            $staleSessions = CheckoutSession::where('user_id', $user->id)
                ->where('status', 'pending')
                ->whereNull('parent_order_id')
                ->lockForUpdate()
                ->get();
            foreach ($staleSessions as $stale) {
                if ($stale->bakongTransactions()->where('payment_status', 'successful')->exists()) {
                    continue;
                }
                $stale->bakongTransactions()
                    ->where('payment_status', 'pending')
                    ->update(['payment_status' => 'expired']);
                $stale->update(['status' => 'cancelled']);
            }

            $reserved = $this->getActiveReservedQuantities();

            $storeGroups = $cartItems->groupBy('store_id');
            $parentSubtotal = 0.00;
            $parentShipping = 0.00;
            $parentDiscount = 0.00;
            $parentTotal = 0.00;
            $packagesSnapshot = [];

            foreach ($storeGroups as $storeId => $items) {
                $store = Store::with(['bakongAccount', 'paymentConfiguration'])->findOrFail($storeId);
                if (! $store->isApproved()) {
                    throw ValidationException::withMessages([
                        'store' => ["Store '{$store->name}' is currently unavailable for checkout."],
                    ]);
                }

                $childSubtotal = 0.00;
                $totalWeight = 0.00;
                $allItemsFreeShipping = true;
                $itemsSnapshot = [];
                $cumulativeQtyBySku = [];

                foreach ($items as $item) {
                    $product = Product::lockForUpdate()->findOrFail($item->product_id);
                    if ($product->status !== 'published') {
                        throw ValidationException::withMessages([
                            'product' => ["Product '{$product->name}' is no longer available for purchase."],
                        ]);
                    }

                    $skuKey = $product->id.':'.($item->product_variant_id ?? '0');
                    $cumulativeQtyBySku[$skuKey] = ($cumulativeQtyBySku[$skuKey] ?? 0) + (int) $item->quantity;
                    $neededQty = $cumulativeQtyBySku[$skuKey];

                    $variant = null;
                    if ($item->product_variant_id) {
                        $variant = ProductVariant::where('product_id', $product->id)
                            ->lockForUpdate()
                            ->findOrFail($item->product_variant_id);
                        if (! $variant->is_active) {
                            throw ValidationException::withMessages([
                                'variant' => ["Selected option {$variant->name} for {$product->name} is no longer available."],
                            ]);
                        }
                        $availableQty = max(0, (int) $variant->stock_quantity - ($reserved['variants'][$variant->id] ?? 0));
                        if ($availableQty < $neededQty) {
                            throw ValidationException::withMessages([
                                'stock' => ["Not enough stock for variant {$variant->name} of {$product->name}."],
                            ]);
                        }
                    } else {
                        if ($product->variants()->where('is_active', true)->exists()) {
                            throw ValidationException::withMessages([
                                'variant' => ["Please select an option for {$product->name}."],
                            ]);
                        }
                        $availableQty = max(0, (int) $product->stock_quantity - ($reserved['products'][$product->id] ?? 0));
                        if ($availableQty < $neededQty) {
                            throw ValidationException::withMessages([
                                'stock' => ["Not enough stock for product {$product->name}."],
                            ]);
                        }
                    }

                    if (! (bool) $product->free_shipping) {
                        $allItemsFreeShipping = false;
                    }

                    $unitPrice = $variant ? (float) $variant->price : (float) $product->effective_price;
                    $lineTotal = round($unitPrice * $item->quantity, 2);
                    $childSubtotal += $lineTotal;
                    $totalWeight += (float) ($product->weight ?? 0.0) * $item->quantity;

                    $itemsSnapshot[] = [
                        'product_id' => $product->id,
                        'product_variant_id' => $variant?->id,
                        'product_name' => $product->name.($variant ? " ({$variant->name})" : ''),
                        'product_sku' => $variant?->sku ?? $product->sku,
                        'unit_price' => $unitPrice,
                        'quantity' => (int) $item->quantity,
                        'line_total' => $lineTotal,
                        'attributes_snapshot' => $this->buildAttributesSnapshot($variant),
                        'variant_image_url' => $variant?->image_url,
                    ];
                }

                $shippingMethodId = $shippingMethodPreferences[$store->id] ?? $defaultShippingMethodId;
                $shippingInfo = $this->shippingService->calculateStoreShipping(
                    $store,
                    $shippingMethodId,
                    $province,
                    $childSubtotal,
                    $totalWeight
                );

                if ($allItemsFreeShipping && count($itemsSnapshot) > 0) {
                    $childShippingAmount = 0.00;
                    if (! str_contains(strtolower((string) $shippingInfo['shipping_method_name']), 'free')) {
                        $shippingInfo['shipping_method_name'] = trim((string) $shippingInfo['shipping_method_name']).' (Free Shipping)';
                    }
                } else {
                    $childShippingAmount = (float) $shippingInfo['shipping_fee'];
                }

                $childDiscountAmount = 0.00;
                if ($promotion && (! $promotion->store_id || $promotion->store_id === $store->id)) {
                    if ($promotion->min_order_amount !== null && $childSubtotal < (float) $promotion->min_order_amount) {
                        throw ValidationException::withMessages([
                            'coupon' => ["Minimum order amount of \${$promotion->min_order_amount} is required for coupon {$promotion->code}."],
                        ]);
                    }

                    if ($promotion->discount_type === 'percentage') {
                        $childDiscountAmount = round(($childSubtotal * (float) $promotion->discount_value) / 100, 2);
                    } elseif ($promotion->discount_type === 'fixed_amount') {
                        $childDiscountAmount = min((float) $promotion->discount_value, $childSubtotal);
                    } elseif ($promotion->discount_type === 'free_shipping') {
                        $childDiscountAmount = $childShippingAmount;
                    }

                    if ($promotion->max_discount_amount && $childDiscountAmount > (float) $promotion->max_discount_amount) {
                        $childDiscountAmount = (float) $promotion->max_discount_amount;
                    }
                }

                $childTotalAmount = max(0, round($childSubtotal + $childShippingAmount - $childDiscountAmount, 2));

                $parentSubtotal += $childSubtotal;
                $parentShipping += $childShippingAmount;
                $parentDiscount += $childDiscountAmount;
                $parentTotal += $childTotalAmount;

                $packagesSnapshot[] = [
                    'store_id' => $store->id,
                    'store' => [
                        'id' => $store->id,
                        'name' => $store->name,
                        'slug' => $store->slug,
                        'logo' => $store->logo,
                        'is_verified' => (bool) $store->is_verified,
                    ],
                    'shipping_method_name' => $shippingInfo['shipping_method_name'],
                    'subtotal_amount' => round($childSubtotal, 2),
                    'shipping_amount' => round($childShippingAmount, 2),
                    'discount_amount' => round($childDiscountAmount, 2),
                    'total_amount' => round($childTotalAmount, 2),
                    'currency' => 'USD',
                    'items' => $itemsSnapshot,
                ];
            }

            $session = CheckoutSession::create([
                'user_id' => $user->id,
                'session_token' => 'CHK-'.Str::upper(Str::random(24)),
                'payment_method' => 'bakong_khqr',
                'coupon_code' => $couponCode ? strtoupper(trim($couponCode)) : null,
                'notes' => $notes,
                'shipping_address' => $shippingAddressData,
                'billing_address' => $billingAddressData,
                'shipping_methods' => $shippingMethodPreferences,
                'checkout_snapshot' => [
                    'promotion_id' => $promotion?->id,
                    'is_buy_now' => $isBuyNow,
                    'cart_item_ids' => $checkedOutCartItemIds,
                    'subtotal_amount' => round($parentSubtotal, 2),
                    'shipping_amount' => round($parentShipping, 2),
                    'discount_amount' => round($parentDiscount, 2),
                    'total_amount' => round($parentTotal, 2),
                    'currency' => 'USD',
                    'packages' => $packagesSnapshot,
                ],
                'status' => 'pending',
                'expires_at' => now()->addSeconds(BakongKhqrService::QR_EXPIRY_SECONDS),
            ]);

            $storeOrdersData = [];
            foreach ($packagesSnapshot as $idx => $pkg) {
                $store = Store::with(['bakongAccount', 'paymentConfiguration'])->findOrFail($pkg['store_id']);
                $tx = $this->khqrService->generateForCheckoutSession(
                    $session,
                    $store,
                    (float) $pkg['total_amount'],
                    (string) $pkg['currency']
                );

                $storeOrdersData[] = [
                    'id' => $idx + 1,
                    'order_number' => '',
                    'store_id' => $pkg['store_id'],
                    'store' => $pkg['store'],
                    'shipping_method_name' => $pkg['shipping_method_name'],
                    'subtotal_amount' => $pkg['subtotal_amount'],
                    'shipping_amount' => $pkg['shipping_amount'],
                    'discount_amount' => $pkg['discount_amount'],
                    'total_amount' => $pkg['total_amount'],
                    'currency' => $pkg['currency'],
                    'payment_status' => 'pending',
                    'status' => 'pending',
                    'items' => $pkg['items'],
                    'khqr' => [
                        'bill_number' => $tx->bill_number,
                        'amount' => (float) $tx->amount,
                        'currency' => $tx->currency,
                        'khqr_payload' => $tx->khqr_payload,
                        'qr_md5' => $tx->qr_md5,
                        'expires_at' => $tx->expires_at,
                        'payment_status' => $tx->payment_status,
                    ],
                ];
            }

            return [
                'session' => $session,
                'store_orders' => $storeOrdersData,
            ];
        });
    }

    public function materializeCheckoutSession(
        CheckoutSession $session,
        string $statusNote = 'Order created from Bakong KHQR checkout.'
    ): Order {
        return DB::transaction(function () use ($session, $statusNote): Order {
            $lockedSession = CheckoutSession::lockForUpdate()->findOrFail($session->id);

            if ($lockedSession->parent_order_id) {
                return Order::with(['children.store', 'children.items', 'children.bakongTransaction'])
                    ->findOrFail($lockedSession->parent_order_id);
            }

            $user = User::findOrFail($lockedSession->user_id);
            $shippingAddressData = $lockedSession->shipping_address ?? [];
            $billingAddressData = $lockedSession->billing_address ?? $shippingAddressData;
            $snapshot = $lockedSession->checkout_snapshot ?? [];
            $packages = $snapshot['packages'] ?? [];

            $parentOrderNumber = 'ORD-'.date('Ymd').'-'.strtoupper(Str::random(6));

            $parentOrder = Order::create([
                'user_id' => $user->id,
                'order_number' => $parentOrderNumber,
                'customer_name' => $shippingAddressData['full_name'] ?? $user->name,
                'customer_email' => $shippingAddressData['email'] ?? $user->email,
                'customer_phone' => $shippingAddressData['phone'] ?? $user->phone ?? 'N/A',
                'shipping_address' => $shippingAddressData,
                'billing_address' => $billingAddressData,
                'payment_method' => $lockedSession->payment_method ?: 'bakong_khqr',
                'subtotal_amount' => (float) ($snapshot['subtotal_amount'] ?? 0),
                'discount_amount' => (float) ($snapshot['discount_amount'] ?? 0),
                'shipping_amount' => (float) ($snapshot['shipping_amount'] ?? 0),
                'tax_amount' => 0.00,
                'total_amount' => (float) ($snapshot['total_amount'] ?? 0),
                'currency' => (string) ($snapshot['currency'] ?? 'USD'),
                'payment_status' => 'pending',
                'status' => 'pending',
                'notes' => $lockedSession->notes,
            ]);

            foreach ($packages as $pkg) {
                $storeId = (int) $pkg['store_id'];
                $childOrderNumber = $parentOrderNumber.'-S'.$storeId;

                $childOrder = Order::create([
                    'parent_id' => $parentOrder->id,
                    'store_id' => $storeId,
                    'user_id' => $user->id,
                    'order_number' => $childOrderNumber,
                    'customer_name' => $shippingAddressData['full_name'] ?? $user->name,
                    'customer_email' => $shippingAddressData['email'] ?? $user->email,
                    'customer_phone' => $shippingAddressData['phone'] ?? $user->phone ?? 'N/A',
                    'shipping_address' => $shippingAddressData,
                    'billing_address' => $billingAddressData,
                    'shipping_method_name' => $pkg['shipping_method_name'] ?? null,
                    'payment_method' => $lockedSession->payment_method ?: 'bakong_khqr',
                    'subtotal_amount' => (float) ($pkg['subtotal_amount'] ?? 0),
                    'discount_amount' => (float) ($pkg['discount_amount'] ?? 0),
                    'shipping_amount' => (float) ($pkg['shipping_amount'] ?? 0),
                    'tax_amount' => 0.00,
                    'total_amount' => (float) ($pkg['total_amount'] ?? 0),
                    'currency' => (string) ($pkg['currency'] ?? 'USD'),
                    'payment_status' => 'pending',
                    'status' => 'pending',
                ]);

                foreach ($pkg['items'] ?? [] as $itemData) {
                    $qty = max(1, (int) ($itemData['quantity'] ?? 1));
                    $product = ! empty($itemData['product_id'])
                        ? Product::lockForUpdate()->find((int) $itemData['product_id'])
                        : null;
                    $variant = ! empty($itemData['product_variant_id'])
                        ? ProductVariant::lockForUpdate()->find((int) $itemData['product_variant_id'])
                        : null;

                    OrderItem::create([
                        'order_id' => $childOrder->id,
                        'store_id' => $storeId,
                        'product_id' => $product?->id,
                        'product_variant_id' => $variant?->id,
                        'product_name' => (string) ($itemData['product_name'] ?? $product?->name ?? 'Product'),
                        'product_sku' => (string) ($itemData['product_sku'] ?? $variant?->sku ?? $product?->sku ?? 'SKU'),
                        'unit_price' => (float) ($itemData['unit_price'] ?? 0),
                        'quantity' => $qty,
                        'subtotal' => (float) ($itemData['line_total'] ?? 0),
                        'discount' => 0.00,
                        'tax' => 0.00,
                        'total' => (float) ($itemData['line_total'] ?? 0),
                        'attributes_snapshot' => $itemData['attributes_snapshot'] ?? null,
                    ]);

                    $this->deductStockAtomically($product, $variant, $qty);

                    if ($product) {
                        InventoryMovement::create([
                            'store_id' => $storeId,
                            'product_id' => $product->id,
                            'product_variant_id' => $variant?->id,
                            'quantity_change' => -$qty,
                            'type' => 'sale',
                            'reference_type' => Order::class,
                            'reference_id' => $childOrder->id,
                            'notes' => "Sold via order #{$childOrder->order_number}",
                        ]);
                    }
                }

                OrderStatusHistory::create([
                    'order_id' => $childOrder->id,
                    'status' => 'pending',
                    'notes' => $statusNote,
                ]);

                BakongTransaction::where('checkout_session_id', $lockedSession->id)
                    ->where('store_id', $storeId)
                    ->update([
                        'parent_order_id' => $parentOrder->id,
                        'child_order_id' => $childOrder->id,
                    ]);

                $storeModel = Store::find($storeId);
                if ($storeModel) {
                    $this->notifySellerNewOrder(
                        $childOrder,
                        $parentOrder,
                        $storeModel,
                        $user,
                        count($pkg['items'] ?? [])
                    );
                }
            }

            OrderStatusHistory::create([
                'order_id' => $parentOrder->id,
                'status' => 'pending',
                'notes' => $statusNote,
            ]);

            $promotionId = $snapshot['promotion_id'] ?? null;
            $parentDiscount = (float) ($snapshot['discount_amount'] ?? 0);
            if ($promotionId && $parentDiscount > 0) {
                $promotion = Promotion::find($promotionId);
                if ($promotion) {
                    PromotionUsage::create([
                        'promotion_id' => $promotion->id,
                        'user_id' => $user->id,
                        'order_id' => $parentOrder->id,
                        'discount_applied' => $parentDiscount,
                    ]);
                    $promotion->increment('total_used');
                }
            }

            $lockedSession->update([
                'parent_order_id' => $parentOrder->id,
            ]);

            return $parentOrder->load([
                'children.store',
                'children.items',
                'children.bakongTransaction',
            ]);
        });
    }

    public function cancelCheckoutSession(CheckoutSession $session): void
    {
        $session->loadMissing('bakongTransactions.store.bakongAccount');

        if ($session->bakongTransactions->contains(fn (BakongTransaction $tx) => $tx->payment_status === 'successful')) {
            throw ValidationException::withMessages([
                'payment' => ['Cannot cancel checkout session because payment has already been completed.'],
            ]);
        }

        if ($session->parent_order_id !== null) {
            return;
        }

        $pendingTransactions = $session->bakongTransactions
            ->where('payment_status', 'pending');

        if ($pendingTransactions->isNotEmpty() && $this->shouldVerifyBakongOnCancel()) {
            $verificationService = app(BakongVerificationService::class);
            $transactionService = app(BakongTransactionService::class);

            foreach ($pendingTransactions as $pendingTx) {
                try {
                    $verification = $verificationService->verifyTransaction($pendingTx, true);
                } catch (\Throwable) {
                    $verification = null;
                }

                if (is_array($verification) && ! empty($verification['verified'])) {
                    $transactionService->markAsSuccessful($pendingTx, $verification);

                    throw ValidationException::withMessages([
                        'payment' => ['Cannot cancel checkout session because payment has already been completed.'],
                    ]);
                }
            }
        }

        DB::transaction(function () use ($session): void {
            $locked = CheckoutSession::lockForUpdate()->find($session->id);
            if (! $locked) {
                return;
            }

            if ($locked->bakongTransactions()->where('payment_status', 'successful')->exists()) {
                throw ValidationException::withMessages([
                    'payment' => ['Cannot cancel checkout session because payment has already been completed.'],
                ]);
            }

            if ($locked->parent_order_id !== null) {
                return;
            }

            $locked->bakongTransactions()
                ->where('payment_status', 'pending')
                ->update(['payment_status' => 'failed']);

            $locked->update(['status' => 'cancelled']);
        });
    }

    /**
     * Compute stock quantities reserved by active unexpired pending KHQR checkout sessions.
     *
     * @return array{products: array<int, int>, variants: array<int, int>}
     */
    protected function getActiveReservedQuantities(?int $excludeSessionId = null): array
    {
        $productReserved = [];
        $variantReserved = [];

        $activeSessions = CheckoutSession::query()
            ->where('status', 'pending')
            ->whereNull('parent_order_id')
            ->where('expires_at', '>', now())
            ->when($excludeSessionId !== null, fn ($q) => $q->where('id', '!=', $excludeSessionId))
            ->lockForUpdate()
            ->get(['id', 'checkout_snapshot']);

        foreach ($activeSessions as $activeSession) {
            $packages = $activeSession->checkout_snapshot['packages'] ?? [];
            if (! is_array($packages)) {
                continue;
            }

            foreach ($packages as $pkg) {
                $items = $pkg['items'] ?? [];
                if (! is_array($items)) {
                    continue;
                }

                foreach ($items as $snapshotItem) {
                    $qty = max(0, (int) ($snapshotItem['quantity'] ?? 0));
                    if ($qty <= 0) {
                        continue;
                    }

                    $productId = ! empty($snapshotItem['product_id']) ? (int) $snapshotItem['product_id'] : null;
                    $variantId = ! empty($snapshotItem['product_variant_id']) ? (int) $snapshotItem['product_variant_id'] : null;

                    if ($variantId !== null) {
                        $variantReserved[$variantId] = ($variantReserved[$variantId] ?? 0) + $qty;
                    }
                    if ($productId !== null) {
                        $productReserved[$productId] = ($productReserved[$productId] ?? 0) + $qty;
                    }
                }
            }
        }

        return [
            'products' => $productReserved,
            'variants' => $variantReserved,
        ];
    }

    /**
     * @return array<string, string>|null
     */
    protected function buildAttributesSnapshot(?ProductVariant $variant): ?array
    {
        if (! $variant) {
            return null;
        }

        if (is_array($variant->attributes) && count($variant->attributes) > 0) {
            return $variant->attributes;
        }

        return ['Option' => $variant->name];
    }

    /**
     * Atomically verify and decrement stock under an active DB transaction so stock never goes negative.
     */
    protected function deductStockAtomically(?Product $product, ?ProductVariant $variant, int $quantity): void
    {
        if ($variant) {
            $affected = ProductVariant::where('id', $variant->id)
                ->where('stock_quantity', '>=', $quantity)
                ->decrement('stock_quantity', $quantity);

            if ($affected === 0) {
                throw ValidationException::withMessages([
                    'stock' => ["Not enough stock for variant {$variant->name} of ".($product?->name ?? 'product').'.'],
                ]);
            }

            if ($product) {
                $totalActive = (int) ProductVariant::where('product_id', $product->id)
                    ->where('is_active', true)
                    ->sum('stock_quantity');
                Product::where('id', $product->id)->update(['stock_quantity' => $totalActive]);
            }

            return;
        }

        if ($product) {
            $affected = Product::where('id', $product->id)
                ->where('stock_quantity', '>=', $quantity)
                ->decrement('stock_quantity', $quantity);

            if ($affected === 0) {
                throw ValidationException::withMessages([
                    'stock' => ["Not enough stock for product {$product->name}."],
                ]);
            }
        }
    }

    /**
     * Avoid making live external Bakong HTTP calls during offline unit tests unless HTTP or the service is faked/mocked.
     */
    protected function shouldVerifyBakongOnCancel(): bool
    {
        if (! app()->runningUnitTests()) {
            return true;
        }

        $verificationService = app(BakongVerificationService::class);
        if (get_class($verificationService) !== BakongVerificationService::class) {
            return true;
        }

        $httpFactory = Http::getFacadeRoot();
        if (is_object($httpFactory) && property_exists($httpFactory, 'stubCallbacks')) {
            $prop = new \ReflectionProperty($httpFactory, 'stubCallbacks');
            $callbacks = $prop->getValue($httpFactory);
            if ($callbacks instanceof Collection && $callbacks->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    public function cancelOrder(
        Order $order,
        ?string $reason = null,
        ?User $user = null,
        bool $restoreToCart = false
    ): bool {
        if ($order->status === 'cancelled') {
            return false;
        }

        return DB::transaction(function () use ($order, $reason, $user, $restoreToCart) {
            $order->loadMissing(['children.items', 'items']);
            $ordersToCancel = $order->isParent() ? $order->children : collect([$order]);
            $customerId = $user?->id ?? $order->user_id;
            $cart = ($restoreToCart && $customerId)
                ? Cart::firstOrCreate(['user_id' => $customerId])
                : null;

            foreach ($ordersToCancel as $child) {
                if ($child->status !== 'cancelled') {
                    foreach ($child->items as $item) {
                        if ($item->product_variant_id) {
                            ProductVariant::withTrashed()
                                ->where('id', $item->product_variant_id)
                                ->increment('stock_quantity', $item->quantity);

                            if ($item->product_id) {
                                $hasActiveVariants = ProductVariant::where('product_id', $item->product_id)
                                    ->where('is_active', true)
                                    ->exists();
                                if ($hasActiveVariants) {
                                    $totalActive = (int) ProductVariant::where('product_id', $item->product_id)
                                        ->where('is_active', true)
                                        ->sum('stock_quantity');
                                    Product::where('id', $item->product_id)->update(['stock_quantity' => $totalActive]);
                                } else {
                                    Product::where('id', $item->product_id)->increment('stock_quantity', $item->quantity);
                                }
                            }
                        } elseif ($item->product_id) {
                            Product::where('id', $item->product_id)->increment('stock_quantity', $item->quantity);
                        }

                        InventoryMovement::create([
                            'store_id' => $child->store_id,
                            'product_id' => $item->product_id,
                            'product_variant_id' => $item->product_variant_id,
                            'quantity_change' => $item->quantity,
                            'type' => 'cancellation',
                            'reference_type' => Order::class,
                            'reference_id' => $child->id,
                            'notes' => "Restocked due to order #{$child->order_number} cancellation",
                        ]);

                        if ($cart && $item->product_id) {
                            $product = Product::find($item->product_id);
                            $variant = $item->product_variant_id
                                ? ProductVariant::where('product_id', $item->product_id)->find($item->product_variant_id)
                                : null;

                            if ($product && $product->status === 'published') {
                                $maxStock = $variant ? (int) $variant->stock_quantity : (int) $product->stock_quantity;
                                if ($maxStock > 0) {
                                    $existingCartItem = CartItem::where('cart_id', $cart->id)
                                        ->where('product_id', $product->id)
                                        ->where('product_variant_id', $variant?->id)
                                        ->first();

                                    if ($existingCartItem) {
                                        $existingCartItem->update([
                                            'quantity' => min($existingCartItem->quantity + $item->quantity, $maxStock),
                                        ]);
                                    } else {
                                        CartItem::create([
                                            'cart_id' => $cart->id,
                                            'store_id' => $product->store_id,
                                            'product_id' => $product->id,
                                            'product_variant_id' => $variant?->id,
                                            'quantity' => min($item->quantity, $maxStock),
                                        ]);
                                    }
                                }
                            }
                        }
                    }

                    BakongTransaction::where('child_order_id', $child->id)
                        ->where('payment_status', 'pending')
                        ->update(['payment_status' => 'failed']);

                    $child->update([
                        'status' => 'cancelled',
                        'payment_status' => $child->payment_status === 'pending' ? 'failed' : $child->payment_status,
                        'cancelled_at' => now(),
                    ]);

                    OrderStatusHistory::create([
                        'order_id' => $child->id,
                        'status' => 'cancelled',
                        'notes' => $reason ?: 'Order cancelled.',
                        'changed_by' => $user?->id,
                    ]);
                }
            }

            if ($order->isParent()) {
                $usages = PromotionUsage::where('order_id', $order->id)->get();
                foreach ($usages as $usage) {
                    Promotion::where('id', $usage->promotion_id)
                        ->where('total_used', '>', 0)
                        ->decrement('total_used');
                    $usage->delete();
                }

                BakongTransaction::where('parent_order_id', $order->id)
                    ->where('payment_status', 'pending')
                    ->update(['payment_status' => 'failed']);

                $order->update([
                    'status' => 'cancelled',
                    'payment_status' => $order->payment_status === 'pending' ? 'failed' : $order->payment_status,
                    'cancelled_at' => now(),
                ]);

                OrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status' => 'cancelled',
                    'notes' => $reason ?: 'Parent order cancelled.',
                    'changed_by' => $user?->id,
                ]);
            } elseif ($order->parent_id) {
                $this->syncParentOrderStatus($order, $user?->id);
            }

            return true;
        });
    }

    public function syncParentOrderStatus(Order $order, ?int $changedBy = null): void
    {
        $parent = $order->isParent()
            ? $order
            : Order::find($order->parent_id);

        if (! $parent) {
            return;
        }

        $children = Order::where('parent_id', $parent->id)->get();
        if ($children->isEmpty()) {
            return;
        }

        $activeChildren = $children->filter(fn (Order $c) => $c->status !== 'cancelled');

        if ($activeChildren->isEmpty()) {
            $computedStatus = 'cancelled';
        } elseif ($activeChildren->every(fn (Order $c) => $c->status === 'completed')) {
            $computedStatus = 'completed';
        } elseif ($activeChildren->every(fn (Order $c) => in_array($c->status, ['delivered', 'completed'], true))) {
            $computedStatus = 'delivered';
        } elseif ($activeChildren->every(fn (Order $c) => in_array($c->status, ['shipped', 'delivered', 'completed'], true))) {
            $computedStatus = 'shipped';
        } elseif ($activeChildren->contains(fn (Order $c) => in_array($c->status, ['processing', 'shipped', 'delivered', 'completed'], true))) {
            $computedStatus = 'processing';
        } elseif ($activeChildren->contains(fn (Order $c) => $c->status === 'confirmed')) {
            $computedStatus = 'confirmed';
        } else {
            $computedStatus = 'pending';
        }

        if ($parent->status !== $computedStatus) {
            $oldParentStatus = $parent->status;
            $parent->status = $computedStatus;
            if ($computedStatus === 'cancelled' && ! $parent->cancelled_at) {
                $parent->cancelled_at = now();
            }
            $parent->save();

            OrderStatusHistory::create([
                'order_id' => $parent->id,
                'status' => $computedStatus,
                'notes' => "Order status synced from {$oldParentStatus} to {$computedStatus}.",
                'changed_by' => $changedBy,
            ]);
        }
    }

    protected function notifySellerNewOrder(
        Order $childOrder,
        Order $parentOrder,
        Store $store,
        User $buyer,
        int $itemCount = 1
    ): void {
        if (! $store->user_id) {
            return;
        }

        $customerName = $childOrder->customer_name ?: $buyer->name;
        $amount = number_format((float) $childOrder->total_amount, 2);
        $qtyLabel = $itemCount === 1 ? '1 item' : "{$itemCount} items";
        $paymentLabel = $childOrder->payment_method === 'bakong_khqr' ? 'Bakong KHQR' : 'Cash on Delivery';

        UserNotification::notifyUser(
            (int) $store->user_id,
            'order',
            "New order #{$parentOrder->order_number}",
            "{$customerName} ordered {$qtyLabel} · \${$amount} ({$paymentLabel})",
            "/seller/orders?order={$parentOrder->order_number}",
            $buyer->avatar,
            [
                'order_id' => $childOrder->id,
                'order_number' => $parentOrder->order_number,
                'store_id' => $store->id,
                'total_amount' => (float) $childOrder->total_amount,
                'payment_method' => $childOrder->payment_method,
                'sender_name' => $customerName,
            ]
        );

        if ($childOrder->payment_method !== 'bakong_khqr') {
            $childOrderId = $childOrder->id;
            DB::afterCommit(function () use ($childOrderId): void {
                $freshOrder = Order::with(['store.owner', 'parent', 'items'])->find($childOrderId);
                if ($freshOrder) {
                    $this->telegramNotificationService->notifyStoreNewOrder($freshOrder);
                }
            });
        }
    }
}
