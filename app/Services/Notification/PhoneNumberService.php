<?php

namespace App\Services\Notification;

use App\Models\User;

class PhoneNumberService
{
    /**
     * Normalize Cambodia and international phone numbers to canonical E.164 format (e.g. +85512345678).
     * Returns null if empty or not a valid phone number.
     */
    public function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        $hasPlus = str_starts_with($trimmed, '+');
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        if ($digits === '') {
            return null;
        }

        // Handle international prefix 00 (e.g. 00855...)
        if (! $hasPlus && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hasPlus = true;
        }

        // Cambodia local format: 012 345 678 (8-10 digits starting with 0)
        if (! $hasPlus && str_starts_with($digits, '0') && strlen($digits) >= 8 && strlen($digits) <= 10) {
            $digits = '855'.ltrim($digits, '0');
        }

        // Cambodia format with accidental leading 0 after 855: +855012345678 -> 85512345678
        if (str_starts_with($digits, '8550') && strlen($digits) >= 11 && strlen($digits) <= 13) {
            $digits = '855'.ltrim(substr($digits, 3), '0');
        }

        // E.164 requires 8 to 15 digits
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return '+'.$digits;
    }

    /**
     * Check whether this normalized E.164 phone number is already linked to another active user account.
     */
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
