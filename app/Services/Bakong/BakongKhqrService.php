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
    /**
     * Fixed server-side expiry for every dynamic KHQR payment attempt (exactly 5 minutes).
     */
    public const QR_EXPIRY_SECONDS = 300;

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
        if (
            $childOrder->payment_status === 'paid'
            || $parentOrder->payment_status === 'paid'
            || BakongTransaction::where('child_order_id', $childOrder->id)
                ->where('payment_status', 'successful')
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'payment' => ['This order has already been paid. A new KHQR cannot be generated.'],
            ]);
        }

        $currency = strtoupper($childOrder->currency ?: 'USD');
        if (! in_array($currency, ['USD', 'KHR'], true)) {
            throw ValidationException::withMessages([
                'payment' => ["Unsupported currency '{$currency}' for Bakong KHQR."],
            ]);
        }
        $amount = $this->normalizeAmount((float) $childOrder->total_amount, $currency);

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to generate Bakong KHQR for a zero or negative order total.'],
            ]);
        }

        $existing = BakongTransaction::where('child_order_id', $childOrder->id)
            ->where('payment_status', 'pending')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
        if ($existing) {
            if (
                ! $forceNew
                && strtoupper((string) $existing->currency) === $currency
                && $this->amountsMatchMinorUnits((float) $existing->amount, $amount, $currency)
                && $this->hasValidFixedAmountDynamicPayload((string) $existing->khqr_payload, $amount, $currency)
            ) {
                return $existing;
            }
        }

        $store = $childOrder->store;
        if (! $store) {
            throw ValidationException::withMessages([
                'store' => ['Invalid store for child order.'],
            ]);
        }

        $bakongAccount = $this->assertStoreReadyForKhqr($store);
        $billNumber = substr('KV'.$childOrder->id.strtoupper(Str::random(6)), 0, 20);
        $transactionReference = 'TXN-'.Str::uuid()->toString();
        $expiresAt = now()->addSeconds(self::QR_EXPIRY_SECONDS);

        ['khqr_payload' => $khqrPayload, 'qr_md5' => $qrMd5] = $this->buildFixedAmountDynamicPayload(
            $store,
            $bakongAccount,
            $amount,
            $currency,
            $billNumber
        );

        // Supersede any prior unpaid/expired QRs only after the replacement KHQR is built cleanly.
        BakongTransaction::where('child_order_id', $childOrder->id)
            ->whereIn('payment_status', ['pending', 'expired'])
            ->update(['payment_status' => 'failed']);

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
        if (! in_array($currency, ['USD', 'KHR'], true)) {
            throw ValidationException::withMessages([
                'payment' => ["Unsupported currency '{$currency}' for Bakong KHQR."],
            ]);
        }
        $normalizedAmount = $this->normalizeAmount($amount, $currency);

        if ($normalizedAmount <= 0) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to generate Bakong KHQR for a zero or negative checkout total.'],
            ]);
        }

        $billNumber = substr('KVS'.$session->id.'S'.$store->id.strtoupper(Str::random(5)), 0, 20);
        $transactionReference = 'TXN-'.Str::uuid()->toString();
        $expiresAt = now()->addSeconds(self::QR_EXPIRY_SECONDS);

        ['khqr_payload' => $khqrPayload, 'qr_md5' => $qrMd5] = $this->buildFixedAmountDynamicPayload(
            $store,
            $bakongAccount,
            $normalizedAmount,
            $currency,
            $billNumber
        );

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
     * Build and validate a fixed-amount dynamic KHQR payload (Tag 01 = 12, Tag 53, Tag 54, Tag 99 expiry, CRC).
     *
     * @return array{khqr_payload: string, qr_md5: string}
     */
    private function buildFixedAmountDynamicPayload(
        Store $store,
        BakongAccount $bakongAccount,
        float $amount,
        string $currency,
        string $billNumber
    ): array {
        $currencyCode = $currency === 'KHR' ? KHQRData::CURRENCY_KHR : KHQRData::CURRENCY_USD;

        $rawMerchantName = trim((string) ($bakongAccount->merchant_name ?: $store->name));
        $cleanMerchantName = preg_replace('/[^A-Za-z0-9 .&-]/', '', $rawMerchantName) ?: 'Kova Merchant';
        $merchantName = substr(trim($cleanMerchantName), 0, 25);

        $rawMerchantCity = trim((string) ($bakongAccount->merchant_city ?: 'Phnom Penh'));
        $cleanMerchantCity = preg_replace('/[^A-Za-z0-9 ]/', '', $rawMerchantCity) ?: 'Phnom Penh';
        $merchantCity = substr(trim($cleanMerchantCity), 0, 15);

        $cleanStoreLabel = substr(trim(preg_replace('/[^A-Za-z0-9 ]/', '', (string) $store->name) ?: $merchantName), 0, 25);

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
                self::QR_EXPIRY_SECONDS
            );
            $this->assertFixedAmountDynamicPayload($khqrPayload, $amount, $currency);

            return [
                'khqr_payload' => $khqrPayload,
                'qr_md5' => md5($khqrPayload),
            ];
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to generate Bakong KHQR: '.$e->getMessage()],
            ]);
        }
    }

    private function normalizeAmount(float $amount, string $currency): float
    {
        return $currency === 'KHR'
            ? (float) round($amount, 0)
            : (float) round($amount, 2);
    }

    private function amountsMatchMinorUnits(float $left, float $right, string $currency): bool
    {
        if (strtoupper($currency) === 'KHR') {
            return (int) round($left) === (int) round($right);
        }

        return (int) round($left * 100) === (int) round($right * 100);
    }

    private function ensureDynamicExpirationTimestamp(string $qr, int $expirationSeconds): string
    {
        if (! preg_match('/99170013(\d{13})6304[0-9A-Fa-f]{4}$/', $qr, $matches)) {
            throw new \RuntimeException('Generated KHQR is missing the expected Tag 99 timestamp structure.');
        }

        $createdMs = (int) $matches[1];
        $expiresMs = $createdMs + ($expirationSeconds * 1000);
        $createdStr = str_pad((string) $createdMs, 13, '0', STR_PAD_LEFT);
        $expiresStr = str_pad((string) $expiresMs, 13, '0', STR_PAD_LEFT);

        $prefix = substr($qr, 0, -29);
        $tag99 = EMV::TIMESTAMP_TAG.'34'.'0013'.$createdStr.'0113'.$expiresStr;
        $khqrWithCrcTag = $prefix.$tag99.EMV::CRC.EMV::CRC_LENGTH;

        return $khqrWithCrcTag.Utils::crc16($khqrWithCrcTag);
    }

    /**
     * Parse EMVCo/KHQR top-level TLV tags.
     *
     * @return array<string, string>
     */
    private function parseTopLevelTags(string $payload): array
    {
        $tags = [];
        $length = strlen($payload);
        $offset = 0;

        while ($offset + 4 <= $length) {
            $tag = substr($payload, $offset, 2);
            $lenRaw = substr($payload, $offset + 2, 2);
            if (! ctype_digit($tag) || ! ctype_digit($lenRaw)) {
                break;
            }
            $valueLength = (int) $lenRaw;
            if ($offset + 4 + $valueLength > $length) {
                break;
            }
            $value = substr($payload, $offset + 4, $valueLength);
            $tags[$tag] = $value;
            $offset += 4 + $valueLength;
        }

        return $tags;
    }

    /**
     * Enforce fixed-amount dynamic KHQR semantics:
     * Valid CRC/SDK structure, Tag 01 = 12 (dynamic), Tag 53 = 840 (USD) or 116 (KHR),
     * Tag 54 = exact server-calculated amount, and Tag 99 = 5-minute dynamic expiry window.
     */
    private function assertFixedAmountDynamicPayload(string $payload, float $expectedAmount, string $currency): void
    {
        if (! BakongKHQR::verify($payload)->isValid) {
            throw new \RuntimeException('Generated KHQR failed CRC/structure verification.');
        }

        $tags = $this->parseTopLevelTags($payload);

        if (($tags['01'] ?? null) !== '12') {
            throw new \RuntimeException('Generated KHQR is not dynamic (Tag 01 must be 12).');
        }

        $expectedCurrencyCode = $currency === 'KHR' ? '116' : '840';
        if (($tags['53'] ?? null) !== $expectedCurrencyCode) {
            throw new \RuntimeException('Generated KHQR currency tag does not match the order currency.');
        }

        if (! isset($tags['54']) || ! is_numeric($tags['54']) || (float) $tags['54'] <= 0) {
            throw new \RuntimeException('Generated KHQR is missing a fixed transaction amount (Tag 54).');
        }

        if (! $this->amountsMatchMinorUnits((float) $tags['54'], $expectedAmount, $currency)) {
            throw new \RuntimeException('Generated KHQR amount does not match the authoritative order total.');
        }

        if (
            ! isset($tags['99'])
            || ! preg_match('/^0013(\d{13})0113(\d{13})$/', $tags['99'], $tsMatches)
            || ((int) $tsMatches[2] - (int) $tsMatches[1]) !== (self::QR_EXPIRY_SECONDS * 1000)
        ) {
            throw new \RuntimeException('Generated KHQR is missing the required 5-minute Tag 99 expiration window.');
        }
    }

    private function hasValidFixedAmountDynamicPayload(string $payload, float $expectedAmount, string $currency): bool
    {
        try {
            $this->assertFixedAmountDynamicPayload($payload, $expectedAmount, $currency);

            return true;
        } catch (\Throwable) {
            return false;
        }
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
