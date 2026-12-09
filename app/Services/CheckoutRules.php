<?php
declare(strict_types=1);
namespace App\Services;

/** Checkout-only configuration and Unicode validation; compatible with PHP 7.4. */
final class CheckoutRules {
    public const NOTES_LIMIT = 250;

    // The site owner must configure the approved Trade Terms of Sale URL.
    // Never substitute a website usage policy for the terms of a sale.
    public static function termsUrl(): ?string {
        $url = getenv('PORTAL_TRADE_TERMS_URL');
        if (!is_string($url) || $url === '' || strlen($url) > 2048 || strpos($url, '\\') !== false || preg_match('/[\x00-\x20\x7f]/', $url)) return null;
        if (filter_var($url, FILTER_VALIDATE_URL) === false) return null;
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;
        return $url;
    }

    public static function termsToken(?string $url): string {
        return $url === null ? '' : hash('sha256', $url);
    }

    public static function termsAccepted(?string $url, $agreement, $token): bool {
        return $url !== null && $agreement === 'on' && is_string($token) && hash_equals(self::termsToken($url), $token);
    }

    // Count Unicode code points, not UTF-8 bytes or UTF-16 code units.
    // Browser form serialization may convert LF to CRLF; count each newline once.
    public static function notes($value): string {
        if (!is_string($value) || strpos($value, "\0") !== false) throw new \InvalidArgumentException('Delivery notes are invalid.');
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (strlen($value) > self::NOTES_LIMIT * 4) throw new \InvalidArgumentException('Delivery notes must be 250 characters or fewer.');
        $length = preg_match_all('/./us', $value);
        if ($length === false) throw new \InvalidArgumentException('Delivery notes contain invalid characters.');
        if ($length > self::NOTES_LIMIT) throw new \InvalidArgumentException('Delivery notes must be 250 characters or fewer.');
        return trim($value);
    }
}
