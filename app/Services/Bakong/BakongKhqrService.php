<?php

namespace App\Services\Bakong;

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
    /**
     * Generate dynamic KHQR transaction for a child order.
     */
    public function generateForChildOrder(
        Order $childOrder,
        Order $parentOrder,
        bool $forceNew = false
    ): BakongTransaction {
        // Reuse existing active KHQR stored in database unless caller explicitly requested a fresh timeout
        $existing = BakongTransaction::where('child_order_id', $childOrder->id)
            ->where('payment_status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
        if ($existing) {
            if (! $forceNew && str_contains((string) $existing->khqr_payload, '99340013')) {
                return $existing;
            }
            // Expire previous pending QR so the newly generated KHQR starts a fresh timeout window
            $existing->update(['payment_status' => 'expired']);
        }

        $store = $childOrder->store;
        if (! $store) {
            throw ValidationException::withMessages([
                'store' => ['Invalid store for child order.'],
            ]);
        }

        $bakongAccount = $store->bakongAccount;
        $paymentConfig = $store->paymentConfiguration;
        $hasValidToken = ! empty($bakongAccount?->getDecryptedToken());
        if (
            ! $bakongAccount
            || ! $hasValidToken
            || $bakongAccount->connection_status === 'disconnected'
            || ($paymentConfig && (! $paymentConfig->is_enabled || ! $paymentConfig->is_connected))
        ) {
            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' has not configured an active Bakong payment account."],
            ]);
        }

        if ($bakongAccount->token_expires_at && now()->gt($bakongAccount->token_expires_at)) {
            $bakongAccount->update(['connection_status' => 'expired']);

            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' Bakong token has expired. Please renew before accepting payments."],
            ]);
        }

        if ($bakongAccount->connection_status !== 'connected') {
            $bakongAccount->update(['connection_status' => 'connected']);
        }

        $currency = strtoupper($childOrder->currency ?: 'USD');
        $currencyCode = $currency === 'KHR' ? KHQRData::CURRENCY_KHR : KHQRData::CURRENCY_USD;
        $amount = $currency === 'KHR'
            ? (float) round((float) $childOrder->total_amount, 0)
            : (float) round((float) $childOrder->total_amount, 2);

        // Clean ASCII alphanumeric bill number (<= 20 chars) for maximum compatibility across all Cambodian banking apps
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
            // Generate official KHQR using Bakong KHQR SDK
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

            // Ensure Dynamic KHQR Tag 99 includes both 00 (creationTimestamp) and 01 (expirationTimestamp)
            // as required by NBC Bakong KHQR v1.2+ and Cambodian banking apps (ABA, ACLEDA, Wing, Bakong).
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

        // Store transaction in database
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

    /**
     * Generate dynamic KHQR transaction for a pending checkout session (before an Order row is created).
     */
    public function generateForCheckoutSession(
        CheckoutSession $session,
        Store $store,
        float $amount,
        string $currency = 'USD'
    ): BakongTransaction {
        $bakongAccount = $store->bakongAccount;
        $paymentConfig = $store->paymentConfiguration;
        $hasValidToken = ! empty($bakongAccount?->getDecryptedToken());
        if (
            ! $bakongAccount
            || ! $hasValidToken
            || $bakongAccount->connection_status === 'disconnected'
            || ($paymentConfig && (! $paymentConfig->is_enabled || ! $paymentConfig->is_connected))
        ) {
            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' has not configured an active Bakong payment account."],
            ]);
        }

        if ($bakongAccount->token_expires_at && now()->gt($bakongAccount->token_expires_at)) {
            $bakongAccount->update(['connection_status' => 'expired']);

            throw ValidationException::withMessages([
                'payment' => ["Store '{$store->name}' Bakong token has expired. Please renew before accepting payments."],
            ]);
        }

        if ($bakongAccount->connection_status !== 'connected') {
            $bakongAccount->update(['connection_status' => 'connected']);
        }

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

    /**
     * Upgrade Tag 99 (99170013<createdMs>) to include subtag 01 (expirationTimestamp: 99340013<createdMs>0113<expiresMs>)
     * and recompute the EMVCo CRC-16/CCITT-FALSE checksum (Tag 6304).
     */
    private function ensureDynamicExpirationTimestamp(string $qr, int $expirationMinutes): string
    {
        if (! preg_match('/99170013(\d{13})6304[0-9A-Fa-f]{4}$/', $qr, $matches)) {
            return $qr;
        }

        $createdMs = (int) $matches[1];
        $expiresMs = $createdMs + ($expirationMinutes * 60 * 1000);
        $createdStr = str_pad((string) $createdMs, 13, '0', STR_PAD_LEFT);
        $expiresStr = str_pad((string) $expiresMs, 13, '0', STR_PAD_LEFT);

        $prefix = substr($qr, 0, -29); // strip "99170013<13digits>6304<4hex>"
        $tag99 = EMV::TIMESTAMP_TAG.'34'.'0013'.$createdStr.'0113'.$expiresStr;
        $khqrWithCrcTag = $prefix.$tag99.EMV::CRC.EMV::CRC_LENGTH;

        return $khqrWithCrcTag.Utils::crc16($khqrWithCrcTag);
    }

    /**
     * Generate dynamic KHQR transactions for all child orders under a parent order.
     *
     * @return array<BakongTransaction>
     */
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
