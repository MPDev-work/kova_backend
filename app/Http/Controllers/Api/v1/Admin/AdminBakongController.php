<?php

namespace App\Http\Controllers\Api\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\Store;
use App\Services\Bakong\BakongService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminBakongController extends Controller
{
    public function __construct(
        protected BakongService $bakongService
    ) {}

    /**
     * Platform-wide Bakong monitoring overview.
     */
    public function overview(): JsonResponse
    {
        $connectedStoresCount = BakongAccount::where('connection_status', 'connected')->count();
        $disconnectedStoresCount = BakongAccount::whereIn('connection_status', ['disconnected', 'invalid', 'expired'])->count();
        $totalStoresWithoutConfig = Store::where('status', 'approved')->whereDoesntHave('bakongAccount')->count();

        $totalVolume = (float) BakongTransaction::where('payment_status', 'successful')->sum('amount');
        $successfulCount = BakongTransaction::where('payment_status', 'successful')->count();
        $pendingCount = BakongTransaction::where('payment_status', 'pending')->count();
        $failedCount = BakongTransaction::whereIn('payment_status', ['failed', 'expired'])->count();

        return $this->successResponse([
            'environment' => $this->bakongService->getEnvironment(),
            'api_url' => $this->bakongService->getApiUrl(),
            'stores' => [
                'connected' => $connectedStoresCount,
                'disconnected_or_expired' => $disconnectedStoresCount,
                'not_configured' => $totalStoresWithoutConfig,
            ],
            'transactions' => [
                'total_volume' => $totalVolume,
                'successful_count' => $successfulCount,
                'pending_count' => $pendingCount,
                'failed_count' => $failedCount,
            ],
        ]);
    }

    /**
     * List all merchant Bakong accounts (with security: tokens encrypted, never plaintext).
     */
    public function accounts(Request $request): JsonResponse
    {
        $accounts = BakongAccount::with('store:id,name,slug,email')
            ->latest()
            ->paginate($request->input('per_page', 15));

        return $this->successResponse($accounts);
    }

    /**
     * List all platform Bakong transactions.
     */
    public function transactions(Request $request): JsonResponse
    {
        $query = BakongTransaction::with(['store:id,name,slug', 'childOrder:id,order_number']);

        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->input('payment_status'));
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('bill_number', 'like', "%{$search}%")
                    ->orWhere('bakong_hash', 'like', "%{$search}%")
                    ->orWhere('transaction_reference', 'like', "%{$search}%");
            });
        }

        $transactions = $query->latest()->paginate($request->input('per_page', 20));

        return $this->successResponse($transactions);
    }
}
