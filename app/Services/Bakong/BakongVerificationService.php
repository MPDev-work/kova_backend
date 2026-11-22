<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BakongVerificationService
{
    public const VERIFY_COOLDOWN_SECONDS = 6;

    public function __construct(
        protected BakongService $bakongService
    ) {}

    /**
     * Check and verify transaction by MD5 hash with Bakong Open API.
     * Uses DB-first lookup + per-transaction cooldown to protect daily Bakong API quota.
     */
    public function verifyTransaction(BakongTransaction $transaction, bool $force = false): ?array
    {
        // Always serve verified result directly from database without calling Bakong API again
        if ($transaction->payment_status === 'successful') {
            return [
                'verified' => true,
                'hash' => $transaction->bakong_hash,
                'amount' => (float) $transaction->amount,
                'currency' => $transaction->currency,
                'raw' => $transaction->raw_response,
            ];
        }

        // Server-side cooldown prevents duplicate/rapid polling from burning the daily Bakong API quota
        $cooldownKey = "bakong_verify_cooldown_{$transaction->id}";
        if (! $force && Cache::has($cooldownKey)) {
            return null;
        }
        Cache::put($cooldownKey, true, now()->addSeconds(self::VERIFY_COOLDOWN_SECONDS));

        $store = $transaction->store;
        $bakongAccount = $store?->bakongAccount;
        if (! $bakongAccount) {
            Log::error('Cannot verify Bakong transaction: Missing Bakong account for store', [
                'store_id' => $transaction->store_id,
            ]);

            return null;
        }

        $usingPlatformToken = $this->bakongService->isPlatformTokenConfigured();
        $token = $this->bakongService->resolveEffectiveToken($bakongAccount);
        if (empty($token)) {
            Log::error('Cannot verify Bakong transaction: Missing platform and store Bakong token', [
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

                // Handle rate limit gracefully without touching stored token or connection status
                if ($response->status() === 429) {
                    Log::warning('Bakong Open API rate limit reached; keeping stored token intact.', [
                        'store_id' => $transaction->store_id,
                        'transaction_id' => $transaction->id,
                    ]);
                    Cache::put($cooldownKey, true, now()->addSeconds(30));

                    return null;
                }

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
            if (! $usingPlatformToken) {
                $bakongAccount->update(['connection_status' => 'expired']);
            }
            Log::warning('Bakong verification failed: API token expired or unauthorized on all endpoints', [
                'store_id' => $transaction->store_id,
                'transaction_id' => $transaction->id,
                'using_platform_token' => $usingPlatformToken,
            ]);
        }

        return null;
    }
}
