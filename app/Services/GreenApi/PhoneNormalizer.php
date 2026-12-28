<?php

namespace App\Services\GreenApi;

class PhoneNormalizer
{
    /**
     * Normalize a raw phone string into digits-only international format.
     * Returns null when the input cannot represent a valid phone number.
     */
    public static function normalize(string $raw, ?string $defaultCountryCode = null): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // If already a Green API chatId (e.g. 8801712345678@c.us), strip suffix first
        if (str_contains($raw, '@')) {
            $local = explode('@', $raw, 2)[0];
            $digits = preg_replace('/\D+/', '', $local);

            return self::isValidDigits($digits) ? $digits : null;
        }

        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw);

        if ($digits === '' || $digits === null) {
            return null;
        }

        // Strip international exit prefix "00"
        if (! $hasPlus && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        $cc = preg_replace('/\D+/', '', (string) ($defaultCountryCode ?? config('green_api.default_country_code', '')));

        if (! $hasPlus && $cc !== '') {
            // Local number with leading 0 (e.g. 01712345678 -> 8801712345678)
            if (str_starts_with($digits, '0')) {
                $digits = $cc.ltrim($digits, '0');
            } elseif (strlen($digits) <= 10 && ! str_starts_with($digits, $cc)) {
                $digits = $cc.$digits;
            }
        }

        return self::isValidDigits($digits) ? $digits : null;
    }

    /**
     * Convert a phone number or chat ID into a GREEN-API chatId.
     * Preserves explicit @c.us, @g.us, or @lid identifiers.
     */
    public static function toChatId(string $raw, string $channel = 'whatsapp', ?string $defaultCountryCode = null): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Preserve already-formatted chat IDs (personal, group, lid)
        if (preg_match('/^[^@\s]+@(c\.us|g\.us|lid)$/i', $trimmed)) {
            return strtolower($trimmed);
        }

        $digits = self::normalize($trimmed, $defaultCountryCode);
        if ($digits === null) {
            return null;
        }

        // Unified GREEN-API format uses <phone>@c.us across WhatsApp, Telegram, and MAX
        return $digits.'@c.us';
    }

    /**
     * Format a chat ID for human-friendly display (e.g. "+8801712345678").
     */
    public static function chatIdToDisplay(?string $chatId): string
    {
        $chatId = trim((string) $chatId);
        if ($chatId === '') {
            return '';
        }

        if (str_ends_with(strtolower($chatId), '@g.us')) {
            return 'Group '.$chatId;
        }

        if (str_ends_with(strtolower($chatId), '@c.us')) {
            $digits = explode('@', $chatId, 2)[0];

            return '+'.$digits;
        }

        return $chatId;
    }

    private static function isValidDigits(?string $digits): bool
    {
        if ($digits === null || $digits === '') {
            return false;
        }

        $len = strlen($digits);

        return $len >= 7 && $len <= 15;
    }
}
