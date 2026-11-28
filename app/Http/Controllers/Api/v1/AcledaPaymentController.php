<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use App\Services\Acleda\AcledaPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AcledaPaymentController extends Controller
{
    public function __construct(
        protected AcledaPaymentService $acledaPaymentService
    ) {}

    /**
     * POST /api/payments/acleda/create (and /api/v1/payments/acleda/create)
     * Create an ACLEDA Bank payment and return the mobile deeplink, fallback KHQR string, and transaction_id.
     */
    public function create(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_id' => ['required', 'string', 'max:120'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['required', 'string', 'in:USD,KHR,usd,khr'],
            'bill_number' => ['nullable', 'string', 'max:64'],
            'checkout_session_token' => ['nullable', 'string', 'max:100'],
            'return_url' => ['nullable', 'url', 'max:500'],
            'return_deeplink' => ['nullable', 'string', 'max:500'],
        ]);

        $transaction = $this->acledaPaymentService->createPayment($validated, $request->user());

        return $this->createdResponse(
            $this->acledaPaymentService->formatTransactionResponse($transaction),
            'ACLEDA Bank payment initialized.'
        );
    }

    /**
     * GET /api/payments/acleda/status/{transaction_id} (and /api/v1/payments/acleda/status/{transaction_id})
     * Poll authoritative server-side payment status when returning from ACLEDA Mobile.
     */
    public function status(string $transactionId): JsonResponse
    {
        $transaction = $this->acledaPaymentService->checkStatus($transactionId);
        $payload = $this->acledaPaymentService->formatTransactionResponse($transaction);

        $message = match ($transaction->status) {
            'successful' => 'Payment verified successfully.',
            'failed' => $transaction->failure_reason ?: 'Payment failed.',
            'expired' => 'Payment timed out. Your order is saved as awaiting payment.',
            default => 'Waiting for ACLEDA Bank payment confirmation...',
        };

        return $this->successResponse($payload, $message);
    }

    /**
     * POST /api/payments/acleda/webhook (and /api/v1/payments/acleda/webhook)
     * Server-to-server ACLEDA Bank webhook handler with strict HMAC signature verification.
     */
    public function webhook(Request $request): JsonResponse
    {
        if (! $this->acledaPaymentService->verifyWebhookSignature($request)) {
            return $this->errorResponse('Invalid webhook signature.', null, 401);
        }

        $payload = $request->all();
        $transaction = $this->acledaPaymentService->processWebhook($payload);

        return $this->successResponse(
            $this->acledaPaymentService->formatTransactionResponse($transaction),
            'ACLEDA webhook processed.'
        );
    }
}
