<?php
declare(strict_types=1);
namespace App\Services;

/** Select exactly one eligible offer per EAN before projection or token issuance. */
final class TradeOfferSelection
{
    public static function select(array $eligible): array
    {
        $best = [];
        foreach ($eligible as $row) {
            $ean = trim((string)($row['EAN'] ?? ''));
            if ($ean === '' || !is_numeric($row['UnitTrade'] ?? null) || (float)$row['UnitTrade'] <= 0) continue;
            $key = 'ean:' . strtoupper($ean);
            if (!isset($best[$key]) || self::compare($row, $best[$key]) < 0) $best[$key] = $row;
        }
        return array_values($best);
    }

    private static function compare(array $a, array $b): int
    {
        // Own stock takes precedence, but only after stock and delivery eligibility.
        $priority = (int)(strcasecmp(trim((string)$b['Supplier']), 'LTC') === 0)
                  - (int)(strcasecmp(trim((string)$a['Supplier']), 'LTC') === 0);
        if ($priority !== 0) return $priority;
        $price = (float)$a['UnitTrade'] <=> (float)$b['UnitTrade'];
        if ($price !== 0) return $price;
        // On a price tie, favour earlier delivery, then available stock, then stable supplier code.
        $date = strcmp((string)$a['delivery']['date'], (string)$b['delivery']['date']);
        if ($date !== 0) return $date;
        $stock = (int)$b['Stock'] <=> (int)$a['Stock'];
        return $stock ?: strcmp((string)$a['Supplier'], (string)$b['Supplier']);
    }
}
