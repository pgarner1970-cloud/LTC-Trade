<?php
declare(strict_types=1);
namespace App\Services;

use InvalidArgumentException;

/** Draft calculations only. Never used by live search, basket or checkout. */
final class PricingPreview
{
    public static function amount(string $value, int $max = 100000000): int
    {
        if (!preg_match('/\A[0-9]{1,7}(?:\.[0-9]{1,2})?\z/', $value)) throw new InvalidArgumentException('Enter a non-negative amount with up to two decimal places.');
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $n = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        if ($n > $max) throw new InvalidArgumentException('Amount exceeds the allowed preview or editing limit.');
        return $n;
    }
    public static function decimal(int $pence): string { return sprintf('%d.%02d', intdiv($pence, 100), $pence % 100); }
    public static function money(int $pence): string { return '£' . number_format($pence / 100, 2); }
    public static function calculate(int $cost, string $method, int $fixed, int $percent, int $minimum): array
    {
        if ($cost < 0 || $cost > 100000000 || $fixed < 0 || $fixed > 100000000 || $percent < 0 || $percent > 100000 || $minimum < 0 || $minimum > 100000000) throw new InvalidArgumentException('Invalid preview values.');
        // Percentage is markup on buy cost, not margin. Round half-up to whole pence.
        $percentage = intdiv($cost * $percent + 5000, 10000);
        // Keep strict method matching while supporting PHP 7.4.
        if ($method === 'fixed') {
            $markup = $fixed;
        } elseif ($method === 'percentage') {
            $markup = $percentage;
        } elseif ($method === 'combined') {
            $markup = $fixed + $percentage;
        } else {
            throw new InvalidArgumentException('Choose a valid markup method.');
        }
        $markup = max($markup, $minimum);
        return ['markup'=>$markup, 'sell'=>$cost+$markup];
    }
}
