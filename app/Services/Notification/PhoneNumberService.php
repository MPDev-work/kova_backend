<?php

namespace App\Services\Notification;

use App\Models\User;

class PhoneNumberService
{
    public function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (! preg_match('/^[+\d\s().-]+$/', $trimmed)) {
            return null;
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if ($digits === '') {
            return null;
        }

        if (! $hasPlus && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hasPlus = true;
        }

        if (! $hasPlus && str_starts_with($digits, '0') && strlen($digits) >= 8 && strlen($digits) <= 10) {
            $digits = '855'.ltrim($digits, '0');
        }

        if (str_starts_with($digits, '8550') && strlen($digits) >= 11 && strlen($digits) <= 13) {
            $digits = '855'.ltrim(substr($digits, 3), '0');
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return '+'.$digits;
    }

    public function isTakenByAnotherUser(string $phoneE164, ?int $excludeUserId = null): bool
    {
        $query = User::whereNull('deleted_at')
            ->where('phone_e164', $phoneE164);

        if ($excludeUserId !== null) {
            $query->where('id', '!=', $excludeUserId);
        }

        return $query->exists();
    }
}
