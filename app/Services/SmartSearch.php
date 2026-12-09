<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
require_once __DIR__.'/TyreSearchService.php';
require_once __DIR__.'/TyreAttributes.php';
require_once __DIR__.'/CustomerPricing.php';
require_once __DIR__.'/../../functions/deliveryfunctions.php';
/** Read-only catalogue helpers and explicitly projected staff results. */
final class SmartSearch {
    public static function fitments(PDO $pdo,string $prefix,bool $staff): array {
        if(!preg_match('/\A[0-9]{3,7}\z/D',$prefix))return [];
        $where=['t.Width=?','t.Stock>0','t.UnitBuyPrice>0','EXISTS (SELECT 1 FROM tbltyredataupdates u WHERE u.Supplier=t.Supplier AND u.Active=1'.($staff?'':' AND u.TradeEnabled=1').')'];
        $args=[substr($prefix,0,3)];
        if(strlen($prefix)>3){$where[]='CAST(t.Ratio AS CHAR) LIKE ?';$args[]=substr($prefix,3,2).'%';}
        if(strlen($prefix)>5){$where[]='CAST(t.Diameter AS CHAR) LIKE ?';$args[]=substr($prefix,5).'%';}
        if(!$staff)$where[]="t.EAN IS NOT NULL AND t.EAN<>''";
        $q=$pdo->prepare('SELECT DISTINCT t.Width,t.Ratio,t.Diameter FROM tbltyredata t WHERE '.implode(' AND ',$where).' ORDER BY t.Width,t.Ratio,t.Diameter LIMIT 30');$q->execute($args);
        $out=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$s=[];foreach(['Width','Ratio','Diameter'] as $k){$v=(string)$r[$k];if(strpos($v,'.')!==false)$v=rtrim(rtrim($v,'0'),'.');if(!TyreSearchService::validDimension($v)||(float)$v<=0)continue 2;$s[]=$v;}$out[]=implode('/',array_slice($s,0,2)).'R'.$s[2];}return array_values(array_unique($out));
    }
    public static function tierMap(array $rows): array {
        $map=[];foreach($rows as $r){$key=strtoupper(TyreAttributes::brand((string)$r['Manufacturer']));if($key==='')continue;$v=strtolower(trim((string)($r['banding']??'')));$tier=['budget'=>'Budget','mid-range'=>'Mid-Range','mid range'=>'Mid-Range','midrange'=>'Mid-Range','premium'=>'Premium'][$v]??null;if(array_key_exists($key,$map)&&$map[$key]!==$tier)$map[$key]=null;else $map[$key]=$tier;}// LTC promotes Maxxis as mid-range; override only in the new portal.
        $map['MAXXIS']='Mid-Range'; return $map;
    }
    public static function staffResults(PDO $pdo,array $size,string $supplier,bool $customer,string $minqty='1',string $availability='all'): array {
        $markup=CustomerPricing::staffMarkup($pdo,$size['r']);
        $groups=TyreSearchService::staffOffers($pdo,$size,['supplier'=>$customer?'':$supplier,'minqty'=>$minqty]);
        if(count($groups)>2000)throw new InvalidArgumentException('Too many matches. Narrow your search.');
        $now=new \DateTimeImmutable('now',new \DateTimeZone('Europe/London'));
        $dates=[]; $eligible=[];
        foreach($groups as $g){
            $offers=[];
            foreach(array_merge([$g['best']],$g['alternatives']) as $r){
                $source=(string)$r['Supplier'];
                if(!array_key_exists($source,$dates))$dates[$source]=\trade_delivery_estimate($pdo,$source,$now,false);
                if(!\trade_delivery_matches($dates[$source],$availability,$now))continue;
                $r['delivery']=$dates[$source];$offers[]=$r;
            }
            if($offers)$eligible[]=['best'=>array_shift($offers),'alternatives'=>$offers];
        }
        return self::projectStaff($eligible,$markup,$customer);
    }
    public static function projectStaff(array $groups,?array $markup,bool $customer): array {
        $out=[];foreach($groups as $g){$r=$g['best'];$row=[];foreach(['EAN','Manufacturer','TyreDesc','LTCClass','Speed','RollingRes','WetGrip','NoisePerf'] as $k)$row[$k]=(string)($r[$k]??'');
            $row=array_replace($row,TyreAttributes::publicFields($r));
            $row['UnitRetail']=CustomerPricing::staffQuote($r['UnitBuyPrice'],$markup);$row['DeliveryDate']=$r['delivery']['date']??null;$row['DeliveryLabel']=\trade_delivery_label($r['delivery']??null);
            if(!$customer){$row['Supplier']=(string)$r['Supplier'];$row['UnitBuyPrice']=number_format((float)$r['UnitBuyPrice'],2,'.','');$row['Alternatives']=[];foreach($g['alternatives'] as $a)$row['Alternatives'][]=['Supplier'=>(string)$a['Supplier'],'UnitBuyPrice'=>number_format((float)$a['UnitBuyPrice'],2,'.',''),'UnitRetail'=>CustomerPricing::staffQuote($a['UnitBuyPrice'],$markup),'DeliveryDate'=>$a['delivery']['date']??null,'DeliveryLabel'=>\trade_delivery_label($a['delivery']??null)];}
            $out[]=$row;
        }return $out;
    }
}
