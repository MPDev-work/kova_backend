<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\BakongTransaction;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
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
            ->with(['store', 'childOrder', 'parentOrder'])
            ->firstOrFail();

        // If already successful, return immediately
        if ($transaction->payment_status === 'successful') {
            return $this->successResponse([
                'payment_status' => 'successful',
                'amount' => (float) $transaction->amount,
                'currency' => $transaction->currency,
                'verified_at' => $transaction->verified_at,
                'order_number' => $transaction->childOrder?->order_number,
                'parent_order_status' => $transaction->parentOrder?->payment_status,
            ], 'Payment already verified and paid.');
        }

        // Always perform live verification against Bakong Open API BEFORE marking expired
        // so payments completed right near the countdown timer still confirm cleanly.
        $verification = $this->verificationService->verifyTransaction($transaction);

        if ($verification && ! empty($verification['verified'])) {
            $this->transactionService->markAsSuccessful($transaction, $verification);

            return $this->successResponse([
                'payment_status' => 'successful',
                'amount' => (float) $transaction->amount,
                'currency' => $transaction->currency,
                'verified_at' => now(),
                'hash' => $verification['hash'] ?? null,
                'order_number' => $transaction->childOrder?->order_number,
                'parent_order_status' => $transaction->parentOrder?->fresh()?->payment_status,
            ], 'Payment verified successfully.');
        }

        // If still unpaid and past expiration, mark expired
        if ($transaction->expires_at && now()->gt($transaction->expires_at)) {
            $transaction->update(['payment_status' => 'expired']);

            return $this->errorResponse('Payment request has expired. Please initiate checkout again.', [
                'payment_status' => 'expired',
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
