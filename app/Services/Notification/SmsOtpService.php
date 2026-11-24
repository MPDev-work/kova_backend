<?php

namespace App\Services\Notification;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsOtpService
{
    /**
     * Send a 6-digit OTP SMS via the configured SMS provider (plasgate, twilio, or vonage).
     *
     * @return array{sent: bool, provider: string, error?: string}
     */
    public function sendOtp(string $phoneE164, string $code): array
    {
        $driver = strtolower(trim((string) config('services.sms.driver', '')));
        $message = "Your Kova verification code is: {$code}. It expires in 10 minutes. Do not share this code.";

        return match ($driver) {
            'plasgate' => $this->sendViaPlasGate($phoneE164, $message),
            'twilio' => $this->sendViaTwilio($phoneE164, $message),
            'vonage' => $this->sendViaVonage($phoneE164, $message),
            default => [
                'sent' => false,
                'provider' => $driver ?: 'none',
                'error' => 'SMS OTP delivery is not configured yet. Please set SMS_DRIVER (plasgate, twilio, or vonage) and its API credentials in backend/.env.',
            ],
        };
    }

    /**
     * PlasGate SMS Gateway (Cambodia: Smart, Cellcard, Metfone).
     *
     * @return array{sent: bool, provider: string, error?: string}
     */
    protected function sendViaPlasGate(string $phoneE164, string $message): array
    {
        $privateKey = trim((string) config('services.sms.plasgate.private_key', ''));
        $secret = trim((string) config('services.sms.plasgate.secret', ''));
        $sender = trim((string) config('services.sms.plasgate.sender', 'Kova'));
        $baseUrl = rtrim((string) config('services.sms.plasgate.url', 'https://cloudapi.plasgate.com/rest/send'), '/');

        if ($privateKey === '' || $secret === '') {
            return [
                'sent' => false,
                'provider' => 'plasgate',
                'error' => 'PlasGate SMS credentials (PLASGATE_PRIVATE_KEY and PLASGATE_SECRET) are missing in backend/.env.',
            ];
        }

        try {
            $to = ltrim($phoneE164, '+');
            $response = Http::connectTimeout(20)
                ->timeout(25)
                ->withOptions([
                    'force_ip_resolve' => 'v4',
                ])
                ->withHeaders([
                    'X-Secret' => $secret,
                    'Accept' => 'application/json',
                ])
                ->post($baseUrl.'?private_key='.urlencode($privateKey), [
                    'sender' => $sender,
                    'to' => $to,
                    'content' => $message,
                ]);

            if ($response->successful()) {
                return ['sent' => true, 'provider' => 'plasgate'];
            }

            Log::warning('PlasGate SMS OTP request failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return [
                'sent' => false,
                'provider' => 'plasgate',
                'error' => 'Unable to deliver SMS via PlasGate right now. Please verify your PlasGate credentials and balance.',
            ];
        } catch (\Throwable $e) {
            Log::warning('PlasGate SMS OTP exception: '.$e->getMessage());

            return [
                'sent' => false,
                'provider' => 'plasgate',
                'error' => 'Unable to reach PlasGate SMS gateway. Please try again shortly.',
            ];
        }
    }

    /**
     * Twilio SMS Gateway (Global + Cambodia).
     *
     * @return array{sent: bool, provider: string, error?: string}
     */
    protected function sendViaTwilio(string $phoneE164, string $message): array
    {
        $sid = trim((string) config('services.sms.twilio.sid', ''));
        $token = trim((string) config('services.sms.twilio.token', ''));
        $from = trim((string) config('services.sms.twilio.from', ''));

        if ($sid === '' || $token === '' || $from === '') {
            return [
                'sent' => false,
                'provider' => 'twilio',
                'error' => 'Twilio SMS credentials (TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN, TWILIO_FROM) are missing in backend/.env.',
            ];
        }

        try {
            $response = Http::connectTimeout(20)
                ->timeout(25)
                ->withOptions([
                    'force_ip_resolve' => 'v4',
                ])
                ->withBasicAuth($sid, $token)
                ->asForm()
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json", [
                    'From' => $from,
                    'To' => $phoneE164,
                    'Body' => $message,
                ]);

            if ($response->successful()) {
                return ['sent' => true, 'provider' => 'twilio'];
            }

            $detail = (string) ($response->json('message') ?? '');
            Log::warning('Twilio SMS OTP request failed', [
                'status' => $response->status(),
                'message' => $detail,
            ]);

            return [
                'sent' => false,
                'provider' => 'twilio',
                'error' => $detail !== '' ? "Twilio SMS failed: {$detail}" : 'Unable to deliver SMS via Twilio right now.',
            ];
        } catch (\Throwable $e) {
            Log::warning('Twilio SMS OTP exception: '.$e->getMessage());

            return [
                'sent' => false,
                'provider' => 'twilio',
                'error' => 'Unable to reach Twilio SMS gateway. Please try again shortly.',
            ];
        }
    }

    /**
     * Vonage (Nexmo) SMS Gateway.
     *
     * @return array{sent: bool, provider: string, error?: string}
     */
    protected function sendViaVonage(string $phoneE164, string $message): array
    {
        $apiKey = trim((string) config('services.sms.vonage.api_key', ''));
        $apiSecret = trim((string) config('services.sms.vonage.api_secret', ''));
        $from = trim((string) config('services.sms.vonage.from', 'Kova'));

        if ($apiKey === '' || $apiSecret === '') {
            return [
                'sent' => false,
                'provider' => 'vonage',
                'error' => 'Vonage SMS credentials (VONAGE_API_KEY and VONAGE_API_SECRET) are missing in backend/.env.',
            ];
        }

        try {
            $response = Http::connectTimeout(20)
                ->timeout(25)
                ->withOptions([
                    'force_ip_resolve' => 'v4',
                ])
                ->post('https://rest.nexmo.com/sms/json', [
                    'api_key' => $apiKey,
                    'api_secret' => $apiSecret,
                    'from' => $from,
                    'to' => ltrim($phoneE164, '+'),
                    'text' => $message,
                ]);

            $firstMsg = $response->json('messages.0');
            if ($response->successful() && is_array($firstMsg) && (string) ($firstMsg['status'] ?? '') === '0') {
                return ['sent' => true, 'provider' => 'vonage'];
            }

            $detail = is_array($firstMsg) ? (string) ($firstMsg['error-text'] ?? '') : '';
            Log::warning('Vonage SMS OTP request failed', [
                'status' => $response->status(),
                'error' => $detail,
            ]);

            return [
                'sent' => false,
                'provider' => 'vonage',
                'error' => $detail !== '' ? "Vonage SMS failed: {$detail}" : 'Unable to deliver SMS via Vonage right now.',
            ];
        } catch (\Throwable $e) {
            Log::warning('Vonage SMS OTP exception: '.$e->getMessage());

            return [
                'sent' => false,
                'provider' => 'vonage',
                'error' => 'Unable to reach Vonage SMS gateway. Please try again shortly.',
            ];
        }
    }
}
