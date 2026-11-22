<?php

namespace App\Services\Bakong;

use App\Models\BakongAccount;
use App\Models\Store;
use App\Models\StorePaymentConfiguration;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BakongTokenService
{
    public function __construct(
        protected BakongService $bakongService
    ) {}

    /**
     * Connect and save store Bakong credentials.
     */
    public function connectStoreBakong(
        Store $store,
        string $bakongAccountId,
        ?string $registeredEmail,
        ?string $apiToken,
        string $merchantName,
        string $merchantCity = 'Phnom Penh',
        ?string $merchantCategoryCode = null
    ): BakongAccount {
        // Find or create BakongAccount for store (platform token is managed centrally by Root Admin)
        $bakongAccount = BakongAccount::firstOrNew(['store_id' => $store->id]);
        $bakongAccount->bakong_account_id = trim($bakongAccountId);
        if ($registeredEmail !== null && trim($registeredEmail) !== '') {
            $bakongAccount->registered_email = trim($registeredEmail);
        }
        $bakongAccount->merchant_name = trim($merchantName);
        $bakongAccount->merchant_city = trim($merchantCity) ?: 'Phnom Penh';
        $bakongAccount->merchant_category_code = $merchantCategoryCode ? trim($merchantCategoryCode) : null;
        if (! empty($apiToken)) {
            $bakongAccount->setToken(trim($apiToken));
            $bakongAccount->token_expires_at = $this->extractJwtExpiry($apiToken) ?? now()->addDays(90);
        } elseif (! $bakongAccount->token_expires_at) {
            $effective = $this->bakongService->resolveEffectiveToken($bakongAccount);
            $bakongAccount->token_expires_at = $effective ? ($this->extractJwtExpiry($effective) ?? now()->addDays(90)) : null;
        }
        $bakongAccount->connection_status = 'connected';
        $bakongAccount->last_checked_at = now();
        $bakongAccount->save();

        // Update or create store payment configuration
        StorePaymentConfiguration::updateOrCreate(
            ['store_id' => $store->id],
            [
                'payment_method' => 'bakong',
                'is_enabled' => true,
                'is_connected' => true,
                'connected_at' => now(),
            ]
        );

        return $bakongAccount;
    }

    /**
     * Disconnect Bakong from a store.
     */
    public function disconnectStoreBakong(Store $store): bool
    {
        $account = $store->bakongAccount;
        if ($account) {
            $account->connection_status = 'disconnected';
            $account->save();
        }

        if ($store->paymentConfiguration) {
            $store->paymentConfiguration->update([
                'is_connected' => false,
                'is_enabled' => false,
            ]);
        }

        return true;
    }

    /**
     * Toggle Bakong payment enabled/disabled.
     */
    public function togglePaymentStatus(Store $store, bool $enabled): bool
    {
        $config = StorePaymentConfiguration::firstOrCreate(
            ['store_id' => $store->id],
            ['payment_method' => 'bakong']
        );

        $config->is_enabled = $enabled;

        return $config->save();
    }

    /**
     * Renew Bakong API token via official endpoint POST /v1/renew_token.
     */
    public function renewToken(BakongAccount $account): array
    {
        $url = $this->bakongService->getApiUrl().'/v1/renew_token';

        try {
            $response = Http::timeout(config('bakong.timeout', 15))
                ->post($url, [
                    'email' => $account->registered_email,
                ]);

            $data = $response->json();

            if (($data['responseCode'] ?? -1) === 0 && ! empty($data['data']['token'])) {
                $account->setToken($data['data']['token']);
                $account->connection_status = 'connected';
                $account->last_checked_at = now();
                if (! empty($data['data']['tokenExpiresAt'])) {
                    $account->token_expires_at = Carbon::parse($data['data']['tokenExpiresAt']);
                } else {
                    $account->token_expires_at = now()->addDays(30);
                }
                $account->save();

                return [
                    'success' => true,
                    'message' => 'Bakong token renewed successfully.',
                    'expires_at' => $account->token_expires_at,
                ];
            }

            $account->connection_status = 'expired';
            $account->save();

            return [
                'success' => false,
                'message' => $data['responseMessage'] ?? 'Token renewal failed.',
                'raw' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('Bakong token renewal exception: '.$e->getMessage(), ['store_id' => $account->store_id]);

            return [
                'success' => false,
                'message' => 'Unable to connect to Bakong renewal service.',
            ];
        }
    }

    /**
     * Check connection health for store Bakong account.
     */
    public function checkConnectionHealth(BakongAccount $account): array
    {
        $token = $this->bakongService->resolveEffectiveToken($account);
        if (empty($token)) {
            $account->connection_status = 'invalid';
            $account->save();

            return [
                'status' => 'invalid',
                'message' => 'Platform Bakong API token has not been configured by the administrator yet.',
            ];
        }

        $checkResult = $this->bakongService->checkBakongAccount($account->bakong_account_id, $token);

        $status = ($checkResult['responseCode'] ?? -1) === 0 ? 'connected' : 'invalid';
        $account->connection_status = $status;
        $account->last_checked_at = now();
        $account->save();

        return [
            'status' => $status,
            'message' => $checkResult['responseMessage'] ?? 'Status checked.',
            'last_checked_at' => $account->last_checked_at,
        ];
    }

    protected function extractJwtExpiry(string $token): ?Carbon
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }

        $payloadJson = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if (! is_string($payloadJson)) {
            return null;
        }

        $claims = json_decode($payloadJson, true);
        if (! is_array($claims) || empty($claims['exp']) || ! is_numeric($claims['exp'])) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $claims['exp']);
    }
}
