<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
require_once __DIR__.'/RimTradePricing.php';
/** LTC direct retail pricing, independent of Trade, garage markup and legacy Admin. */
final class RimRetailPricing {
    public static function load(PDO $pdo): array {
        return RimTradePricing::index($pdo->query('SELECT rim_size,method,markup_value,revision FROM tblportalretailrimpricing ORDER BY rim_size')->fetchAll(PDO::FETCH_ASSOC),false);
    }
    public static function rule(array $snapshot,string $rim): ?array {
        try {$key=RimTradePricing::rim($rim);} catch(InvalidArgumentException $e) {$key='0.00';}
        return $snapshot[$key]??$snapshot['0.00']??null;
    }
    public static function calculate(int $cost,array $rule): array {
        $price=RimTradePricing::calculate($cost,$rule);
        $vat=intdiv($price['sell']*20+50,100);
        return ['markup'=>$price['markup'],'sell'=>$price['sell'],'vat'=>$vat,'total'=>$price['sell']+$vat];
    }
}
