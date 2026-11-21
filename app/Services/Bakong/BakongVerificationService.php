<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BakongVerificationService
{
    public function __construct(
        protected BakongService $bakongService
    ) {}

    /**
     * Check and verify transaction by MD5 hash with Bakong Open API.
     */
    public function verifyTransaction(BakongTransaction $transaction): ?array
    {
        if ($transaction->payment_status === 'successful') {
            return $transaction->raw_response;
        }

        $store = $transaction->store;
        $bakongAccount = $store?->bakongAccount;
        if (! $bakongAccount) {
            Log::error('Cannot verify Bakong transaction: Missing Bakong account for store', [
                'store_id' => $transaction->store_id,
            ]);

            return null;
        }

        $token = $bakongAccount->getDecryptedToken();
        if (empty($token)) {
            Log::error('Cannot verify Bakong transaction: Missing decrypted token', [
                'store_id' => $transaction->store_id,
            ]);

            return null;
        }

        $unauthorizedCount = 0;
        $candidateUrls = $this->bakongService->getCandidateApiUrls();

        foreach ($candidateUrls as $baseUrl) {
            $url = $baseUrl.'/v1/check_transaction_by_md5';

            try {
                $response = Http::timeout(config('bakong.timeout', 15))
                    ->withHeaders([
                        'Accept' => 'application/json',
                        'User-Agent' => 'KovaMarketplace/1.0',
                    ])
                    ->withToken($token)
                    ->post($url, [
                        'md5' => $transaction->qr_md5,
                    ]);

                $result = $response->json();

                $isUnauthorized = $response->status() === 401
                    || (is_array($result) && ($result['responseCode'] ?? null) === 1 && ($result['errorCode'] ?? null) === 6);

                if ($isUnauthorized) {
                    $unauthorizedCount++;
                    continue;
                }

                // Token was accepted by Bakong API — ensure connection status stays 'connected'
                if ($bakongAccount->connection_status !== 'connected') {
                    $bakongAccount->update([
                        'connection_status' => 'connected',
                        'last_checked_at' => now(),
                    ]);
                }

                // Official Bakong response: responseCode === 0 indicates successful transaction
                if (isset($result['responseCode']) && (int) $result['responseCode'] === 0 && ! empty($result['data'])) {
                    $data = $result['data'];

                    // Verify destination merchant account matches store's Bakong account when provided
                    if (
                        ! empty($data['toAccountId'])
                        && strtolower((string) $data['toAccountId']) !== strtolower((string) $bakongAccount->bakong_account_id)
                    ) {
                        Log::warning('Bakong verification mismatch: Destination account mismatch', [
                            'transaction_id' => $transaction->id,
                            'received_to_account' => $data['toAccountId'],
                            'expected_to_account' => $bakongAccount->bakong_account_id,
                        ]);

                        return null;
                    }

                    // Validate transaction amount and currency
                    $paidAmount = isset($data['amount']) ? (float) $data['amount'] : 0.0;
                    $expectedAmount = (float) $transaction->amount;
                    $paidCurrency = strtoupper((string) ($data['currency'] ?? ''));
                    $expectedCurrency = strtoupper((string) $transaction->currency);

                    // Allow 0.01 precision tolerance for float comparison
                    if (abs($paidAmount - $expectedAmount) > 0.01) {
                        Log::warning('Bakong verification mismatch: Amount mismatch', [
                            'transaction_id' => $transaction->id,
                            'paid' => $paidAmount,
                            'expected' => $expectedAmount,
                        ]);

                        return null;
                    }

                    if ($paidCurrency !== $expectedCurrency) {
                        Log::warning('Bakong verification mismatch: Currency mismatch', [
                            'transaction_id' => $transaction->id,
                            'paid' => $paidCurrency,
                            'expected' => $expectedCurrency,
                        ]);

                        return null;
                    }

                    return [
                        'verified' => true,
                        'hash' => $data['hash'] ?? null,
                        'from_account_id' => $data['fromAccountId'] ?? null,
                        'to_account_id' => $data['toAccountId'] ?? null,
                        'amount' => $paidAmount,
                        'currency' => $paidCurrency,
                        'raw' => $result,
                    ];
                }

                // Valid Bakong API response (e.g. transaction not found yet) — stop trying fallback
                return null;
            } catch (\Throwable $e) {
                Log::error('Bakong verify transaction exception: '.$e->getMessage(), [
                    'transaction_id' => $transaction->id,
                    'md5' => $transaction->qr_md5,
                    'url' => $url,
                ]);
            }
        }

        if ($unauthorizedCount === count($candidateUrls)) {
            $bakongAccount->update(['connection_status' => 'expired']);
            Log::warning('Bakong verification failed: API token expired or unauthorized on all endpoints', [
                'store_id' => $transaction->store_id,
                'transaction_id' => $transaction->id,
            ]);
        }

        return null;
    }
}
