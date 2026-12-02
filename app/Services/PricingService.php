<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use RuntimeException;
require_once __DIR__.'/TradePricingRules.php';
/** Central pricing entry point. The legacy rim table is only read in rollback mode or legacy review. */
final class PricingService
{
    public const TRADE_UNIT_SQL='ROUND(t.UnitBuyPrice + r.rimMarkupTrade, 2)';
    public static function rulesEnabled(): bool {return getenv('PORTAL_TRADE_PRICING_RULES')==='1';}
    public static function snapshot(PDO $pdo,int $userId): ?array {return self::rulesEnabled()?TradePricingRules::load($pdo,$userId):null;}
    public static function selectPrice(?array $snapshot): string {return $snapshot===null?self::TRADE_UNIT_SQL.' AS UnitTrade':'CAST(ROUND(t.UnitBuyPrice,2) AS DECIMAL(12,2)) AS PricingCost,t.Diameter';}
    public static function rimJoin(?array $snapshot): string {return $snapshot===null?' JOIN tblrim r ON t.Diameter=r.rimDesc ': ' ';}
    public static function price(?array $snapshot,array $row): string {
        if($snapshot!==null)return TradePricingRules::quote($snapshot,$row);
        if(!isset($row['UnitTrade'])||!is_numeric($row['UnitTrade'])||(float)$row['UnitTrade']<=0)throw new RuntimeException('Invalid legacy Trade price.');
        return number_format((float)$row['UnitTrade'],2,'.','');
    }
    public static function priceRows(?array $snapshot,array $rows): array {
        $priced=[];foreach($rows as $row){if($snapshot===null && (float)($row['UnitTrade']??0)<=0)continue;if($snapshot!==null&&(float)($row['PricingCost']??0)<=0)continue;$row['UnitTrade']=self::price($snapshot,$row);$priced[]=$row;}
        if($snapshot!==null)usort($priced,static fn($a,$b)=>strcmp((string)$a['EAN'],(string)$b['EAN'])?:((float)$a['UnitTrade']<=>(float)$b['UnitTrade'])?:strcmp((string)$a['Supplier'],(string)$b['Supplier']));
        return $priced;
    }
    public static function offer(PDO $pdo,?array $snapshot,string $ean,string $supplier): ?array {
        $q=$pdo->prepare('SELECT t.EAN,t.Supplier,t.Manufacturer,t.TyreDesc,t.Stock,t.UnitBuyPrice,'.self::selectPrice($snapshot).' FROM tbltyredata t'.self::rimJoin($snapshot).'JOIN tbltyredataupdates u ON u.Supplier=t.Supplier WHERE t.EAN=? AND t.Supplier=? AND t.UnitBuyPrice>0 AND t.Stock>0 AND u.Active=1 AND u.TradeEnabled=1 ORDER BY t.UnitBuyPrice ASC LIMIT 101');
        $q->execute([$ean,$supplier]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>100)throw new RuntimeException('Ambiguous stock records.');
        return self::priceRows($snapshot,$rows)[0]??null;
    }
    public static function rimMarkups(PDO $pdo): array {
        return $pdo->query('SELECT r.rimRef,r.rimDesc,r.rimType,r.rimMarkupTrade,r.rimMarkupMailOrder,'.self::TRADE_UNIT_SQL.' AS ExampleTrade,(SELECT COUNT(*) FROM tblrim d WHERE d.rimDesc=r.rimDesc) AS RimMatches FROM tblrim r CROSS JOIN (SELECT CAST(50.00 AS DECIMAL(12,2)) AS UnitBuyPrice) t ORDER BY r.rimDesc,r.rimRef')->fetchAll(PDO::FETCH_ASSOC);
    }
}
