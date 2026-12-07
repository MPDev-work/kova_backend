<?php

namespace App\Services\Notification;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SmsOtpService
{
    public function sendOtp(string $phoneE164, string $code): array
    {
        $driver = strtolower(trim((string) config('services.sms.driver', '')));
        $message = "Your Kova verification code is: {$code}. It expires in 10 minutes. Do not share this code.";

        return match ($driver) {
            'plasgate' => $this->sendViaPlasGate($phoneE164, $message),
            'twilio' => $this->sendViaTwilio($phoneE164, $message),
            'vonage' => $this->sendViaVonage($phoneE164, $message),
            default => (function () use ($driver): array {
                Log::warning('SMS OTP delivery is not configured (SMS_DRIVER missing or unsupported).', [
                    'driver' => $driver ?: 'none',
                ]);

                return [
                    'sent' => false,
                    'provider' => $driver ?: 'none',
                    'error' => 'SMS verification is currently unavailable. Please try again later or use email verification.',
                ];
            })(),
        };
    }

    protected function sendViaPlasGate(string $phoneE164, string $message): array
    {
        $privateKey = trim((string) config('services.sms.plasgate.private_key', ''));
        $secret = trim((string) config('services.sms.plasgate.secret', ''));
        $sender = trim((string) config('services.sms.plasgate.sender', 'Kova'));
        $baseUrl = rtrim((string) config('services.sms.plasgate.url', 'https://cloudapi.plasgate.com/rest/send'), '/');

        if ($privateKey === '' || $secret === '') {
            Log::warning('PlasGate SMS credentials (PLASGATE_PRIVATE_KEY / PLASGATE_SECRET) are missing.');

            return [
                'sent' => false,
                'provider' => 'plasgate',
                'error' => 'SMS verification is currently unavailable. Please try again later.',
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
                'error' => 'Unable to send SMS verification code right now. Please try again shortly.',
            ];
        } catch (\Throwable $e) {
            Log::warning('PlasGate SMS OTP exception: '.$e->getMessage());

            return [
                'sent' => false,
                'provider' => 'plasgate',
                'error' => 'Unable to send SMS verification code right now. Please try again shortly.',
            ];
        }
    }

    protected function sendViaTwilio(string $phoneE164, string $message): array
    {
        $sid = trim((string) config('services.sms.twilio.sid', ''));
        $token = trim((string) config('services.sms.twilio.token', ''));
        $from = trim((string) config('services.sms.twilio.from', ''));

        if ($sid === '' || $token === '' || $from === '') {
            Log::warning('Twilio SMS credentials (TWILIO_ACCOUNT_SID / TWILIO_AUTH_TOKEN / TWILIO_FROM) are missing.');

            return [
                'sent' => false,
                'provider' => 'twilio',
                'error' => 'SMS verification is currently unavailable. Please try again later.',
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
                'error' => 'Unable to send SMS verification code right now. Please try again shortly.',
            ];
        } catch (\Throwable $e) {
            Log::warning('Twilio SMS OTP exception: '.$e->getMessage());

            return [
                'sent' => false,
                'provider' => 'twilio',
                'error' => 'Unable to send SMS verification code right now. Please try again shortly.',
            ];
        }
    }

    protected function sendViaVonage(string $phoneE164, string $message): array
    {
        $apiKey = trim((string) config('services.sms.vonage.api_key', ''));
        $apiSecret = trim((string) config('services.sms.vonage.api_secret', ''));
        $from = trim((string) config('services.sms.vonage.from', 'Kova'));

        if ($apiKey === '' || $apiSecret === '') {
            Log::warning('Vonage SMS credentials (VONAGE_API_KEY / VONAGE_API_SECRET) are missing.');

            return [
                'sent' => false,
                'provider' => 'vonage',
                'error' => 'SMS verification is currently unavailable. Please try again later.',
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
                'error' => 'Unable to send SMS verification code right now. Please try again shortly.',
            ];
        } catch (\Throwable $e) {
            Log::warning('Vonage SMS OTP exception: '.$e->getMessage());

            return [
                'sent' => false,
                'provider' => 'vonage',
                'error' => 'Unable to send SMS verification code right now. Please try again shortly.',
            ];
        }
    }
}
