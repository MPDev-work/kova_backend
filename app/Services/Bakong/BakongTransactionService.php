<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PaymentTransaction;
use App\Models\UserNotification;
use App\Services\Commission\CommissionService;
use App\Services\Notification\TelegramNotificationService;
use App\Services\Order\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BakongTransactionService
{
    public function __construct(
        protected CommissionService $commissionService,
        protected TelegramNotificationService $notificationService
    ) {}

    public function markAsSuccessful(BakongTransaction $transaction, array $verificationData): bool
    {
        return DB::transaction(function () use ($transaction, $verificationData): bool {
            $lockedTransaction = BakongTransaction::lockForUpdate()->find($transaction->id);
            if (! $lockedTransaction || $lockedTransaction->payment_status === 'successful') {
                return true;
            }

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

            $childOrder = $lockedTransaction->childOrder;
            $isDuplicateChildPayment = $childOrder !== null && $childOrder->payment_status === 'paid';

            $lockedTransaction->update([
                'payment_status' => 'successful',
                'bakong_hash' => $verificationData['hash'] ?? null,
                'verified_at' => now(),
                'raw_response' => $verificationData['raw'] ?? null,
            ]);

            // Deactivate any other unpaid QRs for this child order so they cannot be paid or recovered.
            if ($lockedTransaction->child_order_id) {
                BakongTransaction::where('child_order_id', $lockedTransaction->child_order_id)
                    ->where('id', '!=', $lockedTransaction->id)
                    ->whereIn('payment_status', ['pending', 'expired'])
                    ->update(['payment_status' => 'failed']);
            }

            if ($isDuplicateChildPayment) {
                Log::critical('Duplicate Bakong payment detected for already-paid child order; manual refund reconciliation required.', [
                    'bakong_transaction_id' => $lockedTransaction->id,
                    'child_order_id' => $childOrder->id,
                    'parent_order_id' => $lockedTransaction->parent_order_id,
                    'bill_number' => $lockedTransaction->bill_number,
                    'bakong_hash' => $verificationData['hash'] ?? null,
                    'amount' => (float) $lockedTransaction->amount,
                    'currency' => $lockedTransaction->currency,
                ]);

                $transaction->refresh();

                return true;
            }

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

                $this->commissionService->processCommissionForChildOrder($childOrder);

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

                $childOrderId = $childOrder->id;
                DB::afterCommit(function () use ($childOrderId): void {
                    $freshOrder = Order::with(['store.owner', 'parent', 'items'])->find($childOrderId);
                    if ($freshOrder) {
                        $this->notificationService->notifyOrderPaid($freshOrder);

                        if ($freshOrder->user_id) {
                            $parentNumber = $freshOrder->parent?->order_number
                                ?? preg_replace('/-S\d+$/', '', (string) $freshOrder->order_number);
                            $amount = number_format((float) $freshOrder->total_amount, 2);
                            $storeName = $freshOrder->store?->name ?? 'Kova Store';

                            UserNotification::notifyUser(
                                (int) $freshOrder->user_id,
                                'payment',
                                "Payment confirmed for #{$parentNumber}",
                                "\${$amount} paid via Bakong KHQR · {$storeName}",
                                "/account/orders?order={$parentNumber}",
                                $freshOrder->store?->logo,
                                [
                                    'order_id' => $freshOrder->parent_id ?? $freshOrder->id,
                                    'order_number' => $parentNumber,
                                    'store_id' => $freshOrder->store_id,
                                    'total_amount' => (float) $freshOrder->total_amount,
                                    'payment_method' => 'bakong_khqr',
                                    'sender_name' => $storeName,
                                ]
                            );
                        }
                    }
                });
            }

            $transaction->refresh();

            return true;
        });
    }
}
