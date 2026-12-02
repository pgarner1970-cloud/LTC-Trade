<?php
declare(strict_types=1);
namespace App\Services;

use PDO;

/** Shared pricing policy. Keep database decimal/rounding semantics and existing rim join. */
final class PricingService
{
    // Fixed internal SQL fragment, never assembled from user input.
    // All three live Trade price queries use t (tyre) and r (rim) aliases.
    public const TRADE_UNIT_SQL = 'ROUND(t.UnitBuyPrice + r.rimMarkupTrade, 2)';

    /** Existing configuration only; no write operations or new pricing rules. */
    public static function rimMarkups(PDO $pdo): array
    {
        // Use the identical price expression against a clearly labelled synthetic £50 cost.
        // Derived table contains one row, so every configured rim is returned once.
        $sql = 'SELECT r.rimRef, r.rimDesc, r.rimType, r.rimMarkupTrade, r.rimMarkupMailOrder, '
            . self::TRADE_UNIT_SQL . ' AS ExampleTrade, '
            . '(SELECT COUNT(*) FROM tblrim d WHERE d.rimDesc = r.rimDesc) AS RimMatches '
            . 'FROM tblrim r CROSS JOIN (SELECT CAST(50.00 AS DECIMAL(12,2)) AS UnitBuyPrice) t '
            . 'ORDER BY r.rimDesc, r.rimRef';
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}
