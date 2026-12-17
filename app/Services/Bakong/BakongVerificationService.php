<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BakongVerificationService
{
    public const VERIFY_COOLDOWN_SECONDS = 4;

    public const RATE_LIMIT_BACKOFF_SECONDS = 30;

    public const RATE_LIMIT_CACHE_KEY = 'bakong_verify_rate_limited';

    public function __construct(
        protected BakongService $bakongService
    ) {}

    public function verifyTransaction(BakongTransaction $transaction, bool $force = false): ?array
    {
        if ($transaction->payment_status === 'successful') {
            return [
                'verified' => true,
                'hash' => $transaction->bakong_hash,
                'amount' => (float) $transaction->amount,
                'currency' => $transaction->currency,
                'raw' => $transaction->raw_response,
            ];
        }

        // Never bypass an active Bakong 429 rate-limit backoff, even when $force is true.
        if (Cache::has(self::RATE_LIMIT_CACHE_KEY)) {
            return null;
        }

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

                if ($response->status() === 429) {
                    Log::warning('Bakong Open API rate limit reached; keeping stored token intact.', [
                        'store_id' => $transaction->store_id,
                        'transaction_id' => $transaction->id,
                    ]);
                    Cache::put(self::RATE_LIMIT_CACHE_KEY, true, now()->addSeconds(self::RATE_LIMIT_BACKOFF_SECONDS));
                    Cache::put($cooldownKey, true, now()->addSeconds(self::RATE_LIMIT_BACKOFF_SECONDS));

                    return null;
                }

                $result = $response->json();

                $isUnauthorized = $response->status() === 401
                    || (is_array($result) && ($result['responseCode'] ?? null) === 1 && ($result['errorCode'] ?? null) === 6);

                if ($isUnauthorized) {
                    $unauthorizedCount++;

                    continue;
                }

                if (! $usingPlatformToken && $bakongAccount->connection_status === 'expired') {
                    $bakongAccount->update([
                        'connection_status' => 'connected',
                        'last_checked_at' => now(),
                    ]);
                }

                if (isset($result['responseCode']) && (int) $result['responseCode'] === 0 && ! empty($result['data'])) {
                    $data = $result['data'];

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

                    $paidAmount = isset($data['amount']) && is_numeric($data['amount'])
                        ? (float) $data['amount']
                        : 0.0;
                    $expectedAmount = (float) $transaction->amount;
                    $paidCurrency = strtoupper((string) ($data['currency'] ?? ''));
                    $expectedCurrency = strtoupper((string) $transaction->currency);

                    if ($paidCurrency !== $expectedCurrency) {
                        Log::warning('Bakong verification mismatch: Currency mismatch', [
                            'transaction_id' => $transaction->id,
                            'paid' => $paidCurrency,
                            'expected' => $expectedCurrency,
                        ]);

                        return null;
                    }

                    if ($paidAmount <= 0 || ! $this->amountsMatch($paidAmount, $expectedAmount, $expectedCurrency)) {
                        Log::warning('Bakong verification mismatch: Amount mismatch', [
                            'transaction_id' => $transaction->id,
                            'paid' => $paidAmount,
                            'expected' => $expectedAmount,
                            'currency' => $expectedCurrency,
                        ]);

                        return null;
                    }

                    if (! $this->referencesMatch($transaction, $data)) {
                        Log::warning('Bakong verification mismatch: Reference/bill number mismatch', [
                            'transaction_id' => $transaction->id,
                            'expected_bill_number' => $transaction->bill_number,
                            'expected_reference' => $transaction->transaction_reference,
                            'received_external_ref' => $data['externalRef'] ?? $data['external_ref'] ?? null,
                            'received_bill_number' => $data['billNumber'] ?? $data['bill_number'] ?? null,
                            'received_description' => $data['description'] ?? null,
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

    /**
     * Exact minor-unit comparison to prevent float tolerance leaks (e.g., $9.99 passing for $10.00).
     */
    protected function amountsMatch(float $paidAmount, float $expectedAmount, string $currency): bool
    {
        if (strtoupper($currency) === 'KHR') {
            return (int) round($paidAmount) === (int) round($expectedAmount);
        }

        return (int) round($paidAmount * 100) === (int) round($expectedAmount * 100);
    }

    /**
     * Verify optional reference/bill fields returned by Bakong against the original payment attempt.
     * Dedicated reference fields (externalRef, billNumber, etc.) must match when returned.
     * A description is only enforced when it contains a Kova-style reference token.
     *
     * @param  array<string, mixed>  $data
     */
    protected function referencesMatch(BakongTransaction $transaction, array $data): bool
    {
        $expected = array_values(array_filter([
            strtoupper(trim((string) $transaction->bill_number)),
            strtoupper(trim((string) $transaction->transaction_reference)),
        ], fn (string $value): bool => $value !== ''));

        if (empty($expected)) {
            return true;
        }

        $referenceKeys = [
            'externalRef',
            'external_ref',
            'billNumber',
            'bill_number',
            'merchantRef',
            'merchant_ref',
            'reference',
            'ref',
        ];

        $returned = [];
        foreach ($referenceKeys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key])) {
                $value = strtoupper(trim((string) $data[$key]));
                if ($value !== '') {
                    $returned[] = $value;
                }
            }
        }

        if (! empty($returned)) {
            return (bool) array_intersect($returned, $expected);
        }

        $description = isset($data['description']) && is_scalar($data['description'])
            ? strtoupper(trim((string) $data['description']))
            : '';

        if ($description !== ''
            && preg_match_all('/\b(?:KV[A-Z0-9]{4,}|TXN-[A-Z0-9-]{6,})\b/', $description, $matches)
        ) {
            return (bool) array_intersect($matches[0], $expected);
        }

        return true;
    }
}
