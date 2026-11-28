<?php

namespace App\Services\Acleda;

use App\Models\AcledaTransaction;
use App\Models\BakongTransaction;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Bakong\BakongKhqrService;
use App\Services\Bakong\BakongService;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use App\Services\Commission\CommissionService;
use App\Services\Notification\TelegramNotificationService;
use App\Services\Order\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AcledaPaymentService
{
    public function __construct(
        protected BakongService $bakongService,
        protected BakongKhqrService $bakongKhqrService,
        protected BakongVerificationService $bakongVerificationService,
        protected BakongTransactionService $bakongTransactionService,
        protected CommissionService $commissionService,
        protected TelegramNotificationService $notificationService
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('acleda.enabled', true);
    }

    public function hasGatewayCredentials(): bool
    {
        return ! empty(config('acleda.api_base_url'))
            && ! empty(config('acleda.merchant_id'));
    }

    /**
     * Create an ACLEDA payment transaction and generate a mobile deeplink + fallback KHQR string.
     *
     * @param  array{
     *     order_id: string|int,
     *     amount: float|int|string,
     *     currency: string,
     *     bill_number?: string|null,
     *     checkout_session_token?: string|null,
     *     return_url?: string|null,
     *     return_deeplink?: string|null
     * }  $payload
     */
    public function createPayment(array $payload, ?User $user = null): AcledaTransaction
    {
        if (! $this->isEnabled()) {
            throw ValidationException::withMessages([
                'payment' => ['ACLEDA Bank payment is currently unavailable.'],
            ]);
        }

        $orderRef = trim((string) $payload['order_id']);
        $requestedCurrency = strtoupper(trim((string) ($payload['currency'] ?? 'USD')));
        $requestedAmount = $requestedCurrency === 'KHR'
            ? (float) round((float) $payload['amount'], 0)
            : (float) round((float) $payload['amount'], 2);

        // Resolve linked Kova records (BakongTransaction / Order / CheckoutSession) when available
        $resolved = $this->resolveLinkedEntities(
            $orderRef,
            $payload['bill_number'] ?? null,
            $payload['checkout_session_token'] ?? null,
            $user
        );

        /** @var BakongTransaction|null $bakongTx */
        $bakongTx = $resolved['bakong_transaction'];
        /** @var Order|null $parentOrder */
        $parentOrder = $resolved['parent_order'];
        /** @var Order|null $childOrder */
        $childOrder = $resolved['child_order'];
        /** @var CheckoutSession|null $checkoutSession */
        $checkoutSession = $resolved['checkout_session'];

        // Prevent creating duplicate payments for already-paid orders or transactions
        if ($bakongTx && $bakongTx->payment_status === 'successful') {
            throw ValidationException::withMessages([
                'order_id' => ['This order has already been paid.'],
            ]);
        }
        if ($childOrder && $childOrder->payment_status === 'paid') {
            throw ValidationException::withMessages([
                'order_id' => ['This order has already been paid.'],
            ]);
        }
        if ($parentOrder && ! $childOrder && $parentOrder->payment_status === 'paid') {
            throw ValidationException::withMessages([
                'order_id' => ['This order has already been paid.'],
            ]);
        }

        // Enforce server-side authoritative amount & currency whenever linked to a Kova DB record
        $currency = $requestedCurrency;
        $amount = $requestedAmount;
        if ($bakongTx) {
            $currency = strtoupper((string) ($bakongTx->currency ?: 'USD'));
            $amount = $currency === 'KHR'
                ? (float) round((float) $bakongTx->amount, 0)
                : (float) round((float) $bakongTx->amount, 2);
        } elseif ($childOrder) {
            $currency = strtoupper((string) ($childOrder->currency ?: 'USD'));
            $amount = $currency === 'KHR'
                ? (float) round((float) $childOrder->total_amount, 0)
                : (float) round((float) $childOrder->total_amount, 2);
        } elseif ($parentOrder) {
            $currency = strtoupper((string) ($parentOrder->currency ?: 'USD'));
            $amount = $currency === 'KHR'
                ? (float) round((float) $parentOrder->total_amount, 0)
                : (float) round((float) $parentOrder->total_amount, 2);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'amount' => ['Payment amount must be greater than zero.'],
            ]);
        }

        // Reuse an active pending ACLEDA transaction for the same Bakong KHQR so retries don't burn API quota
        if ($bakongTx) {
            $existingActive = AcledaTransaction::where('bakong_transaction_id', $bakongTx->id)
                ->where('status', 'pending')
                ->where('expires_at', '>', now())
                ->latest('id')
                ->first();
            if ($existingActive) {
                return $existingActive->load(['bakongTransaction', 'childOrder', 'parentOrder', 'store']);
            }
        }

        $transactionId = 'ACL-'.now()->format('YmdHis').'-'.strtoupper(Str::random(8));
        $expirationMinutes = max(5, (int) config('acleda.expiration_minutes', 15));
        $expiresAt = $bakongTx?->expires_at && $bakongTx->expires_at->isFuture()
            ? $bakongTx->expires_at
            : now()->addMinutes($expirationMinutes);

        $baseReturnUrl = trim((string) ($payload['return_url'] ?? config('acleda.return_url')));
        $returnUrl = $this->appendQueryParams($baseReturnUrl, [
            'transaction_id' => $transactionId,
            'order_id' => $orderRef,
        ]);

        $configuredReturnDeeplink = trim((string) ($payload['return_deeplink'] ?? config('acleda.return_deeplink', '')));
        $returnDeeplink = $configuredReturnDeeplink !== ''
            ? $this->appendQueryParams($configuredReturnDeeplink, [
                'transaction_id' => $transactionId,
                'order_id' => $orderRef,
            ])
            : $returnUrl;

        $callbackUrl = trim((string) config('acleda.callback_url'));

        // Fallback KHQR string from linked Bakong transaction if available
        $fallbackQrString = $bakongTx?->khqr_payload;
        if (! $fallbackQrString && $childOrder && $parentOrder) {
            try {
                $generatedBakongTx = $this->bakongKhqrService->generateForChildOrder($childOrder, $parentOrder);
                $bakongTx = $generatedBakongTx;
                $fallbackQrString = $generatedBakongTx->khqr_payload;
            } catch (\Throwable $e) {
                Log::info('Skipped fallback KHQR generation for ACLEDA payment: '.$e->getMessage(), [
                    'order_reference' => $orderRef,
                ]);
            }
        }

        $gatewayTransactionId = null;
        $gatewayMode = 'scheme_fallback';
        $deeplink = '';
        $qrString = $fallbackQrString;
        $gatewayRequestSanitized = null;
        $gatewayResponse = null;

        $deeplinkMode = strtolower(trim((string) config('acleda.deeplink_mode', 'acleda')));

        if ($this->hasGatewayCredentials() && $deeplinkMode !== 'bakong') {
            $gatewayResult = $this->requestAcledaGatewayCreate(
                transactionId: $transactionId,
                orderReference: $orderRef,
                amount: $amount,
                currency: $currency,
                returnUrl: $returnUrl,
                returnDeeplink: $returnDeeplink,
                callbackUrl: $callbackUrl
            );

            $gatewayMode = 'xpay';
            $gatewayTransactionId = $gatewayResult['gateway_transaction_id'];
            $deeplink = $gatewayResult['deeplink'];
            $qrString = $gatewayResult['qr_string'] ?: $fallbackQrString;
            $gatewayRequestSanitized = $gatewayResult['request'];
            $gatewayResponse = $gatewayResult['response'];
        } elseif ($deeplinkMode === 'bakong') {
            // Explicit Bakong app mode: request NBC Bakong Open API Universal Link (POST /v1/generate_deeplink_by_qr)
            $bakongDeeplink = null;
            if (! empty($qrString)) {
                $store = $bakongTx?->store ?? $childOrder?->store;
                $storeLogo = is_string($store?->logo) && str_starts_with(trim($store->logo), 'https://')
                    ? trim($store->logo)
                    : (string) config('acleda.app_icon_url');
                $appName = trim((string) ($store?->name ?: config('acleda.app_name', 'Kova')));

                $bakongToken = $this->bakongService->resolveEffectiveToken($store?->bakongAccount);
                $bakongDeeplink = $this->bakongService->generateDeeplinkByQr(
                    $qrString,
                    [
                        'appIconUrl' => $storeLogo,
                        'appName' => $appName,
                        'appDeepLinkCallback' => $returnDeeplink,
                    ],
                    $bakongToken
                );
            }

            if ($bakongDeeplink && ! empty($bakongDeeplink['shortLink'])) {
                $gatewayMode = 'bakong_deeplink';
                $deeplink = $bakongDeeplink['shortLink'];
                $gatewayRequestSanitized = [
                    'mode' => 'bakong_deeplink',
                    'transaction_id' => $transactionId,
                    'order_id' => $orderRef,
                    'amount' => $amount,
                    'currency' => $currency,
                    'return_url' => $returnUrl,
                    'return_deeplink' => $returnDeeplink,
                ];
                $gatewayResponse = $bakongDeeplink['raw'];
            } else {
                $deeplink = $this->buildFallbackAcledaDeeplink(
                    transactionId: $transactionId,
                    orderReference: $orderRef,
                    amount: $amount,
                    currency: $currency,
                    qrString: $qrString,
                    returnUrl: $returnDeeplink
                );
                $gatewayRequestSanitized = [
                    'mode' => 'scheme_fallback',
                    'transaction_id' => $transactionId,
                    'order_id' => $orderRef,
                    'amount' => $amount,
                    'currency' => $currency,
                    'return_url' => $returnUrl,
                    'return_deeplink' => $returnDeeplink,
                    'callback_url' => $callbackUrl,
                ];
            }
        } else {
            // ACLEDA mode without XPay credentials: use configurable ACLEDA Mobile URL scheme
            // (never silently redirect an ACLEDA button to the Bakong app).
            $deeplink = $this->buildFallbackAcledaDeeplink(
                transactionId: $transactionId,
                orderReference: $orderRef,
                amount: $amount,
                currency: $currency,
                qrString: $qrString,
                returnUrl: $returnDeeplink
            );
            $gatewayRequestSanitized = [
                'mode' => 'scheme_fallback',
                'transaction_id' => $transactionId,
                'order_id' => $orderRef,
                'amount' => $amount,
                'currency' => $currency,
                'return_url' => $returnUrl,
                'return_deeplink' => $returnDeeplink,
                'callback_url' => $callbackUrl,
            ];
        }

        return AcledaTransaction::create([
            'user_id' => $user?->id ?? $parentOrder?->user_id ?? $childOrder?->user_id ?? $checkoutSession?->user_id,
            'store_id' => $bakongTx?->store_id ?? $childOrder?->store_id,
            'parent_order_id' => $parentOrder?->id ?? $bakongTx?->parent_order_id,
            'child_order_id' => $childOrder?->id ?? $bakongTx?->child_order_id,
            'checkout_session_id' => $checkoutSession?->id ?? $bakongTx?->checkout_session_id,
            'bakong_transaction_id' => $bakongTx?->id,
            'order_reference' => $orderRef,
            'transaction_id' => $transactionId,
            'gateway_transaction_id' => $gatewayTransactionId,
            'gateway_mode' => $gatewayMode,
            'amount' => $amount,
            'currency' => $currency,
            'deeplink' => $deeplink,
            'qr_string' => $qrString,
            'return_url' => $returnUrl,
            'callback_url' => $callbackUrl,
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'gateway_request' => $gatewayRequestSanitized,
            'gateway_response' => $gatewayResponse,
        ]);
    }

    /**
     * Call the official ACLEDA XPay / Payment Gateway API to create a transaction.
     *
     * @return array{
     *     gateway_transaction_id: string|null,
     *     deeplink: string,
     *     qr_string: string|null,
     *     request: array<string, mixed>,
     *     response: array<string, mixed>
     * }
     */
    protected function requestAcledaGatewayCreate(
        string $transactionId,
        string $orderReference,
        float $amount,
        string $currency,
        string $returnUrl,
        string $returnDeeplink,
        string $callbackUrl
    ): array {
        $baseUrl = rtrim((string) config('acleda.api_base_url'), '/');
        $endpoint = '/'.ltrim((string) config('acleda.create_endpoint', '/XPAY/v1/payments/create'), '/');
        $url = $baseUrl.$endpoint;

        $timestamp = now()->toIso8601String();
        $formattedAmount = $currency === 'KHR'
            ? (string) (int) round($amount)
            : number_format($amount, 2, '.', '');

        $requestBody = [
            'merchant_id' => (string) config('acleda.merchant_id'),
            'login_id' => (string) config('acleda.login_id'),
            'password' => (string) config('acleda.password'),
            'transaction_id' => $transactionId,
            'order_id' => $orderReference,
            'amount' => $formattedAmount,
            'currency' => $currency,
            'return_url' => $returnUrl,
            'return_deeplink' => $returnDeeplink,
            'callback_url' => $callbackUrl,
            'timestamp' => $timestamp,
        ];

        $signature = $this->generatePayloadSignature([
            'merchant_id' => $requestBody['merchant_id'],
            'transaction_id' => $transactionId,
            'order_id' => $orderReference,
            'amount' => $formattedAmount,
            'currency' => $currency,
            'timestamp' => $timestamp,
        ]);

        if ($signature !== '') {
            $requestBody['signature'] = $signature;
        }

        $sanitizedRequest = $requestBody;
        unset($sanitizedRequest['password']);

        try {
            $http = Http::timeout((int) config('acleda.timeout', 30))
                ->acceptJson()
                ->withHeaders(array_filter([
                    'User-Agent' => 'KovaMarketplace/1.0',
                    config('acleda.webhook_signature_header', 'X-Acleda-Signature') => $signature ?: null,
                ]));

            $response = $http->post($url, $requestBody);
            $json = $response->json();

            if (! $response->successful() || ! is_array($json)) {
                Log::error('ACLEDA gateway create payment failed', [
                    'status' => $response->status(),
                    'url' => $url,
                    'transaction_id' => $transactionId,
                    'body' => Str::limit($response->body(), 500),
                ]);

                throw ValidationException::withMessages([
                    'payment' => ['Unable to initiate ACLEDA Bank payment right now. Please try again or scan the KHQR code.'],
                ]);
            }

            $data = isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;

            $deeplink = (string) (
                $data['deeplink']
                ?? $data['deepLink']
                ?? $data['app_deeplink']
                ?? $data['payment_deeplink']
                ?? $data['payment_url']
                ?? $data['redirect_url']
                ?? ''
            );

            $qrString = isset($data['qr_string']) || isset($data['qrString']) || isset($data['khqr']) || isset($data['qr'])
                ? (string) ($data['qr_string'] ?? $data['qrString'] ?? $data['khqr'] ?? $data['qr'])
                : null;

            $gatewayTxId = isset($data['transaction_id']) || isset($data['transactionId']) || isset($data['paymentTokenId']) || isset($data['sessionid'])
                ? (string) ($data['transaction_id'] ?? $data['transactionId'] ?? $data['paymentTokenId'] ?? $data['sessionid'])
                : null;

            if ($deeplink === '') {
                $deeplink = $this->buildFallbackAcledaDeeplink(
                    transactionId: $gatewayTxId ?: $transactionId,
                    orderReference: $orderReference,
                    amount: $amount,
                    currency: $currency,
                    qrString: $qrString,
                    returnUrl: $returnDeeplink
                );
            }

            return [
                'gateway_transaction_id' => $gatewayTxId,
                'deeplink' => $deeplink,
                'qr_string' => $qrString,
                'request' => $sanitizedRequest,
                'response' => $json,
            ];
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('ACLEDA gateway connection exception: '.$e->getMessage(), [
                'url' => $url,
                'transaction_id' => $transactionId,
            ]);

            throw ValidationException::withMessages([
                'payment' => ['Could not reach ACLEDA Bank payment gateway. Please try again or pay using KHQR.'],
            ]);
        }
    }

    /**
     * Build a configurable ACLEDA Mobile custom URL scheme deeplink.
     */
    protected function buildFallbackAcledaDeeplink(
        string $transactionId,
        string $orderReference,
        float $amount,
        string $currency,
        ?string $qrString,
        string $returnUrl
    ): string {
        $formattedAmount = $currency === 'KHR'
            ? (string) (int) round($amount)
            : number_format($amount, 2, '.', '');

        $template = trim((string) config('acleda.deeplink_template', ''));
        if ($template !== '') {
            return strtr($template, [
                '{transaction_id}' => rawurlencode($transactionId),
                '{order_id}' => rawurlencode($orderReference),
                '{amount}' => rawurlencode($formattedAmount),
                '{currency}' => rawurlencode($currency),
                '{qr}' => rawurlencode((string) ($qrString ?? '')),
                '{return_url}' => rawurlencode($returnUrl),
            ]);
        }

        $scheme = trim((string) config('acleda.deeplink_scheme', 'acledamobile://'));
        if ($scheme === '') {
            $scheme = 'acledamobile://';
        }
        if (! str_contains($scheme, '://')) {
            $scheme .= '://';
        }

        $query = http_build_query(array_filter([
            'action' => 'pay',
            'transaction_id' => $transactionId,
            'order_id' => $orderReference,
            'amount' => $formattedAmount,
            'currency' => $currency,
            'qrcode' => $qrString ?: null,
            'return_url' => $returnUrl ?: null,
        ], fn ($v) => $v !== null && $v !== ''));

        $base = str_ends_with($scheme, '://')
            ? $scheme.'pay'
            : rtrim($scheme, '/').'/pay';

        return $base.'?'.$query;
    }

    /**
     * Verify ACLEDA webhook signature using constant-time HMAC-SHA256 comparison.
     */
    public function verifyWebhookSignature(Request $request): bool
    {
        $secret = trim((string) config('acleda.signature_secret', ''));
        if ($secret === '') {
            Log::warning('ACLEDA webhook rejected: ACLEDA_SIGNATURE_SECRET is not configured.');

            return false;
        }

        $headerName = (string) config('acleda.webhook_signature_header', 'X-Acleda-Signature');
        $provided = trim((string) (
            $request->header($headerName)
            ?? $request->header('X-Signature')
            ?? $request->input('signature')
            ?? $request->input('hash')
            ?? ''
        ));

        if ($provided === '') {
            return false;
        }

        // Strip optional "sha256=" prefix
        if (str_starts_with(strtolower($provided), 'sha256=')) {
            $provided = substr($provided, 7);
        }

        // 1. Check HMAC-SHA256 over the exact raw request body
        $rawBody = (string) $request->getContent();
        $expectedRawHex = hash_hmac('sha256', $rawBody, $secret);
        $expectedRawBase64 = base64_encode(hash_hmac('sha256', $rawBody, $secret, true));

        if (hash_equals($expectedRawHex, strtolower($provided)) || hash_equals($expectedRawBase64, $provided)) {
            return true;
        }

        // 2. Check canonical field-order HMAC-SHA256 (common in Cambodian bank gateways)
        $canonicalFields = [
            'transaction_id' => (string) ($request->input('transaction_id') ?? $request->input('transactionId') ?? ''),
            'order_id' => (string) ($request->input('order_id') ?? $request->input('orderId') ?? ''),
            'amount' => (string) ($request->input('amount') ?? ''),
            'currency' => strtoupper((string) ($request->input('currency') ?? '')),
            'status' => strtoupper((string) ($request->input('status') ?? $request->input('result_code') ?? '')),
        ];

        $canonicalString = implode('|', $canonicalFields);
        $expectedCanonicalHex = hash_hmac('sha256', $canonicalString, $secret);
        $expectedCanonicalBase64 = base64_encode(hash_hmac('sha256', $canonicalString, $secret, true));

        return hash_equals($expectedCanonicalHex, strtolower($provided))
            || hash_equals($expectedCanonicalBase64, $provided);
    }

    /**
     * Process a verified ACLEDA webhook payload and update payment/order state idempotently.
     *
     * @param  array<string, mixed>  $payload
     */
    public function processWebhook(array $payload): AcledaTransaction
    {
        $txId = trim((string) (
            $payload['transaction_id']
            ?? $payload['transactionId']
            ?? $payload['paymentTokenId']
            ?? ''
        ));

        if ($txId === '') {
            throw ValidationException::withMessages([
                'transaction_id' => ['Missing transaction_id in webhook payload.'],
            ]);
        }

        $transaction = AcledaTransaction::where('transaction_id', $txId)
            ->orWhere('gateway_transaction_id', $txId)
            ->firstOrFail();

        // Validate amount & currency if provided in webhook to block tampered/partial payloads
        if (isset($payload['amount']) && is_numeric($payload['amount'])) {
            $paidAmount = (float) $payload['amount'];
            $expectedAmount = (float) $transaction->amount;
            if (abs($paidAmount - $expectedAmount) > 0.01) {
                Log::warning('ACLEDA webhook amount mismatch', [
                    'transaction_id' => $transaction->transaction_id,
                    'expected' => $expectedAmount,
                    'received' => $paidAmount,
                ]);
                throw ValidationException::withMessages([
                    'amount' => ['Webhook amount does not match transaction amount.'],
                ]);
            }
        }

        if (! empty($payload['currency'])) {
            $paidCurrency = strtoupper(trim((string) $payload['currency']));
            if ($paidCurrency !== strtoupper((string) $transaction->currency)) {
                Log::warning('ACLEDA webhook currency mismatch', [
                    'transaction_id' => $transaction->transaction_id,
                    'expected' => $transaction->currency,
                    'received' => $paidCurrency,
                ]);
                throw ValidationException::withMessages([
                    'currency' => ['Webhook currency does not match transaction currency.'],
                ]);
            }
        }

        $normalizedStatus = $this->normalizeGatewayStatus(
            $payload['status'] ?? $payload['payment_status'] ?? $payload['result_code'] ?? ''
        );

        if ($normalizedStatus === 'successful') {
            return $this->markAsSuccessful($transaction, $payload, true);
        }

        if ($normalizedStatus === 'failed' || $normalizedStatus === 'expired') {
            $reason = (string) ($payload['message'] ?? $payload['failure_reason'] ?? $payload['error_message'] ?? 'Payment was not completed in ACLEDA Mobile.');

            return $this->markAsFailed($transaction, $normalizedStatus, $reason, $payload);
        }

        $transaction->update(['webhook_payload' => $payload]);

        return $transaction->refresh();
    }

    /**
     * Check live payment status by transaction_id (polled by frontend after user returns from ACLEDA Mobile).
     * Never trusts client return flags; only confirms via database record, ACLEDA status API, or Bakong verification.
     */
    public function checkStatus(string $transactionId): AcledaTransaction
    {
        $transaction = AcledaTransaction::where('transaction_id', $transactionId)
            ->orWhere('gateway_transaction_id', $transactionId)
            ->with(['bakongTransaction.store.bakongAccount', 'childOrder', 'parentOrder', 'store'])
            ->firstOrFail();

        // Already finalized in DB — return immediately
        if (in_array($transaction->status, ['successful', 'failed', 'expired'], true)) {
            return $transaction;
        }

        $isPastExpiry = $transaction->expires_at && now()->gt($transaction->expires_at);

        // 1. If linked to a Bakong KHQR transaction, check live NBC Bakong verification first
        if ($transaction->bakongTransaction) {
            if ($transaction->bakongTransaction->payment_status === 'successful') {
                return $this->markAsSuccessful($transaction, [
                    'source' => 'bakong_db',
                    'hash' => $transaction->bakongTransaction->bakong_hash,
                    'raw' => $transaction->bakongTransaction->raw_response,
                ]);
            }

            $bakongVerification = $this->bakongVerificationService->verifyTransaction(
                $transaction->bakongTransaction,
                $isPastExpiry
            );

            if ($bakongVerification && ! empty($bakongVerification['verified'])) {
                return $this->markAsSuccessful($transaction, $bakongVerification);
            }
        }

        // 2. If official ACLEDA XPay credentials are configured, query ACLEDA Status API server-to-server
        if ($transaction->gateway_mode === 'xpay' && $this->hasGatewayCredentials()) {
            $remote = $this->queryAcledaGatewayStatus($transaction);
            if ($remote !== null) {
                $status = $this->normalizeGatewayStatus(
                    $remote['status'] ?? $remote['payment_status'] ?? $remote['result_code'] ?? ''
                );

                if ($status === 'successful') {
                    return $this->markAsSuccessful($transaction, $remote);
                }

                if ($status === 'failed' || $status === 'expired') {
                    $reason = (string) ($remote['message'] ?? $remote['failure_reason'] ?? 'ACLEDA payment failed or was cancelled.');

                    return $this->markAsFailed($transaction, $status, $reason, $remote);
                }
            }
        }

        // 3. Mark expired if past expiration and still unpaid
        if ($isPastExpiry) {
            $transaction->update([
                'status' => 'expired',
                'failure_reason' => 'Payment session expired before confirmation.',
            ]);

            if ($transaction->bakongTransaction && $transaction->bakongTransaction->payment_status === 'pending') {
                $transaction->bakongTransaction->update(['payment_status' => 'expired']);
                if (! $transaction->bakongTransaction->child_order_id && $transaction->bakongTransaction->checkout_session_id) {
                    $session = CheckoutSession::find($transaction->bakongTransaction->checkout_session_id);
                    if ($session && $session->status === 'pending') {
                        app(OrderService::class)->materializeCheckoutSession(
                            $session,
                            'ACLEDA payment timed out. Order saved as awaiting payment.'
                        );
                        $session->update(['status' => 'timed_out']);
                    }
                }
            }

            return $transaction->refresh()->load(['bakongTransaction', 'childOrder', 'parentOrder', 'store']);
        }

        return $transaction;
    }

    /**
     * Query the official ACLEDA Gateway Status API for server-side verification.
     *
     * @return array<string, mixed>|null
     */
    protected function queryAcledaGatewayStatus(AcledaTransaction $transaction): ?array
    {
        $baseUrl = rtrim((string) config('acleda.api_base_url'), '/');
        $endpoint = '/'.ltrim((string) config('acleda.status_endpoint', '/XPAY/v1/payments/status'), '/');
        $url = $baseUrl.$endpoint;

        $lookupId = $transaction->gateway_transaction_id ?: $transaction->transaction_id;
        $timestamp = now()->toIso8601String();
        $signature = $this->generatePayloadSignature([
            'merchant_id' => (string) config('acleda.merchant_id'),
            'transaction_id' => $lookupId,
            'timestamp' => $timestamp,
        ]);

        try {
            $response = Http::timeout((int) config('acleda.timeout', 30))
                ->acceptJson()
                ->withHeaders(array_filter([
                    'User-Agent' => 'KovaMarketplace/1.0',
                    config('acleda.webhook_signature_header', 'X-Acleda-Signature') => $signature ?: null,
                ]))
                ->post($url, array_filter([
                    'merchant_id' => (string) config('acleda.merchant_id'),
                    'login_id' => (string) config('acleda.login_id'),
                    'password' => (string) config('acleda.password'),
                    'transaction_id' => $lookupId,
                    'order_id' => $transaction->order_reference,
                    'timestamp' => $timestamp,
                    'signature' => $signature ?: null,
                ], fn ($v) => $v !== null && $v !== ''));

            if (! $response->successful()) {
                return null;
            }

            $json = $response->json();
            if (! is_array($json)) {
                return null;
            }

            return isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
        } catch (\Throwable $e) {
            Log::warning('ACLEDA status check request failed: '.$e->getMessage(), [
                'transaction_id' => $transaction->transaction_id,
            ]);

            return null;
        }
    }

    /**
     * Mark an ACLEDA transaction as paid and fulfill any linked Kova order/session idempotently.
     *
     * @param  array<string, mixed>  $verificationData
     */
    public function markAsSuccessful(
        AcledaTransaction $transaction,
        array $verificationData = [],
        bool $fromWebhook = false
    ): AcledaTransaction {
        return DB::transaction(function () use ($transaction, $verificationData, $fromWebhook): AcledaTransaction {
            $locked = AcledaTransaction::lockForUpdate()->findOrFail($transaction->id);
            if ($locked->status === 'successful') {
                return $locked->load(['bakongTransaction', 'childOrder', 'parentOrder', 'store']);
            }

            // 1. If linked to a BakongTransaction, reuse BakongTransactionService for unified
            // checkout session materialization, cart cleanup, commission, and notifications.
            if ($locked->bakong_transaction_id) {
                $bakongTx = BakongTransaction::find($locked->bakong_transaction_id);
                if ($bakongTx) {
                    $this->bakongTransactionService->markAsSuccessful($bakongTx, [
                        'verified' => true,
                        'hash' => $verificationData['hash']
                            ?? $verificationData['bank_reference']
                            ?? $verificationData['transaction_id']
                            ?? $locked->transaction_id,
                        'from_account_id' => $verificationData['from_account_id'] ?? 'acleda@aclb',
                        'to_account_id' => $verificationData['to_account_id'] ?? null,
                        'amount' => (float) $locked->amount,
                        'currency' => $locked->currency,
                        'raw' => $verificationData['raw'] ?? $verificationData,
                    ]);
                    $bakongTx->refresh();

                    $locked->parent_order_id = $locked->parent_order_id ?: $bakongTx->parent_order_id;
                    $locked->child_order_id = $locked->child_order_id ?: $bakongTx->child_order_id;
                }
            } else {
                // 2. Standalone or direct Order fulfillment (no BakongTransaction attached)
                $this->fulfillDirectOrder($locked, $verificationData);
            }

            $updateData = [
                'parent_order_id' => $locked->parent_order_id,
                'child_order_id' => $locked->child_order_id,
                'status' => 'successful',
                'failure_reason' => null,
                'paid_at' => $locked->paid_at ?? now(),
                'gateway_response' => $fromWebhook ? $locked->gateway_response : $verificationData,
            ];
            if ($fromWebhook) {
                $updateData['webhook_payload'] = $verificationData;
            }

            $locked->update($updateData);

            return $locked->refresh()->load(['bakongTransaction', 'childOrder', 'parentOrder', 'store']);
        });
    }

    /**
     * Mark an ACLEDA transaction as failed or expired without modifying an already paid order.
     *
     * @param  array<string, mixed>  $payload
     */
    public function markAsFailed(
        AcledaTransaction $transaction,
        string $status,
        string $reason,
        array $payload = []
    ): AcledaTransaction {
        return DB::transaction(function () use ($transaction, $status, $reason, $payload): AcledaTransaction {
            $locked = AcledaTransaction::lockForUpdate()->findOrFail($transaction->id);
            if ($locked->status === 'successful') {
                return $locked->load(['bakongTransaction', 'childOrder', 'parentOrder', 'store']);
            }

            $locked->update([
                'status' => $status === 'expired' ? 'expired' : 'failed',
                'failure_reason' => Str::limit($reason, 250),
                'webhook_payload' => ! empty($payload) ? $payload : $locked->webhook_payload,
            ]);

            return $locked->refresh()->load(['bakongTransaction', 'childOrder', 'parentOrder', 'store']);
        });
    }

    /**
     * Fulfill orders directly linked to an AcledaTransaction without a BakongTransaction.
     *
     * @param  array<string, mixed>  $verificationData
     */
    protected function fulfillDirectOrder(AcledaTransaction $transaction, array $verificationData): void
    {
        $childOrder = $transaction->child_order_id ? Order::find($transaction->child_order_id) : null;
        $parentOrder = $transaction->parent_order_id ? Order::find($transaction->parent_order_id) : null;

        if (! $parentOrder && $childOrder && $childOrder->parent_id) {
            $parentOrder = Order::find($childOrder->parent_id);
        }

        if ($parentOrder) {
            PaymentTransaction::firstOrCreate(
                ['transaction_reference' => $transaction->transaction_id],
                [
                    'store_id' => $transaction->store_id ?? $childOrder?->store_id,
                    'parent_order_id' => $parentOrder->id,
                    'child_order_id' => $childOrder?->id,
                    'transaction_type' => 'payment',
                    'payment_method' => 'acleda_xpay',
                    'amount' => $transaction->amount,
                    'currency' => $transaction->currency,
                    'status' => 'completed',
                    'gateway_response' => $verificationData,
                ]
            );
        }

        if ($childOrder && $childOrder->payment_status !== 'paid') {
            $childOrder->update([
                'payment_status' => 'paid',
                'status' => 'processing',
                'paid_at' => now(),
            ]);

            OrderStatusHistory::create([
                'order_id' => $childOrder->id,
                'status' => 'processing',
                'notes' => 'Payment verified via ACLEDA Bank (Ref: '.$transaction->transaction_id.')',
            ]);

            $this->commissionService->processCommissionForChildOrder($childOrder);
            $this->notificationService->notifyOrderPaid($childOrder);

            if ($parentOrder) {
                $allPaid = $parentOrder->children()
                    ->get()
                    ->every(fn ($c) => $c->id === $childOrder->id || $c->payment_status === 'paid');

                if ($allPaid) {
                    $parentOrder->update([
                        'payment_status' => 'paid',
                        'status' => 'processing',
                        'paid_at' => now(),
                    ]);
                    OrderStatusHistory::create([
                        'order_id' => $parentOrder->id,
                        'status' => 'processing',
                        'notes' => 'All store orders paid via ACLEDA Bank.',
                    ]);
                } else {
                    $parentOrder->update(['payment_status' => 'partially_paid']);
                }
            }
        } elseif ($parentOrder && ! $childOrder && $parentOrder->payment_status !== 'paid') {
            $parentOrder->update([
                'payment_status' => 'paid',
                'status' => 'processing',
                'paid_at' => now(),
            ]);

            OrderStatusHistory::create([
                'order_id' => $parentOrder->id,
                'status' => 'processing',
                'notes' => 'Payment verified via ACLEDA Bank (Ref: '.$transaction->transaction_id.')',
            ]);

            foreach ($parentOrder->children()->get() as $child) {
                if ($child->payment_status !== 'paid') {
                    $child->update([
                        'payment_status' => 'paid',
                        'status' => 'processing',
                        'paid_at' => now(),
                    ]);
                    OrderStatusHistory::create([
                        'order_id' => $child->id,
                        'status' => 'processing',
                        'notes' => 'Payment verified via ACLEDA Bank (Ref: '.$transaction->transaction_id.')',
                    ]);
                    $this->commissionService->processCommissionForChildOrder($child);
                    $this->notificationService->notifyOrderPaid($child);
                }
            }
        }
    }

    /**
     * Resolve linked Kova models while enforcing ownership for authenticated customers.
     *
     * @return array{
     *     bakong_transaction: BakongTransaction|null,
     *     parent_order: Order|null,
     *     child_order: Order|null,
     *     checkout_session: CheckoutSession|null
     * }
     */
    protected function resolveLinkedEntities(
        string $orderRef,
        ?string $billNumber,
        ?string $checkoutSessionToken,
        ?User $user
    ): array {
        $bakongTx = null;
        $parentOrder = null;
        $childOrder = null;
        $checkoutSession = null;

        if (! empty($checkoutSessionToken)) {
            $sessionQuery = CheckoutSession::where('session_token', trim($checkoutSessionToken));
            if ($user) {
                $sessionQuery->where('user_id', $user->id);
            }
            $checkoutSession = $sessionQuery->first();
        }

        $candidateBill = trim((string) ($billNumber ?: $orderRef));
        if ($candidateBill !== '') {
            $bakongTx = BakongTransaction::where('bill_number', $candidateBill)
                ->orWhere('qr_md5', $candidateBill)
                ->with(['parentOrder', 'childOrder', 'checkoutSession'])
                ->first();

            if ($bakongTx) {
                $ownerId = $bakongTx->parentOrder?->user_id
                    ?? $bakongTx->childOrder?->user_id
                    ?? $bakongTx->checkoutSession?->user_id;

                if ($user && $ownerId !== null && (int) $ownerId !== (int) $user->id) {
                    throw ValidationException::withMessages([
                        'order_id' => ['You do not have permission to pay for this transaction.'],
                    ]);
                }

                $parentOrder = $bakongTx->parentOrder;
                $childOrder = $bakongTx->childOrder;
                $checkoutSession = $checkoutSession ?: $bakongTx->checkoutSession;
            }
        }

        if (! $parentOrder && ! $childOrder && $orderRef !== '') {
            $normalized = ltrim($orderRef, '#');
            $orderQuery = Order::query()
                ->when(
                    ctype_digit($normalized),
                    fn ($q) => $q->where('id', (int) $normalized),
                    fn ($q) => $q->where('order_number', $normalized)
                );

            if ($user) {
                $orderQuery->where('user_id', $user->id);
            }

            $matchedOrder = $orderQuery->with(['parent', 'children.bakongTransaction', 'bakongTransaction'])->first();

            if ($matchedOrder) {
                if ($matchedOrder->isChild()) {
                    $childOrder = $matchedOrder;
                    $parentOrder = $matchedOrder->parent;
                    $bakongTx = $bakongTx ?: $matchedOrder->bakongTransaction;
                } else {
                    $parentOrder = $matchedOrder;
                    if ($matchedOrder->children->count() === 1) {
                        $childOrder = $matchedOrder->children->first();
                        $bakongTx = $bakongTx ?: $childOrder?->bakongTransaction;
                    }
                }
            }
        }

        return [
            'bakong_transaction' => $bakongTx,
            'parent_order' => $parentOrder,
            'child_order' => $childOrder,
            'checkout_session' => $checkoutSession,
        ];
    }

    /**
     * Format an AcledaTransaction into a clean API response payload.
     *
     * @return array<string, mixed>
     */
    public function formatTransactionResponse(AcledaTransaction $transaction): array
    {
        $transaction->loadMissing(['bakongTransaction.store.bakongAccount', 'childOrder', 'parentOrder', 'store']);

        return [
            'transaction_id' => $transaction->transaction_id,
            'gateway_transaction_id' => $transaction->gateway_transaction_id,
            'order_id' => $transaction->order_reference,
            'order_number' => $transaction->childOrder?->order_number,
            'parent_order_number' => $transaction->parentOrder?->order_number,
            'bill_number' => $transaction->bakongTransaction?->bill_number,
            'amount' => (float) $transaction->amount,
            'currency' => $transaction->currency,
            'status' => $transaction->status,
            'payment_status' => $transaction->status,
            'failure_reason' => $transaction->failure_reason,
            'deeplink' => $transaction->deeplink,
            'qr_string' => $transaction->qr_string,
            'return_url' => $transaction->return_url,
            'gateway_mode' => $transaction->gateway_mode,
            'paid_at' => $transaction->paid_at,
            'verified_at' => $transaction->paid_at ?? $transaction->bakongTransaction?->verified_at,
            'expires_at' => $transaction->expires_at,
            'seconds_remaining' => $transaction->expires_at
                ? max(0, now()->diffInSeconds($transaction->expires_at, false))
                : 0,
            'merchant_name' => $transaction->store?->name
                ?? $transaction->bakongTransaction?->store?->name
                ?? config('acleda.app_name', 'Kova'),
            'store_links' => [
                'ios' => config('acleda.ios_store_url'),
                'android' => config('acleda.android_store_url'),
            ],
        ];
    }

    /**
     * Generate an HMAC-SHA256 signature for outgoing ACLEDA gateway calls.
     *
     * @param  array<string, string>  $fields
     */
    protected function generatePayloadSignature(array $fields): string
    {
        $secret = trim((string) config('acleda.signature_secret', ''));
        if ($secret === '') {
            return '';
        }

        return hash_hmac('sha256', implode('|', $fields), $secret);
    }

    /**
     * Normalize varied bank gateway status codes into Kova canonical payment states.
     */
    protected function normalizeGatewayStatus(mixed $rawStatus): string
    {
        $value = strtoupper(trim((string) $rawStatus));

        return match ($value) {
            'SUCCESS', 'SUCCESSFUL', 'PAID', 'COMPLETED', 'APPROVED', 'SETTLED', '0', '00' => 'successful',
            'FAILED', 'FAIL', 'CANCELLED', 'CANCELED', 'DECLINED', 'REJECTED', 'ERROR' => 'failed',
            'EXPIRED', 'TIMEOUT', 'TIMED_OUT' => 'expired',
            default => 'pending',
        };
    }

    /**
     * Safely append query parameters to an HTTP(S) URL or custom app URL scheme.
     *
     * @param  array<string, string>  $params
     */
    protected function appendQueryParams(string $url, array $params): string
    {
        if ($url === '') {
            return '';
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($params);
    }
}
