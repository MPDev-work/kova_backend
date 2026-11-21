<?php

namespace App\Services\Bakong;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BakongService
{
    public const PRODUCTION_API_URL = 'https://api-bakong.nbc.gov.kh';

    public const SIT_API_URL = 'https://sit-api-bakong.nbc.gov.kh';

    public function getEnvironment(): string
    {
        return PlatformSetting::get('bakong_environment', config('bakong.environment', 'production'));
    }

    public function isTestEnvironment(): bool
    {
        return strtolower($this->getEnvironment()) === 'sit';
    }

    public function getApiUrl(): string
    {
        if ($this->isTestEnvironment()) {
            return self::SIT_API_URL;
        }

        return rtrim((string) PlatformSetting::get('bakong_api_url', config('bakong.api_url', self::PRODUCTION_API_URL)), '/');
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
}
