<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Models\BakongTransaction;
use App\Models\CheckoutSession;
use App\Models\OrderStatusHistory;
use App\Models\User;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Order\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class BakongPaymentController extends Controller
{
    public function __construct(
        protected BakongVerificationService $verificationService,
        protected BakongTransactionService $transactionService
    ) {}

    public function checkStatus(string $billNumberOrMd5, Request $request): JsonResponse
    {
        $viewer = $request->user('sanctum');

        $transaction = BakongTransaction::where('bill_number', $billNumberOrMd5)
            ->orWhere('qr_md5', $billNumberOrMd5)
            ->with(['store.bakongAccount', 'childOrder', 'parentOrder', 'checkoutSession'])
            ->firstOrFail();

        if ($transaction->payment_status === 'successful') {
            return $this->successResponse(
                $this->buildSuccessPayload($transaction, null, $viewer),
                'Payment already verified and paid.'
            );
        }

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

        $isPastExpiry = $transaction->expires_at && now()->gt($transaction->expires_at);
        $verification = $this->verificationService->verifyTransaction($transaction, $isPastExpiry);

        if ($verification && ! empty($verification['verified'])) {
            $this->transactionService->markAsSuccessful($transaction, $verification);
            $transaction->refresh()->load(['store.bakongAccount', 'childOrder', 'parentOrder', 'checkoutSession']);

            return $this->successResponse(
                $this->buildSuccessPayload($transaction, $verification, $viewer),
                'Payment verified successfully.'
            );
        }

        if ($transaction->expires_at && now()->gt($transaction->expires_at)) {
            $transaction->update(['payment_status' => 'expired']);

            if (! $transaction->child_order_id && $transaction->checkout_session_id) {
                $session = CheckoutSession::find($transaction->checkout_session_id);
                if ($session && $session->status === 'pending') {
                    try {
                        app(OrderService::class)->materializeCheckoutSession(
                            $session,
                            'Payment timed out. Order saved as awaiting payment.'
                        );
                        $session->update(['status' => 'timed_out']);
                        $transaction->refresh()->load(['childOrder', 'parentOrder']);
                    } catch (ValidationException) {
                        $session->update(['status' => 'timed_out']);
                    }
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

    protected function buildSuccessPayload(
        BakongTransaction $transaction,
        ?array $verification = null,
        ?User $viewer = null
    ): array {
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

        $canViewFullPii = $this->canViewFullPayerDetails($viewer, $transaction);

        return [
            'payment_status' => 'successful',
            'amount' => (float) $transaction->amount,
            'currency' => $transaction->currency,
            'verified_at' => $transaction->verified_at ?? now(),
            'hash' => $hash,
            'bill_number' => $transaction->bill_number,
            'transaction_reference' => $transaction->transaction_reference,
            'from_account_id' => $canViewFullPii ? $fromAccountId : $this->maskAccountId($fromAccountId),
            'to_account_id' => $toAccountId,
            'merchant_name' => $merchantName,
            'payer_name' => $canViewFullPii ? $payerName : $this->maskPayerName($payerName),
            'order_number' => $transaction->childOrder?->order_number,
            'parent_order_number' => $transaction->parentOrder?->order_number,
            'parent_order_status' => $transaction->parentOrder?->payment_status,
        ];
    }

    protected function canViewFullPayerDetails(?User $viewer, BakongTransaction $transaction): bool
    {
        if (! $viewer) {
            return false;
        }

        if ($viewer->isAdmin()) {
            return true;
        }

        $orderOwnerId = $transaction->parentOrder?->user_id
            ?? $transaction->childOrder?->user_id
            ?? $transaction->checkoutSession?->user_id;

        if ($orderOwnerId !== null && (int) $orderOwnerId === (int) $viewer->id) {
            return true;
        }

        $storeOwnerId = $transaction->store?->user_id;

        if ($storeOwnerId !== null && (int) $storeOwnerId === (int) $viewer->id) {
            return true;
        }

        return false;
    }

    protected function maskAccountId(?string $accountId): ?string
    {
        if ($accountId === null) {
            return null;
        }

        $trimmed = trim($accountId);
        if ($trimmed === '') {
            return $accountId;
        }

        if (str_contains($trimmed, '@')) {
            [$local, $domain] = explode('@', $trimmed, 2);
            $prefixLen = mb_strlen($local) <= 2 ? 1 : 2;
            $maskedLocal = ($local !== '' ? mb_substr($local, 0, $prefixLen) : '').'***';

            return $maskedLocal.'@'.$domain;
        }

        $prefixLen = mb_strlen($trimmed) <= 2 ? 1 : 2;

        return mb_substr($trimmed, 0, $prefixLen).'***';
    }

    protected function maskPayerName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $trimmed = trim($name);
        if ($trimmed === '') {
            return $name;
        }

        $parts = preg_split('/\s+/u', $trimmed) ?: [];
        $masked = array_map(
            fn (string $part): string => mb_substr($part, 0, 1).'***',
            array_filter($parts, fn (string $part): bool => $part !== '')
        );

        return implode(' ', $masked);
    }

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
