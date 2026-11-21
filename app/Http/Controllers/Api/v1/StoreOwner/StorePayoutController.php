<?php

namespace App\Http\Controllers\Api\v1\StoreOwner;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\FinancialTransaction;
use App\Models\Payout;
use App\Models\Store;
use App\Services\Commission\CommissionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StorePayoutController extends Controller
{
    public function __construct(
        protected CommissionService $commissionService
    ) {}

    /**
     * List payouts for this store.
     */
    public function index(Request $request): JsonResponse
    {
        $store = $request->user()->store;
        $payouts = Payout::where('store_id', $store->id)
            ->latest()
            ->paginate($request->input('per_page', 15));

        return $this->successResponse($payouts);
    }

    /**
     * Request a new payout (serialized with store row lock to prevent double-withdrawal).
     */
    public function requestPayout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:10'],
            'payout_method' => ['nullable', 'string', 'in:bakong,bank_transfer'],
            'payout_details' => ['nullable', 'array'],
        ]);

        $store = $request->user()->store;
        $amountStr = number_format((float) $validated['amount'], 2, '.', '');

        $payout = DB::transaction(function () use ($store, $amountStr, $validated, $request): Payout {
            $lockedStore = Store::where('id', $store->id)->lockForUpdate()->firstOrFail();

            $netEarnings = number_format((float) Commission::where('store_id', $lockedStore->id)
                ->where('status', 'settled')
                ->sum('net_store_amount'), 2, '.', '');

            $withdrawn = number_format((float) Payout::where('store_id', $lockedStore->id)
                ->whereIn('status', ['requested', 'processing', 'completed'])
                ->sum('amount'), 2, '.', '');

            $available = bcsub($netEarnings, $withdrawn, 2);

            if (bccomp($amountStr, $available, 2) > 0) {
                throw ValidationException::withMessages([
                    'amount' => ["Requested amount (\${$amountStr}) exceeds available balance (\${$available})."],
                ]);
            }

            $payout = Payout::create([
                'store_id' => $lockedStore->id,
                'payout_reference' => 'PO-'.date('Ymd').'-'.strtoupper(Str::random(4)),
                'amount' => $amountStr,
                'status' => 'requested',
                'payment_method' => $validated['payout_method'] ?? 'bakong',
                'payout_details' => $validated['payout_details'] ?? [
                    'bakong_account_id' => $lockedStore->bakongAccount?->bakong_account_id,
                ],
            ]);

            $currentBalance = $this->commissionService->getStoreLedgerBalance($lockedStore->id);
            $balanceAfter = bcsub($currentBalance, $amountStr, 2);

            FinancialTransaction::create([
                'store_id' => $lockedStore->id,
                'type' => 'payout',
                'amount' => bcsub('0.00', $amountStr, 2),
                'balance_after' => $balanceAfter,
                'reference_type' => Payout::class,
                'reference_id' => $payout->id,
                'description' => "Payout request #{$payout->payout_reference}",
            ]);

            AuditLog::log('payout_requested', Payout::class, $payout->id, $lockedStore->id, null, ['amount' => (float) $amountStr], $request->user()->id);

            return $payout;
        });

        return $this->createdResponse($payout, 'Payout requested successfully. It is under processing.');
    }
}
