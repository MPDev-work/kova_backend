<?php

namespace App\Jobs;

use App\Models\BakongTransaction;
use App\Services\Bakong\BakongTransactionService;
use App\Services\Bakong\BakongVerificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class VerifyBakongPaymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public BakongTransaction $transaction
    ) {}

    public function handle(
        BakongVerificationService $verificationService,
        BakongTransactionService $transactionService
    ): void {
        if ($this->transaction->payment_status !== 'pending') {
            return;
        }

        $verification = $verificationService->verifyTransaction($this->transaction);

        if ($verification && ! empty($verification['verified'])) {
            $transactionService->markAsSuccessful($this->transaction, $verification);
        }
    }
}
