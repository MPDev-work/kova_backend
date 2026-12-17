<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use App\Models\CheckoutSession;
use App\Models\OrderStatusHistory;
use App\Services\Order\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BakongExpiryService
{
    public function __construct(
        protected OrderService $orderService
    ) {}

    /**
     * Expire a single pending transaction that is past its expires_at timestamp.
     * Successful/failed/expired transactions and non-overdue pending transactions are untouched.
     */
    public function expireIfOverdue(BakongTransaction $transaction): bool
    {
        return DB::transaction(function () use ($transaction): bool {
            $locked = BakongTransaction::lockForUpdate()->find($transaction->id);
            if (! $locked || $locked->payment_status !== 'pending') {
                return false;
            }

            if (! $locked->expires_at || $locked->expires_at->isFuture()) {
                return false;
            }

            $locked->update(['payment_status' => 'expired']);

            $justMaterialized = false;
            if (! $locked->child_order_id && $locked->checkout_session_id) {
                $session = CheckoutSession::lockForUpdate()->find($locked->checkout_session_id);
                if ($session && $session->status === 'pending' && ! $session->parent_order_id) {
                    try {
                        $this->orderService->materializeCheckoutSession(
                            $session,
                            'Payment timed out. Order saved as awaiting payment.'
                        );
                        $justMaterialized = true;
                    } catch (ValidationException) {
                        // Stock may no longer be available; session will settle to timed_out once no pending QRs remain.
                    }
                }
            }

            $locked->refresh()->load(['childOrder', 'parentOrder', 'checkoutSession']);

            if (
                ! $justMaterialized
                && $locked->childOrder
                && $locked->childOrder->payment_status !== 'paid'
                && $locked->childOrder->status !== 'cancelled'
            ) {
                $locked->childOrder->update([
                    'status' => 'pending',
                    'payment_status' => 'pending',
                ]);
                OrderStatusHistory::create([
                    'order_id' => $locked->childOrder->id,
                    'status' => 'pending',
                    'notes' => "KHQR ({$locked->bill_number}) timed out. Order remains awaiting payment.",
                ]);
            }

            if (
                ! $justMaterialized
                && $locked->parentOrder
                && $locked->parentOrder->payment_status !== 'paid'
                && $locked->parentOrder->status !== 'cancelled'
            ) {
                $hasPaidChild = $locked->parentOrder->children()
                    ->where('payment_status', 'paid')
                    ->exists();

                if ($hasPaidChild) {
                    if ($locked->parentOrder->payment_status !== 'partially_paid') {
                        $locked->parentOrder->update([
                            'payment_status' => 'partially_paid',
                        ]);
                    }
                    OrderStatusHistory::create([
                        'order_id' => $locked->parentOrder->id,
                        'status' => $locked->parentOrder->status,
                        'notes' => "KHQR ({$locked->bill_number}) timed out. Remaining unpaid store orders are awaiting payment.",
                    ]);
                } else {
                    $locked->parentOrder->update([
                        'status' => 'pending',
                        'payment_status' => 'pending',
                    ]);
                    OrderStatusHistory::create([
                        'order_id' => $locked->parentOrder->id,
                        'status' => 'pending',
                        'notes' => 'Payment timed out. Order saved as awaiting payment.',
                    ]);
                }
            }

            if ($locked->checkout_session_id) {
                $this->settleCheckoutSessionAfterExpiry($locked->checkout_session_id);
            }

            return true;
        });
    }

    /**
     * Sweep an overdue pending checkout session: expire its overdue transactions,
     * materialize the awaiting-payment order if needed, and mark the session timed_out.
     */
    public function expireOverdueSession(CheckoutSession $session): bool
    {
        $freshSession = CheckoutSession::find($session->id);
        if (! $freshSession || $freshSession->status !== 'pending') {
            return false;
        }

        if (! $freshSession->expires_at || $freshSession->expires_at->isFuture()) {
            return false;
        }

        $dueTransactions = BakongTransaction::where('checkout_session_id', $freshSession->id)
            ->where('payment_status', 'pending')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->get();

        foreach ($dueTransactions as $transaction) {
            $this->expireIfOverdue($transaction);
        }

        return DB::transaction(function () use ($freshSession): bool {
            $locked = CheckoutSession::lockForUpdate()->find($freshSession->id);
            if (! $locked || $locked->status !== 'pending') {
                return false;
            }

            $hasPendingTransactions = BakongTransaction::where('checkout_session_id', $locked->id)
                ->where('payment_status', 'pending')
                ->exists();

            if ($hasPendingTransactions) {
                return false;
            }

            if (! $locked->parent_order_id) {
                try {
                    $this->orderService->materializeCheckoutSession(
                        $locked,
                        'Payment timed out. Order saved as awaiting payment.'
                    );
                } catch (ValidationException) {
                    // Keep the session auditable even if stock was depleted.
                }
            }

            $hasTransactions = BakongTransaction::where('checkout_session_id', $locked->id)->exists();
            $allSuccessful = $hasTransactions
                && ! BakongTransaction::where('checkout_session_id', $locked->id)
                    ->where('payment_status', '!=', 'successful')
                    ->exists();

            $locked->update(['status' => $allSuccessful ? 'completed' : 'timed_out']);

            return true;
        });
    }

    protected function settleCheckoutSessionAfterExpiry(int $sessionId): void
    {
        $session = CheckoutSession::lockForUpdate()->find($sessionId);
        if (! $session || $session->status !== 'pending') {
            return;
        }

        $hasPendingTransactions = BakongTransaction::where('checkout_session_id', $session->id)
            ->where('payment_status', 'pending')
            ->exists();

        if ($hasPendingTransactions) {
            return;
        }

        $hasTransactions = BakongTransaction::where('checkout_session_id', $session->id)->exists();
        $allSuccessful = $hasTransactions
            && ! BakongTransaction::where('checkout_session_id', $session->id)
                ->where('payment_status', '!=', 'successful')
                ->exists();

        $session->update(['status' => $allSuccessful ? 'completed' : 'timed_out']);
    }
}
