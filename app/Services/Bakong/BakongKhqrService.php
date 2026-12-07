<?php

namespace App\Services\Bakong;

use App\Models\BakongAccount;
use App\Models\BakongTransaction;
use App\Models\CheckoutSession;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use KHQR\BakongKHQR;
use KHQR\Helpers\EMV;
use KHQR\Helpers\KHQRData;
use KHQR\Helpers\Utils;
use KHQR\Models\IndividualInfo;

class BakongKhqrService
{
    public function __construct(
        protected BakongService $bakongService
    ) {}

    protected function assertStoreReadyForKhqr(Store $store): BakongAccount
    {
        $bakongAccount = $store->bakongAccount;
        $paymentConfig = $store->paymentConfiguration;

        if (
            ! $bakongAccount
            || empty($bakongAccount->bakong_account_id)
            || $bakongAccount->connection_status === 'disconnected'
            || ($paymentConfig && (! $paymentConfig->is_enabled || ! $paymentConfig->is_connected))
        ) {
            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' has not configured an active Bakong payment account."],
            ]);
        }

        if ($bakongAccount->connection_status === 'invalid') {
            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' has an invalid Bakong payment account configuration."],
            ]);
        }

        $platformToken = $this->bakongService->getPlatformToken();

        if (empty($platformToken) && $bakongAccount->connection_status === 'expired') {
            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' Bakong Open API token has expired. Please renew the connection."],
            ]);
        }

        $effectiveToken = $this->bakongService->resolveEffectiveToken($bakongAccount);

        if (empty($effectiveToken)) {
            throw ValidationException::withMessages([
                'payment' => ['Platform Bakong Open API token is not configured. Please contact Kova support.'],
            ]);
        }

        $tokenExpiresAt = ! empty($platformToken)
            ? $this->bakongService->extractJwtExpiry($platformToken)
            : $bakongAccount->token_expires_at;

        if ($tokenExpiresAt && now()->gt($tokenExpiresAt)) {
            if (empty($platformToken)) {
                $bakongAccount->update(['connection_status' => 'expired']);
            }

            throw ValidationException::withMessages([
                'payment' => ['Platform Bakong Open API token has expired. Please contact Kova support to renew it.'],
            ]);
        }

        return $bakongAccount;
    }

    public function generateForChildOrder(
        Order $childOrder,
        Order $parentOrder,
        bool $forceNew = false
    ): BakongTransaction {
        $existing = BakongTransaction::where('child_order_id', $childOrder->id)
            ->where('payment_status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
        if ($existing) {
            if (! $forceNew && str_contains((string) $existing->khqr_payload, '99340013')) {
                return $existing;
            }
            $existing->update(['payment_status' => 'expired']);
        }

        $store = $childOrder->store;
        if (! $store) {
            throw ValidationException::withMessages([
                'store' => ['Invalid store for child order.'],
            ]);
        }

        $bakongAccount = $this->assertStoreReadyForKhqr($store);

        $currency = strtoupper($childOrder->currency ?: 'USD');
        $currencyCode = $currency === 'KHR' ? KHQRData::CURRENCY_KHR : KHQRData::CURRENCY_USD;
        $amount = $currency === 'KHR'
            ? (float) round((float) $childOrder->total_amount, 0)
            : (float) round((float) $childOrder->total_amount, 2);

        $billNumber = substr('KV'.$childOrder->id.strtoupper(Str::random(6)), 0, 20);
        $transactionReference = 'TXN-'.Str::uuid()->toString();

        $rawMerchantName = trim((string) ($bakongAccount->merchant_name ?: $store->name));
        $cleanMerchantName = preg_replace('/[^A-Za-z0-9 .&-]/', '', $rawMerchantName) ?: 'Kova Merchant';
        $merchantName = substr(trim($cleanMerchantName), 0, 25);

        $rawMerchantCity = trim((string) ($bakongAccount->merchant_city ?: 'Phnom Penh'));
        $cleanMerchantCity = preg_replace('/[^A-Za-z0-9 ]/', '', $rawMerchantCity) ?: 'Phnom Penh';
        $merchantCity = substr(trim($cleanMerchantCity), 0, 15);

        $cleanStoreLabel = substr(trim(preg_replace('/[^A-Za-z0-9 ]/', '', (string) $store->name) ?: $merchantName), 0, 25);

        $expirationMinutes = max(5, (int) config('bakong.qr_expiration_minutes', 15));
        $expiresAt = now()->addMinutes($expirationMinutes);

        $khqrPayload = '';
        $qrMd5 = '';

        try {
            $individualInfo = new IndividualInfo(
                bakongAccountID: trim((string) $bakongAccount->bakong_account_id),
                merchantName: $merchantName,
                merchantCity: $merchantCity,
                currency: $currencyCode,
                amount: $amount,
                billNumber: $billNumber,
                storeLabel: $cleanStoreLabel,
                terminalLabel: 'KovaOnline'
            );

            $response = BakongKHQR::generateIndividual($individualInfo);

            if (! $response || empty($response->data['qr'])) {
                throw new \RuntimeException('Bakong KHQR SDK did not return a valid QR payload.');
            }

            $khqrPayload = $this->ensureDynamicExpirationTimestamp(
                (string) $response->data['qr'],
                $expirationMinutes
            );
            $qrMd5 = md5($khqrPayload);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to generate Bakong KHQR: '.$e->getMessage()],
            ]);
        }

        return BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => $parentOrder->id,
            'child_order_id' => $childOrder->id,
            'bill_number' => $billNumber,
            'transaction_reference' => $transactionReference,
            'amount' => $amount,
            'currency' => $currency,
            'khqr_payload' => $khqrPayload,
            'qr_md5' => $qrMd5,
            'payment_status' => 'pending',
            'expires_at' => $expiresAt,
        ]);
    }

    public function generateForCheckoutSession(
        CheckoutSession $session,
        Store $store,
        float $amount,
        string $currency = 'USD'
    ): BakongTransaction {
        $bakongAccount = $this->assertStoreReadyForKhqr($store);

        $currency = strtoupper($currency ?: 'USD');
        $currencyCode = $currency === 'KHR' ? KHQRData::CURRENCY_KHR : KHQRData::CURRENCY_USD;
        $normalizedAmount = $currency === 'KHR'
            ? (float) round($amount, 0)
            : (float) round($amount, 2);

        $billNumber = substr('KVS'.$session->id.'S'.$store->id.strtoupper(Str::random(5)), 0, 20);
        $transactionReference = 'TXN-'.Str::uuid()->toString();

        $rawMerchantName = trim((string) ($bakongAccount->merchant_name ?: $store->name));
        $cleanMerchantName = preg_replace('/[^A-Za-z0-9 .&-]/', '', $rawMerchantName) ?: 'Kova Merchant';
        $merchantName = substr(trim($cleanMerchantName), 0, 25);

        $rawMerchantCity = trim((string) ($bakongAccount->merchant_city ?: 'Phnom Penh'));
        $cleanMerchantCity = preg_replace('/[^A-Za-z0-9 ]/', '', $rawMerchantCity) ?: 'Phnom Penh';
        $merchantCity = substr(trim($cleanMerchantCity), 0, 15);

        $cleanStoreLabel = substr(trim(preg_replace('/[^A-Za-z0-9 ]/', '', (string) $store->name) ?: $merchantName), 0, 25);

        $expirationMinutes = max(5, (int) config('bakong.qr_expiration_minutes', 15));
        $expiresAt = now()->addMinutes($expirationMinutes);

        try {
            $individualInfo = new IndividualInfo(
                bakongAccountID: trim((string) $bakongAccount->bakong_account_id),
                merchantName: $merchantName,
                merchantCity: $merchantCity,
                currency: $currencyCode,
                amount: $normalizedAmount,
                billNumber: $billNumber,
                storeLabel: $cleanStoreLabel,
                terminalLabel: 'KovaOnline'
            );

            $response = BakongKHQR::generateIndividual($individualInfo);

            if (! $response || empty($response->data['qr'])) {
                throw new \RuntimeException('Bakong KHQR SDK did not return a valid QR payload.');
            }

            $khqrPayload = $this->ensureDynamicExpirationTimestamp(
                (string) $response->data['qr'],
                $expirationMinutes
            );
            $qrMd5 = md5($khqrPayload);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to generate Bakong KHQR: '.$e->getMessage()],
            ]);
        }

        return BakongTransaction::create([
            'store_id' => $store->id,
            'parent_order_id' => null,
            'child_order_id' => null,
            'checkout_session_id' => $session->id,
            'bill_number' => $billNumber,
            'transaction_reference' => $transactionReference,
            'amount' => $normalizedAmount,
            'currency' => $currency,
            'khqr_payload' => $khqrPayload,
            'qr_md5' => $qrMd5,
            'payment_status' => 'pending',
            'expires_at' => $expiresAt,
        ]);
    }

    private function ensureDynamicExpirationTimestamp(string $qr, int $expirationMinutes): string
    {
        if (! preg_match('/99170013(\d{13})6304[0-9A-Fa-f]{4}$/', $qr, $matches)) {
            return $qr;
        }

        $createdMs = (int) $matches[1];
        $expiresMs = $createdMs + ($expirationMinutes * 60 * 1000);
        $createdStr = str_pad((string) $createdMs, 13, '0', STR_PAD_LEFT);
        $expiresStr = str_pad((string) $expiresMs, 13, '0', STR_PAD_LEFT);

        $prefix = substr($qr, 0, -29);
        $tag99 = EMV::TIMESTAMP_TAG.'34'.'0013'.$createdStr.'0113'.$expiresStr;
        $khqrWithCrcTag = $prefix.$tag99.EMV::CRC.EMV::CRC_LENGTH;

        return $khqrWithCrcTag.Utils::crc16($khqrWithCrcTag);
    }

    public function generateForParentOrder(Order $parentOrder): array
    {
        $transactions = [];
        $children = $parentOrder->children()->with('store.bakongAccount')->get();

        foreach ($children as $childOrder) {
            $transactions[] = $this->generateForChildOrder($childOrder, $parentOrder);
        }

        return $transactions;
    }
}
