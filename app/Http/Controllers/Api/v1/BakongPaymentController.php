<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\BakongTransaction;
use App\Models\CheckoutSession;
use App\Models\OrderStatusHistory;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BakongPaymentController extends Controller
{
    public function __construct(
        protected BakongVerificationService $verificationService,
        protected BakongTransactionService $transactionService
    ) {}

    /**
     * Check payment status of a Bakong transaction by bill number or MD5.
     */
    public function checkStatus(string $billNumberOrMd5): JsonResponse
    {
        $transaction = BakongTransaction::where('bill_number', $billNumberOrMd5)
            ->orWhere('qr_md5', $billNumberOrMd5)
            ->with(['store.bakongAccount', 'childOrder', 'parentOrder'])
            ->firstOrFail();

        // If already successful, return immediately
        if ($transaction->payment_status === 'successful') {
            return $this->successResponse(
                $this->buildSuccessPayload($transaction),
                'Payment already verified and paid.'
            );
        }

        // If already expired in DB, return awaiting-payment timeout state with 0 external Bakong API calls.
        if ($transaction->payment_status === 'expired') {
            return $this->errorResponse('Payment timed out. Your order is saved as awaiting payment.', [
                'payment_status' => 'expired',
                'order_number' => $transaction->childOrder?->order_number,
                'parent_order_number' => $transaction->parentOrder?->order_number,
                'order_status' => $transaction->parentOrder?->status ?? 'pending',
                'order_payment_status' => $transaction->parentOrder?->payment_status ?? 'pending',
            ], 410);
        }

        if ($transaction->payment_status === 'failed') {
            return $this->errorResponse('This payment request was cancelled.', [
                'payment_status' => 'failed',
                'order_status' => $transaction->parentOrder?->status ?? 'cancelled',
            ], 410);
        }

        // Always perform live verification against Bakong Open API BEFORE marking expired
        // so payments completed right near the countdown timer still confirm cleanly.
        $isPastExpiry = $transaction->expires_at && now()->gt($transaction->expires_at);
        $verification = $this->verificationService->verifyTransaction($transaction, $isPastExpiry);

        if ($verification && ! empty($verification['verified'])) {
            $this->transactionService->markAsSuccessful($transaction, $verification);
            $transaction->refresh()->load(['store.bakongAccount', 'childOrder', 'parentOrder']);

            return $this->successResponse(
                $this->buildSuccessPayload($transaction, $verification),
                'Payment verified successfully.'
            );
        }

        // If still unpaid and past expiration, mark QR expired and save order as awaiting payment (pending)
        if ($transaction->expires_at && now()->gt($transaction->expires_at)) {
            $transaction->update(['payment_status' => 'expired']);

            // If this was a deferred checkout session, materialize it now as Pending / Awaiting Payment
            if (! $transaction->child_order_id && $transaction->checkout_session_id) {
                $session = CheckoutSession::find($transaction->checkout_session_id);
                if ($session && $session->status === 'pending') {
                    app(OrderService::class)->materializeCheckoutSession(
                        $session,
                        'Payment timed out. Order saved as awaiting payment.'
                    );
                    $session->update(['status' => 'timed_out']);
                    $transaction->refresh()->load(['childOrder', 'parentOrder']);
                }
            }

            if ($transaction->childOrder && $transaction->childOrder->payment_status !== 'paid' && $transaction->childOrder->status !== 'cancelled') {
                $transaction->childOrder->update([
                    'status' => 'pending',
                    'payment_status' => 'pending',
                ]);
                OrderStatusHistory::create([
                    'order_id' => $transaction->childOrder->id,
                    'status' => 'pending',
                    'notes' => "KHQR ({$transaction->bill_number}) timed out. Order remains awaiting payment.",
                ]);
            }

            if ($transaction->parentOrder && $transaction->parentOrder->payment_status !== 'paid' && $transaction->parentOrder->status !== 'cancelled') {
                $transaction->parentOrder->update([
                    'status' => 'pending',
                    'payment_status' => 'pending',
                ]);
                OrderStatusHistory::create([
                    'order_id' => $transaction->parentOrder->id,
                    'status' => 'pending',
                    'notes' => 'Payment timed out. Order saved as awaiting payment.',
                ]);
            }

            return $this->errorResponse('Payment timed out. Your order is saved as awaiting payment.', [
                'payment_status' => 'expired',
                'order_number' => $transaction->childOrder?->order_number,
                'parent_order_number' => $transaction->parentOrder?->order_number,
                'order_status' => 'pending',
                'order_payment_status' => 'pending',
            ], 410);
        }

        return $this->successResponse([
            'payment_status' => 'pending',
            'amount' => (float) $transaction->amount,
            'currency' => $transaction->currency,
            'expires_at' => $transaction->expires_at,
            'seconds_remaining' => max(0, now()->diffInSeconds($transaction->expires_at, false)),
        ], 'Waiting for payment confirmation...');
    }

    /**
     * Build a structured Bakong payment receipt payload for confirmed transactions.
     *
     * @param  array<string, mixed>|null  $verification
     * @return array<string, mixed>
     */
    protected function buildSuccessPayload(BakongTransaction $transaction, ?array $verification = null): array
    {
        $raw = is_array($transaction->raw_response) ? $transaction->raw_response : [];
        $rawData = isset($raw['data']) && is_array($raw['data']) ? $raw['data'] : $raw;

        $hash = $transaction->bakong_hash
            ?: ($verification['hash'] ?? $rawData['hash'] ?? null);
        $fromAccountId = $verification['from_account_id']
            ?? $rawData['fromAccountId']
            ?? null;
        $toAccountId = $verification['to_account_id']
            ?? $rawData['toAccountId']
            ?? $transaction->store?->bakongAccount?->bakong_account_id
            ?? null;
        $merchantName = $transaction->store?->bakongAccount?->merchant_name
            ?: $transaction->store?->name;
        $payerName = $transaction->parentOrder?->customer_name
            ?: $transaction->childOrder?->customer_name;

        return [
            'payment_status' => 'successful',
            'amount' => (float) $transaction->amount,
            'currency' => $transaction->currency,
            'verified_at' => $transaction->verified_at ?? now(),
            'hash' => $hash,
            'bill_number' => $transaction->bill_number,
            'transaction_reference' => $transaction->transaction_reference,
            'from_account_id' => $fromAccountId,
            'to_account_id' => $toAccountId,
            'merchant_name' => $merchantName,
            'payer_name' => $payerName,
            'order_number' => $transaction->childOrder?->order_number,
            'parent_order_number' => $transaction->parentOrder?->order_number,
            'parent_order_status' => $transaction->parentOrder?->payment_status,
        ];
    }

    /**
     * Webhook or callback notification endpoint from Bakong.
     */
    public function webhook(Request $request): JsonResponse
    {
        $md5 = $request->input('md5') ?? $request->input('data.md5') ?? $request->input('hash');

        if (empty($md5)) {
            return $this->errorResponse('Missing transaction hash or md5.', null, 422);
        }

        $transaction = BakongTransaction::where('qr_md5', $md5)
            ->orWhere('bakong_hash', $md5)
            ->first();

        if (! $transaction) {
            return $this->errorResponse('Transaction not found.', null, 404);
        }

        $verification = $this->verificationService->verifyTransaction($transaction);
        if ($verification && ! empty($verification['verified'])) {
            $this->transactionService->markAsSuccessful($transaction, $verification);

            return $this->successResponse(null, 'Webhook processed. Payment verified.');
        }

        return $this->successResponse(null, 'Webhook received.');
    }
}
