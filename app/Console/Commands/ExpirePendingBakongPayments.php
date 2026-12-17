<?php

namespace App\Console\Commands;

use App\Models\BakongTransaction;
use App\Models\CheckoutSession;
use App\Services\Bakong\BakongExpiryService;
use Illuminate\Console\Command;

class ExpirePendingBakongPayments extends Command
{
    protected $signature = 'bakong:expire-pending {--limit=200 : Maximum transactions and sessions to process per run}';

    protected $description = 'Mark overdue pending Bakong KHQR payments as expired and transition their checkout sessions safely.';

    public function handle(BakongExpiryService $expiryService): int
    {
        $now = now();
        $limit = max(1, (int) $this->option('limit'));
        $overdueSessionIds = CheckoutSession::where('status', 'pending')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $expiredTransactions = 0;
        $transactions = BakongTransaction::where('payment_status', 'pending')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($transactions as $transaction) {
            if ($expiryService->expireIfOverdue($transaction)) {
                $expiredTransactions++;
            }
        }

        $sessions = CheckoutSession::where('status', 'pending')
            ->where('expires_at', '<=', $now)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($sessions as $session) {
            $expiryService->expireOverdueSession($session);
        }

        $timedOutSessions = empty($overdueSessionIds)
            ? 0
            : CheckoutSession::whereIn('id', $overdueSessionIds)
                ->where('status', 'timed_out')
                ->count();

        $this->info("Expired {$expiredTransactions} Bakong transaction(s) and timed out {$timedOutSessions} checkout session(s).");

        return self::SUCCESS;
    }
}
