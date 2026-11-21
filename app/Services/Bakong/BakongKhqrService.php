<?php

namespace App\Services\Bakong;

use App\Models\BakongTransaction;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use KHQR\BakongKHQR;
use KHQR\Helpers\KHQRData;
use KHQR\Models\IndividualInfo;

class BakongKhqrService
{
    /**
     * Generate dynamic KHQR transaction for a child order.
     */
    public function generateForChildOrder(Order $childOrder, Order $parentOrder): BakongTransaction
    {
        $store = $childOrder->store;
        if (! $store) {
            throw ValidationException::withMessages([
                'store' => ['Invalid store for child order.'],
            ]);
        }

        $bakongAccount = $store->bakongAccount;
        $paymentConfig = $store->paymentConfiguration;
        if (
            ! $bakongAccount
            || $bakongAccount->connection_status !== 'connected'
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

        $currency = strtoupper($childOrder->currency ?: 'USD');
        $currencyCode = $currency === 'KHR' ? KHQRData::CURRENCY_KHR : KHQRData::CURRENCY_USD;
        $amount = $currency === 'KHR'
            ? (float) round((float) $childOrder->total_amount, 0)
            : (float) round((float) $childOrder->total_amount, 2);

        // Unique bill number (<= 25 chars per EMVCo/KHQR spec) and transaction reference
        $billNumber = substr('BILL-'.$childOrder->id.'-'.strtoupper(Str::random(6)), 0, 25);
        $transactionReference = 'TXN-'.Str::uuid()->toString();

        $merchantName = substr(trim($bakongAccount->merchant_name ?: $store->name), 0, 25);
        $merchantCity = substr(trim($bakongAccount->merchant_city ?: 'Phnom Penh'), 0, 15);

        $khqrPayload = '';
        $qrMd5 = '';

        try {
            // Generate official KHQR using Bakong KHQR SDK
            $individualInfo = new IndividualInfo(
                bakongAccountID: $bakongAccount->bakong_account_id,
                merchantName: $merchantName,
                merchantCity: $merchantCity,
                currency: $currencyCode,
                amount: $amount,
                billNumber: $billNumber,
                storeLabel: substr($store->name, 0, 25),
                terminalLabel: 'KovaOnline'
            );

            $response = BakongKHQR::generateIndividual($individualInfo);

            if (! $response || empty($response->data['qr'])) {
                throw new \RuntimeException('Bakong KHQR SDK did not return a valid QR payload.');
            }

            $khqrPayload = $response->data['qr'];
            $qrMd5 = $response->data['md5'] ?? md5($khqrPayload);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'payment' => ['Unable to generate Bakong KHQR: '.$e->getMessage()],
            ]);
        }

        $expirationMinutes = (int) config('bakong.qr_expiration_minutes', 15);
        $expiresAt = now()->addMinutes($expirationMinutes);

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
     * Generate dynamic KHQR transactions for all child orders under a parent order.
     *
     * @return array<BakongTransaction>
     */
    public function generateForParentOrder(Order $parentOrder): array
    {
        $transactions = [];
        $children = $parentOrder->children()->with('store.bakongAccount')->get();

        foreach ($children as $childOrder) {
            // Check if transaction already exists and is pending
            $existing = BakongTransaction::where('child_order_id', $childOrder->id)
                ->where('payment_status', 'pending')
                ->where('expires_at', '>', now())
                ->first();

            if ($existing) {
                $transactions[] = $existing;
            } else {
                $transactions[] = $this->generateForChildOrder($childOrder, $parentOrder);
            }
        }

        return $transactions;
    }
}
