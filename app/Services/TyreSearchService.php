<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;

/** Shared fitment lookup with separate staff and customer eligibility. */
final class TyreSearchService
{
    public static function validDimension(string $value): bool {
        return preg_match('/\A\d{1,4}(?:\.\d{1,2})?\z/D',$value) === 1;
    }
    public static function fitmentConditions(array $size): array {
        foreach (['w','p','r'] as $k) {
            if (!isset($size[$k]) || !is_string($size[$k]) || !self::validDimension($size[$k])) {
                throw new InvalidArgumentException('Select a complete tyre size.');
            }
        }
        return [['t.Width = ?', 't.Ratio = ?', 't.Diameter = ?'], [$size['w'],$size['p'],$size['r']]];
    }
    public static function parseSize(string $raw): array {
        $raw=trim($raw);
        if (preg_match('/\A(\d{3})(\d{2})(\d{2})\z/D',$raw,$m) ||
            preg_match('/\A(\d{1,4}(?:\.\d{1,2})?)\s*(?:\/\s*|\s+)(\d{1,4}(?:\.\d{1,2})?)\s*(?:\/\s*|(?:Z?R)\s*|\s+)(\d{1,4}(?:\.\d{1,2})?)\z/iD',$raw,$m)) {
            $size=['w'=>$m[1],'p'=>$m[2],'r'=>$m[3]];
            self::fitmentConditions($size);
            if (min(array_map('floatval',$size))>0) return $size;
        }
        throw new InvalidArgumentException('Enter a complete tyre size, for example 2055516 or 205/55R16.');
    }
    /** Restrict minimum stock to supported search quantities; do not expose stock counts. */
    public static function minimumQuantity($value): int {
        if (!is_string($value) || !in_array($value,['1','2','4'],true)) throw new InvalidArgumentException('Invalid minimum quantity.');
        return (int)$value;
    }
    /** Staff-only result set. Caller must enforce staff_search permission first. */
    public static function staffOffers(PDO $pdo,array $size,array $filters): array {
        [$where,$args]=self::fitmentConditions($size);
        $where[]='t.Stock >= ?'; $args[]=self::minimumQuantity($filters['minqty']??'1');
        $where[]='t.UnitBuyPrice > 0';
        $where[]='EXISTS (SELECT 1 FROM tbltyredataupdates u WHERE u.Supplier=t.Supplier AND u.Active=1)';
        foreach (['brand'=>'Manufacturer','supplier'=>'Supplier','speed'=>'Speed'] as $key=>$col) {
            $value=$filters[$key]??'';
            if (!is_string($value)||strlen($value)>120) throw new InvalidArgumentException('Invalid search filter.');
            if ($value!=='') { $where[]='UPPER(TRIM(t.'.$col.')) = UPPER(?)'; $args[]=$value; }
        }
        foreach (['fuel'=>'RollingRes','wet'=>'WetGrip'] as $key=>$col) {
            $value=$filters[$key]??'';
            if (!is_string($value)||($value!==''&&!preg_match('/\A[A-G]{1,7}\z/D',$value))) throw new InvalidArgumentException('Invalid label filter.');
            if ($value!=='') {
                $grades=str_split($value); $where[]='UPPER(TRIM(t.'.$col.')) IN ('.implode(',',array_fill(0,count($grades),'?')).')';
                $args=array_merge($args,$grades);
            }
        }
        $sql='SELECT t.EAN,t.Supplier,t.Manufacturer,t.TyreDesc,t.LTCClass,t.Speed,t.RollingRes,t.WetGrip,t.NoisePerf,t.UnitBuyPrice,t.Class,t.RunFlat,t.OEFitment FROM tbltyredata t WHERE '.implode(' AND ',$where).' ORDER BY t.UnitBuyPrice ASC,t.Supplier ASC,t.EAN ASC,t.TyreDesc ASC,t.Manufacturer ASC,t.LTCClass ASC,t.Speed ASC,t.RollingRes ASC,t.WetGrip ASC,t.NoisePerf ASC LIMIT 10001';
        $stmt=$pdo->prepare($sql); $stmt->execute($args); $rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>10000) throw new RuntimeException('Too many matches. Narrow your search.');
        return self::groupStaffOffers($rows);
    }
    /** Retain cheapest offer per nonempty EAN; never merge products with missing EANs. */
    public static function groupStaffOffers(array $rows): array {
        usort($rows,static function(array $a,array $b): int {
            $cmp=(float)$a['UnitBuyPrice']<=>(float)$b['UnitBuyPrice'];
            if ($cmp) return $cmp;
            foreach (['Supplier','EAN','TyreDesc','Manufacturer','LTCClass','Speed','RollingRes','WetGrip','NoisePerf'] as $k) {
                $cmp=strcmp((string)($a[$k]??''),(string)($b[$k]??'')); if ($cmp) return $cmp;
            }
            return 0;
        });
        $groups=[];$seen=[];
        foreach ($rows as $row) {
            if (!is_numeric($row['UnitBuyPrice']??null)||(float)$row['UnitBuyPrice']<=0) continue;
            $ean=trim((string)($row['EAN']??'')); $key='ean:'.$ean;
            if ($ean!==''&&isset($seen[$key])) {
                $i=$seen[$key]; $supplier='supplier:'.(string)$row['Supplier'];
                // Only the cheapest offer from each supplier for this EAN.
                if (!isset($groups[$i]['suppliers'][$supplier])) {
                    $groups[$i]['alternatives'][]=$row; $groups[$i]['suppliers'][$supplier]=true;
                }
                continue;
            }
            if ($ean!=='') $seen[$key]=count($groups);
            $groups[]=['best'=>$row,'alternatives'=>[],'suppliers'=>['supplier:'.(string)$row['Supplier']=>true]];
        }
        foreach ($groups as &$group) unset($group['suppliers']); unset($group);
        return $groups;
    }
}
