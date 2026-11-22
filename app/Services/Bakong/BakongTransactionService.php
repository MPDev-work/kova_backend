<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PaymentTransaction;
use App\Services\Commission\CommissionService;
use App\Services\Notification\TelegramNotificationService;
use App\Services\Order\OrderService;
use Illuminate\Support\Facades\DB;

class BakongTransactionService
{
    public function __construct(
        protected CommissionService $commissionService,
        protected TelegramNotificationService $notificationService
    ) {}

    /**
     * Complete payment for a verified Bakong transaction (idempotent & concurrency-safe).
     */
    public function markAsSuccessful(BakongTransaction $transaction, array $verificationData): bool
    {
        return DB::transaction(function () use ($transaction, $verificationData): bool {
            $lockedTransaction = BakongTransaction::lockForUpdate()->find($transaction->id);
            if (! $lockedTransaction || $lockedTransaction->payment_status === 'successful') {
                return true; // Idempotent check under row lock
            }

            // 0. If this KHQR belongs to a deferred CheckoutSession (no Order created yet),
            // materialize the real Order right now upon verified Bakong payment!
            if (! $lockedTransaction->child_order_id && $lockedTransaction->checkout_session_id) {
                $session = CheckoutSession::find($lockedTransaction->checkout_session_id);
                if ($session) {
                    app(OrderService::class)->materializeCheckoutSession(
                        $session,
                        'Order created upon Bakong KHQR payment confirmation.'
                    );
                    $lockedTransaction->refresh();
                }
            }

            // 1. Update Bakong transaction record
            $lockedTransaction->update([
                'payment_status' => 'successful',
                'bakong_hash' => $verificationData['hash'] ?? null,
                'verified_at' => now(),
                'raw_response' => $verificationData['raw'] ?? null,
            ]);

            // 2. Record in generic payment_transactions (idempotent by transaction_reference)
            PaymentTransaction::firstOrCreate(
                ['transaction_reference' => $lockedTransaction->transaction_reference],
                [
                    'store_id' => $lockedTransaction->store_id,
                    'parent_order_id' => $lockedTransaction->parent_order_id,
                    'child_order_id' => $lockedTransaction->child_order_id,
                    'transaction_type' => 'payment',
                    'payment_method' => 'bakong_khqr',
                    'amount' => $lockedTransaction->amount,
                    'currency' => $lockedTransaction->currency,
                    'status' => 'completed',
                    'gateway_response' => $verificationData['raw'] ?? null,
                ]
            );

            // 3. Update Child Order
            $childOrder = $lockedTransaction->childOrder;
            if ($childOrder && $childOrder->payment_status !== 'paid') {
                $childOrder->update([
                    'payment_status' => 'paid',
                    'status' => 'processing',
                    'paid_at' => now(),
                ]);

                OrderStatusHistory::create([
                    'order_id' => $childOrder->id,
                    'status' => 'processing',
                    'notes' => 'Payment successfully verified via official Bakong KHQR (Ref: '.$lockedTransaction->transaction_reference.')',
                ]);

                // 4. Remove paid items from the customer's shopping cart now that payment is completed
                // (Skip cart cleanup for direct Buy Now orders so the customer's existing cart stays untouched.)
                $checkoutSession = $lockedTransaction->checkout_session_id
                    ? CheckoutSession::find($lockedTransaction->checkout_session_id)
                    : null;
                $isBuyNowCheckout = (bool) ($checkoutSession?->checkout_snapshot['is_buy_now'] ?? false);

                if ($childOrder->user_id && ! $isBuyNowCheckout) {
                    $cart = Cart::where('user_id', $childOrder->user_id)->first();
                    if ($cart) {
                        $childOrder->loadMissing('items');
                        foreach ($childOrder->items as $orderItem) {
                            if (! $orderItem->product_id) {
                                continue;
                            }
                            $cartItem = CartItem::where('cart_id', $cart->id)
                                ->where('product_id', $orderItem->product_id)
                                ->where('product_variant_id', $orderItem->product_variant_id)
                                ->first();
                            if ($cartItem) {
                                if ($cartItem->quantity <= $orderItem->quantity) {
                                    $cartItem->delete();
                                } else {
                                    $cartItem->decrement('quantity', $orderItem->quantity);
                                }
                            }
                        }
                    }
                }

                // 5. Calculate and process commission
                $this->commissionService->processCommissionForChildOrder($childOrder);

                // 5. Check and update Parent Order
                $parentOrder = $lockedTransaction->parentOrder;
                if ($parentOrder) {
                    $allChildren = $parentOrder->children()->get();
                    $allPaid = $allChildren->every(fn ($child) => $child->id === $childOrder->id || $child->payment_status === 'paid');

                    if ($allPaid) {
                        $parentOrder->update([
                            'payment_status' => 'paid',
                            'status' => 'processing',
                            'paid_at' => now(),
                        ]);

                        OrderStatusHistory::create([
                            'order_id' => $parentOrder->id,
                            'status' => 'processing',
                            'notes' => 'All child orders paid. Order is now fully paid and processing.',
                        ]);

                        if ($lockedTransaction->checkout_session_id) {
                            CheckoutSession::where('id', $lockedTransaction->checkout_session_id)
                                ->update(['status' => 'completed']);
                        }
                    } else {
                        $parentOrder->update([
                            'payment_status' => 'partially_paid',
                        ]);
                    }
                }

                // 6. Send payment notifications
                $this->notificationService->notifyOrderPaid($childOrder);
            }

            $transaction->refresh();

            return true;
        });
    }
}
