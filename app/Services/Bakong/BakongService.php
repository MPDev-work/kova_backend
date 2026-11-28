<?php

namespace App\Services\Bakong;

use App\Models\BakongAccount;
use App\Models\PlatformSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BakongService
{
    public const PRODUCTION_API_URL = 'https://api-bakong.nbc.gov.kh';

    public const SIT_API_URL = 'https://sit-api-bakong.nbc.gov.kh';

    public const PLATFORM_TOKEN_KEY = 'bakong_api_token';

    public function getEnvironment(): string
    {
        $env = strtolower(trim((string) config('bakong.environment', 'production')));

        return $env !== '' ? $env : 'production';
    }

    public function isTestEnvironment(): bool
    {
        return $this->getEnvironment() === 'sit';
    }

    public function getApiUrl(): string
    {
        $configured = rtrim(trim((string) config('bakong.api_url', '')), '/');
        if ($configured !== '') {
            return $configured;
        }

        return $this->isTestEnvironment() ? self::SIT_API_URL : self::PRODUCTION_API_URL;
    }

    /**
     * Retrieve the decrypted centralized platform Bakong Open API JWT token managed by Root Admin.
     */
    public function getPlatformToken(): ?string
    {
        $raw = PlatformSetting::where('key', self::PLATFORM_TOKEN_KEY)->value('value');
        if (! is_string($raw) || trim($raw) === '') {
            $fallback = config('bakong.api_token');

            return is_string($fallback) && trim($fallback) !== '' ? trim($fallback) : null;
        }

        $trimmed = trim($raw);
        try {
            $decrypted = Crypt::decryptString($trimmed);

            return trim($decrypted) !== '' ? trim($decrypted) : null;
        } catch (\Throwable) {
            // Fallback in case value was stored as raw JWT
            return str_contains($trimmed, '.') ? $trimmed : null;
        }
    }

    /**
     * Encrypt and store the centralized platform Bakong Open API JWT token.
     */
    public function setPlatformToken(string $plainToken): PlatformSetting
    {
        $encrypted = Crypt::encryptString(trim($plainToken));

        $setting = PlatformSetting::updateOrCreate(
            ['key' => self::PLATFORM_TOKEN_KEY],
            [
                'value' => $encrypted,
                'group' => 'bakong',
                'type' => 'string',
                'is_public' => false,
                'description' => 'Centralized NBC Bakong Open API JWT token (encrypted at rest) used to generate and verify KHQR payments for all stores.',
            ]
        );

        Cache::forget('platform_setting_'.self::PLATFORM_TOKEN_KEY);

        return $setting;
    }

    public function isPlatformTokenConfigured(): bool
    {
        return ! empty($this->getPlatformToken());
    }

    public function getPlatformTokenMasked(): ?string
    {
        $token = $this->getPlatformToken();
        if (! is_string($token) || $token === '') {
            return null;
        }

        if (strlen($token) >= 12) {
            return substr($token, 0, 8).'••••••••'.substr($token, -6);
        }

        return '••••••••';
    }

    public function extractJwtExpiry(?string $token): ?Carbon
    {
        if (! is_string($token) || trim($token) === '') {
            return null;
        }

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

    public function getPlatformTokenExpiry(): ?Carbon
    {
        return $this->extractJwtExpiry($this->getPlatformToken());
    }

    /**
     * Resolve the effective Bakong Open API token:
     * 1. Centralized platform token configured by Root Admin (primary for all stores).
     * 2. Legacy per-store token on BakongAccount (fallback only if platform token is not configured).
     */
    public function resolveEffectiveToken(?BakongAccount $account = null): ?string
    {
        $platformToken = $this->getPlatformToken();
        if (! empty($platformToken)) {
            return $platformToken;
        }

        return $account?->getDecryptedToken();
    }

    /**
     * Ordered list of candidate Bakong API base URLs (configured primary first,
     * alternate official NBC Bakong environment second for resilient token verification).
     *
     * @return array<int, string>
     */
    public function getCandidateApiUrls(): array
    {
        $primary = $this->getApiUrl();
        $alternate = $primary === self::SIT_API_URL
            ? self::PRODUCTION_API_URL
            : self::SIT_API_URL;

        return array_values(array_unique([$primary, $alternate]));
    }

    /**
     * Check if a Bakong account exists and is valid.
     */
    public function checkBakongAccount(string $accountId, ?string $token = null): array
    {
        $lastResult = ['responseCode' => -1, 'responseMessage' => 'Invalid response'];

        foreach ($this->getCandidateApiUrls() as $baseUrl) {
            $url = $baseUrl.'/v1/check_bakong_account';

            try {
                $client = Http::timeout(config('bakong.timeout', 15))
                    ->withHeaders([
                        'Accept' => 'application/json',
                        'User-Agent' => 'KovaMarketplace/1.0',
                    ]);
                if ($token) {
                    $client = $client->withToken($token);
                }

                $response = $client->post($url, [
                    'accountId' => $accountId,
                ]);

                $json = $response->json() ?? ['responseCode' => -1, 'responseMessage' => 'Invalid response'];
                $lastResult = $json;

                $isUnauthorized = $response->status() === 401
                    || (($json['responseCode'] ?? null) === 1 && ($json['errorCode'] ?? null) === 6);

                if (! $isUnauthorized) {
                    return $json;
                }
            } catch (\Throwable $e) {
                Log::warning('Bakong check account request error: '.$e->getMessage(), [
                    'accountId' => $accountId,
                    'url' => $url,
                ]);
                $lastResult = [
                    'responseCode' => -1,
                    'responseMessage' => $e->getMessage(),
                ];
            }
        }

        return $lastResult;
    }

    /**
     * Generate an official Bakong Universal Link / Dynamic Short Link from a dynamic KHQR payload
     * via NBC Bakong Open API (POST /v1/generate_deeplink_by_qr).
     *
     * @param  array{appIconUrl?: string, appName?: string, appDeepLinkCallback?: string}  $sourceInfo
     * @return array{shortLink: string, raw: array<string, mixed>}|null
     */
    public function generateDeeplinkByQr(string $qr, array $sourceInfo = [], ?string $token = null): ?array
    {
        $trimmedQr = trim($qr);
        if ($trimmedQr === '') {
            return null;
        }

        $effectiveToken = $token ?: $this->getPlatformToken();
        $payload = [
            'qr' => $trimmedQr,
            'sourceInfo' => array_filter([
                'appIconUrl' => $sourceInfo['appIconUrl'] ?? config('acleda.app_icon_url'),
                'appName' => $sourceInfo['appName'] ?? config('acleda.app_name', 'Kova'),
                'appDeepLinkCallback' => $sourceInfo['appDeepLinkCallback'] ?? config('acleda.return_url'),
            ], fn ($v) => is_string($v) && trim($v) !== ''),
        ];

        foreach ($this->getCandidateApiUrls() as $baseUrl) {
            $url = $baseUrl.'/v1/generate_deeplink_by_qr';

            try {
                $client = Http::timeout((int) config('bakong.timeout', 20))
                    ->acceptJson()
                    ->withHeaders([
                        'User-Agent' => 'KovaMarketplace/1.0',
                    ]);

                if (! empty($effectiveToken)) {
                    $client = $client->withToken($effectiveToken);
                }

                $response = $client->post($url, $payload);
                $json = $response->json();

                $isUnauthorized = $response->status() === 401
                    || (is_array($json) && ($json['responseCode'] ?? null) === 1 && ($json['errorCode'] ?? null) === 6);

                if ($isUnauthorized) {
                    continue;
                }

                if (
                    is_array($json)
                    && isset($json['responseCode'])
                    && (int) $json['responseCode'] === 0
                    && ! empty($json['data']['shortLink'])
                ) {
                    return [
                        'shortLink' => (string) $json['data']['shortLink'],
                        'raw' => $json,
                    ];
                }

                Log::info('Bakong generate_deeplink_by_qr returned non-success response', [
                    'url' => $url,
                    'status' => $response->status(),
                    'responseCode' => is_array($json) ? ($json['responseCode'] ?? null) : null,
                    'responseMessage' => is_array($json) ? ($json['responseMessage'] ?? null) : null,
                ]);

                return null;
            } catch (\Throwable $e) {
                Log::warning('Bakong generate_deeplink_by_qr request error: '.$e->getMessage(), [
                    'url' => $url,
                ]);
            }
        }

        return null;
    }
}
