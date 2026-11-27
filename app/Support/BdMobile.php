<?php

namespace App\Support;

/**
 * Bangladeshi mobile numbers. Same rule as Task 26's refund-request form (RefundRequestController::normalizeMobile):
 * "+8801712345678", "8801712345678" and "01712-345678" all normalize to 01712345678; anything else is null.
 */
final class BdMobile
{
    public static function normalize(string $raw): ?string
    {
        $digits = preg_replace('/[^0-9+]/', '', trim($raw)) ?? '';
        $digits = preg_replace('/^\+?88/', '', $digits) ?? '';

        return preg_match('/^01[3-9]\d{8}$/', $digits) ? $digits : null;
    }
}
