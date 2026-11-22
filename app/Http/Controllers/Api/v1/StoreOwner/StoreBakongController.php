<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Store;
use App\Services\Bakong\BakongTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreBakongController extends Controller
{
    public function __construct(
        protected BakongTokenService $tokenService
    ) {}

    /**
     * Get store's Bakong connection status and configuration summary.
     */
    public function status(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $account = $store->bakongAccount;
        $config = $store->paymentConfiguration;

        $decrypted = $account?->getDecryptedToken();
        $maskedToken = null;
        if (is_string($decrypted) && strlen($decrypted) >= 12) {
            $maskedToken = substr($decrypted, 0, 8).'••••••••'.substr($decrypted, -6);
        } elseif (! empty($decrypted)) {
            $maskedToken = '••••••••';
        }

        return $this->successResponse([
            'is_connected' => $config?->is_connected ?? ($account?->connection_status === 'connected'),
            'is_enabled' => $config?->is_enabled ?? ($account?->connection_status === 'connected'),
            'connection_status' => $account?->connection_status ?? 'disconnected',
            'account' => $account ? [
                'bakong_account_id' => $account->bakong_account_id,
                'registered_email' => $account->registered_email,
                'merchant_name' => $account->merchant_name,
                'merchant_city' => $account->merchant_city,
                'merchant_category_code' => $account->merchant_category_code,
                'has_token' => ! empty($decrypted),
                'token_masked' => $maskedToken,
                'token_expires_at' => $account->token_expires_at,
                'last_checked_at' => $account->last_checked_at,
            ] : null,
        ]);
    }

    /**
     * Connect or update store Bakong API credentials.
     */
    public function connect(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $hasExistingToken = ! empty($store?->bakongAccount?->encrypted_token);

        $validated = $request->validate([
            'bakong_account_id' => ['required', 'string', 'max:32', 'regex:/^[a-zA-Z0-9._-]+@[a-zA-Z0-9._-]+$/'],
            'registered_email' => ['required', 'email', 'max:255'],
            'api_token' => [$hasExistingToken ? 'nullable' : 'required', 'string', 'min:10'],
            'merchant_name' => ['required', 'string', 'max:100'],
            'merchant_city' => ['nullable', 'string', 'max:50'],
            'merchant_category_code' => ['nullable', 'string', 'max:10'],
        ]);

        $account = $this->tokenService->connectStoreBakong(
            $store,
            $validated['bakong_account_id'],
            $validated['registered_email'],
            ! empty($validated['api_token']) ? $validated['api_token'] : null,
            $validated['merchant_name'],
            $validated['merchant_city'] ?? 'Phnom Penh',
            $validated['merchant_category_code'] ?? null
        );

        AuditLog::log('bakong_account_connected', BakongAccount::class, $account->id, $store->id, null, [
            'bakong_account_id' => $account->bakong_account_id,
            'email' => $account->registered_email,
        ], $request->user()->id);

        return $this->successResponse([
            'is_connected' => true,
            'connection_status' => $account->connection_status,
            'account_id' => $account->bakong_account_id,
            'merchant_name' => $account->merchant_name,
        ], 'Bakong credentials encrypted and connected successfully.');
    }

    /**
     * Disconnect Bakong from store.
     */
    public function disconnect(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $this->tokenService->disconnectStoreBakong($store);

        AuditLog::log('bakong_account_disconnected', Store::class, $store->id, $store->id, null, null, $request->user()->id);

        return $this->successResponse(null, 'Bakong payment method disconnected.');
    }

    /**
     * Enable or disable Bakong payments.
     */
    public function toggleStatus(Request $request): JsonResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);

        $store = $request->user()->store;
        $this->tokenService->togglePaymentStatus($store, (bool) $request->input('enabled'));

        return $this->successResponse([
            'is_enabled' => (bool) $request->input('enabled'),
        ], 'Bakong payment status updated.');
    }

    /**
     * Renew Bakong API token via official endpoint POST /v1/renew_token.
     */
    public function renewToken(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $account = $store->bakongAccount;

        if (! $account) {
            return $this->errorResponse('No Bakong account configured for this store.', null, 404);
        }

        $result = $this->tokenService->renewToken($account);

        return $result['success']
            ? $this->successResponse($result, $result['message'])
            : $this->errorResponse($result['message'], $result, 400);
    }

    /**
     * Health check of store Bakong connection.
     */
    public function healthCheck(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $account = $store->bakongAccount;

        if (! $account) {
            return $this->errorResponse('No Bakong account configured.', null, 404);
        }

        $result = $this->tokenService->checkConnectionHealth($account);

        return $this->successResponse($result, 'Bakong connection checked.');
    }

    /**
     * Store transaction history and statistics.
     */
    public function transactions(Request $request): JsonResponse
    {
        $store = $request->user()->store;

        $query = BakongTransaction::where('store_id', $store->id)
            ->with([
                'parentOrder:id,order_number',
                'childOrder:id,parent_id,order_number,customer_name',
                'childOrder.parent:id,order_number',
            ]);

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $cleanSearch = ltrim($search, '#');
            $query->where(function ($q) use ($search, $cleanSearch) {
                $q->where('bill_number', 'like', "%{$cleanSearch}%")
                    ->orWhere('transaction_reference', 'like', "%{$search}%")
                    ->orWhere('bakong_hash', 'like', "%{$search}%")
                    ->orWhereHas('parentOrder', fn ($pq) => $pq->where('order_number', 'like', "%{$cleanSearch}%"))
                    ->orWhereHas('childOrder', fn ($cq) => $cq->where('order_number', 'like', "%{$cleanSearch}%"));
            });
        }

        if ($request->filled('start_date')) {
            $query->where('created_at', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->where('created_at', '<=', $request->input('end_date'));
        }

        $stats = [
            'total_volume' => (float) BakongTransaction::where('store_id', $store->id)->where('payment_status', 'successful')->sum('amount'),
            'successful_count' => BakongTransaction::where('store_id', $store->id)->where('payment_status', 'successful')->count(),
            'pending_count' => BakongTransaction::where('store_id', $store->id)->where('payment_status', 'pending')->count(),
            'failed_count' => BakongTransaction::where('store_id', $store->id)->whereIn('payment_status', ['failed', 'expired'])->count(),
        ];

        $transactions = $query->latest()->paginate($request->input('per_page', 15));
        $transactions->getCollection()->transform(function (BakongTransaction $tx) {
            if ($tx->childOrder) {
                $syncedNumber = $tx->parentOrder?->order_number
                    ?? $tx->childOrder->parent?->order_number
                    ?? preg_replace('/-S\d+$/', '', (string) $tx->childOrder->order_number);
                $tx->childOrder->setAttribute('order_number', $syncedNumber);
            }

            return $tx;
        });

        return $this->successResponse([
            'stats' => $stats,
            'transactions' => $transactions,
        ]);
    }
}
