<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__.'/PricingPreview.php';

/** Independent Trade-only rim pricing. No tier, brand, account or priority conditions. */
final class RimTradePricing
{
    public static function rim($value): string {
        if(!is_string($value) && !is_int($value) && !is_float($value)) throw new InvalidArgumentException('Invalid rim size.');
        $raw=trim((string)$value);
        if(preg_match('/\A([0-9]+\.[0-9]{2})0+\z/D',$raw,$m)) $raw=$m[1];
        $n=PricingPreview::amount($raw,9900);
        if($n!==0 && $n<100) throw new InvalidArgumentException('Rim size must be between 1 and 99 inches.');
        return PricingPreview::decimal($n);
    }
    public static function normalize(array $row): array {
        $rim=self::rim($row['rim_size']??null);
        $method=$row['method']??null;
        if(!in_array($method,['fixed','percentage'],true)) throw new InvalidArgumentException('Choose fixed amount or percentage.');
        $value=self::integer($row['markup_value']??null,0,100000,'markup value');
        $revision=self::integer($row['revision']??null,1,2147483646,'revision');
        return ['rim_size'=>$rim,'method'=>$method,'markup_value'=>$value,'revision'=>$revision];
    }
    public static function integer($value,int $min,int $max,string $label): int {
        if((!is_int($value)&&!is_string($value)) || !preg_match('/\A[0-9]{1,10}\z/D',(string)$value) || (int)$value<$min || (int)$value>$max) throw new InvalidArgumentException('Invalid '.$label.'.');
        return (int)$value;
    }
    public static function fromForm(string $method,string $value): array {
        if(!in_array($method,['fixed','percentage'],true)) throw new InvalidArgumentException('Choose fixed amount or percentage.');
        return ['method'=>$method,'markup_value'=>PricingPreview::amount(trim($value),100000)];
    }
    public static function index(array $rows,bool $requireFallback=true): array {
        $map=[];
        foreach($rows as $raw){
            $r=self::normalize($raw); $key=$r['rim_size'];
            if(isset($map[$key])) throw new RuntimeException('Duplicate rim markup.');
            $map[$key]=$r;
        }
        if(!$map || ($requireFallback && (!isset($map['0.00']) || count($map)<2))) throw new RuntimeException('Rim pricing is incomplete.');
        return $map;
    }
    public static function load(PDO $pdo): array {
        return self::index($pdo->query('SELECT rim_size,method,markup_value,revision FROM tblportaltraderimpricing ORDER BY rim_size')->fetchAll(PDO::FETCH_ASSOC));
    }
    public static function calculate(int $cost,array $rule): array {
        $r=self::normalize($rule);
        return PricingPreview::calculate($cost,$r['method'],$r['method']==='fixed'?$r['markup_value']:0,$r['method']==='percentage'?$r['markup_value']:0,0);
    }
    public static function quote(array $snapshot,array $row): string {
        $cost=PricingPreview::amount((string)($row['PricingCost']??''));
        if($cost<1) throw new RuntimeException('Invalid rounded unit buy cost.');
        try {$rim=self::rim($row['Diameter']??null);} catch(InvalidArgumentException $e) {$rim='0.00';}
        $r=$snapshot[$rim]??$snapshot['0.00'];
        return PricingPreview::decimal(self::calculate($cost,$r)['sell']);
    }
    public static function label(array $r): string {
        return $r['method']==='fixed'?PricingPreview::money($r['markup_value']):PricingPreview::decimal($r['markup_value']).'%';
    }
    public static function rimLabel(string $rim): string {return $rim==='0.00'?'Other / unmapped sizes':rtrim(rtrim($rim,'0'),'.').' inches';}
}
