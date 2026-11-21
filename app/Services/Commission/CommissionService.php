<?php

namespace App\Services\Commission;

use App\Models\Commission;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\PlatformSetting;
use App\Models\Refund;
use Illuminate\Support\Facades\DB;

class CommissionService
{
    /**
     * Calculate and record platform commission for a paid child order using decimal-safe arithmetic.
     */
    public function processCommissionForChildOrder(Order $childOrder): ?Commission
    {
        if (! $childOrder->isChild() || ! $childOrder->store_id) {
            return null;
        }

        // Check if commission is enabled globally
        $commissionEnabled = PlatformSetting::get('commission_enabled', true);
        if (! $commissionEnabled) {
            return null;
        }

        return DB::transaction(function () use ($childOrder): Commission {
            // Check if commission already recorded for this child order (under lock)
            $existing = Commission::where('child_order_id', $childOrder->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            $store = $childOrder->store;
            $grossAmount = number_format((float) $childOrder->total_amount, 2, '.', '');

            // Determine effective commission rate:
            // 1. Store specific override
            // 2. Category specific override from primary item
            // 3. Global platform commission percentage
            if ($store && $store->commission_rate !== null) {
                $commissionRate = number_format((float) $store->commission_rate, 2, '.', '');
            } else {
                $firstItem = $childOrder->items()->with('product.category')->first();
                if ($firstItem && $firstItem->product && $firstItem->product->category && $firstItem->product->category->commission_rate !== null) {
                    $commissionRate = number_format((float) $firstItem->product->category->commission_rate, 2, '.', '');
                } else {
                    $commissionRate = number_format((float) PlatformSetting::get('global_commission_percentage', 10.00), 2, '.', '');
                }
            }

            // Decimal-safe arithmetic via bcmath with half-up rounding to 2 decimals
            $rawCommission = bcdiv(bcmul($grossAmount, $commissionRate, 6), '100', 6);
            $commissionAmount = $this->roundDecimal($rawCommission, 2);
            $netStoreAmount = bcsub($grossAmount, $commissionAmount, 2);

            $commission = Commission::create([
                'store_id' => $childOrder->store_id,
                'child_order_id' => $childOrder->id,
                'gross_amount' => $grossAmount,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
                'net_store_amount' => $netStoreAmount,
                'status' => 'settled',
                'settled_at' => now(),
            ]);

            $currentBalance = $this->getStoreLedgerBalance($childOrder->store_id);
            $balanceAfterRevenue = bcadd($currentBalance, $grossAmount, 2);

            // Record store revenue credit
            FinancialTransaction::create([
                'store_id' => $childOrder->store_id,
                'type' => 'order_revenue',
                'amount' => $grossAmount,
                'balance_after' => $balanceAfterRevenue,
                'reference_type' => Order::class,
                'reference_id' => $childOrder->id,
                'description' => "Order #{$childOrder->order_number} revenue credit",
            ]);

            $balanceAfterFee = bcsub($balanceAfterRevenue, $commissionAmount, 2);

            // Record platform commission fee debit
            FinancialTransaction::create([
                'store_id' => $childOrder->store_id,
                'type' => 'commission_fee',
                'amount' => bcsub('0.00', $commissionAmount, 2),
                'balance_after' => $balanceAfterFee,
                'reference_type' => Commission::class,
                'reference_id' => $commission->id,
                'description' => "Platform commission ({$commissionRate}%) for order #{$childOrder->order_number}",
            ]);

            return $commission;
        });
    }

    /**
     * Record financial ledger adjustment when a refund is approved/processed (full or partial).
     */
    public function processRefundForChildOrder(Refund $refund): void
    {
        DB::transaction(function () use ($refund): void {
            $alreadyRecorded = FinancialTransaction::where('type', 'refund')
                ->where('reference_type', Refund::class)
                ->where('reference_id', $refund->id)
                ->exists();

            if ($alreadyRecorded) {
                return;
            }

            $refundAmount = number_format((float) $refund->amount, 2, '.', '');
            $currentBalance = $this->getStoreLedgerBalance($refund->store_id);
            $balanceAfter = bcsub($currentBalance, $refundAmount, 2);

            FinancialTransaction::create([
                'store_id' => $refund->store_id,
                'type' => 'refund',
                'amount' => bcsub('0.00', $refundAmount, 2),
                'balance_after' => $balanceAfter,
                'reference_type' => Refund::class,
                'reference_id' => $refund->id,
                'description' => "Refund #{$refund->id} processed for child order #{$refund->child_order_id}",
            ]);

            $childOrder = $refund->childOrder;
            $commission = Commission::where('child_order_id', $refund->child_order_id)->first();
            if ($commission && $childOrder && bccomp($refundAmount, number_format((float) $childOrder->total_amount, 2, '.', ''), 2) >= 0) {
                $commission->update(['status' => 'refunded']);
                $childOrder->update(['payment_status' => 'refunded']);
            }
        });
    }

    /**
     * Compute current store ledger balance from financial_transactions using bcmath.
     */
    public function getStoreLedgerBalance(int $storeId): string
    {
        $sum = FinancialTransaction::where('store_id', $storeId)->sum('amount');

        return number_format((float) $sum, 2, '.', '');
    }

    /**
     * Round a bcmath decimal string half-up to the given scale.
     */
    protected function roundDecimal(string $number, int $precision = 2): string
    {
        $factor = '0.'.str_repeat('0', $precision).'5';
        if (str_starts_with($number, '-')) {
            return bcsub($number, $factor, $precision);
        }

        return bcadd($number, $factor, $precision);
    }
}
