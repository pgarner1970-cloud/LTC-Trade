<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__.'/PricingPreview.php';

/** A per-request, server-side rule snapshot. Nothing from this class is sent directly to Trade clients. */
final class TradePricingRules
{
    public const FIELDS=['name','priority','enabled','rim_size','brand_key','tier_key','account_level','account_id','stock_source','method','fixed_pence','percent_bps','minimum_pence'];
    public static function brand(string $value): string { return strtoupper(trim((string)preg_replace('/\s+/u',' ',$value))); }
    public static function level(string $value): string {
        $v=strtoupper(trim($value));
        if (!preg_match('/\A[A-Z0-9][A-Z0-9_-]{0,39}\z/D',$v)) throw new InvalidArgumentException('Use a level code of 1–40 letters, numbers, underscores or hyphens.');
        return $v;
    }
    public static function tier(?string $value): ?string {
        $v=strtolower(trim((string)$value));
        return ['budget'=>'Budget','mid-range'=>'Mid-range','mid range'=>'Mid-range','midrange'=>'Mid-range','premium'=>'Premium'][$v]??null;
    }
    public static function integer($value,int $min,int $max,string $label): int {
        if ((!is_int($value)&&!is_string($value)) || !preg_match('/\A\d{1,10}\z/D',(string)$value) || (int)$value<$min || (int)$value>$max) throw new InvalidArgumentException('Invalid '.$label.'.');
        return (int)$value;
    }
    public static function rim($value): ?string {
        if ($value===null || $value==='') return null;
        $raw=trim((string)$value);
        if(preg_match('/\A([0-9]+\.[0-9]{2})0+\z/D',$raw,$m))$raw=$m[1];
        $p=PricingPreview::amount($raw,9900);
        if($p<100) throw new InvalidArgumentException('Invalid rim size.');
        return PricingPreview::decimal($p);
    }
    // Input uses pounds and percent; stored data uses integer pence and basis points.
    public static function fromForm(array $v): array {
        foreach(['name','priority','enabled','rim_size','brand_key','tier_key','account_level','account_id','stock_source','method','fixed','percentage','minimum'] as $k) {
            if(!is_string($v[$k]??null)||strlen($v[$k])>255) throw new InvalidArgumentException('Invalid rule input.');
        }
        $v['fixed_pence']=PricingPreview::amount(trim($v['fixed']),100000);
        $v['percent_bps']=PricingPreview::amount(trim($v['percentage']),100000);
        $v['minimum_pence']=PricingPreview::amount(trim($v['minimum']),100000);
        return self::normalize($v);
    }
    public static function normalize(array $v): array {
        $name=trim((string)($v['name']??''));
        if($name===''||strlen($name)>120||!preg_match('//u',$name))throw new InvalidArgumentException('Enter a rule name (up to 120 bytes).');
        $priority=self::integer($v['priority']??null,0,1000000,'priority');
        $enabled=self::integer($v['enabled']??null,0,1,'enabled status');
        $rim=self::rim($v['rim_size']??null);
        $brand=self::brand((string)($v['brand_key']??''));
        if(strlen($brand)>100||preg_match('/[\x00-\x1f\x7f]/',$brand))throw new InvalidArgumentException('Invalid manufacturer.');
        $tierRaw=trim((string)($v['tier_key']??''));$tier=self::tier($tierRaw);
        if($tierRaw!==''&&$tier===null)throw new InvalidArgumentException('Invalid tier.');
        $levelRaw=trim((string)($v['account_level']??''));$level=$levelRaw===''?null:self::level($levelRaw);
        $idRaw=$v['account_id']??null;$account=($idRaw===null||$idRaw==='')?null:self::integer($idRaw,1,2147483647,'Trade account');
        $source=trim((string)($v['stock_source']??''));if(!in_array($source,['','LTC','EXTERNAL'],true))throw new InvalidArgumentException('Invalid stock source.');
        $method=(string)($v['method']??'');if(!in_array($method,['fixed','percentage','combined'],true))throw new InvalidArgumentException('Invalid markup method.');
        $fixed=self::integer($v['fixed_pence']??null,0,100000,'fixed markup');
        $percent=self::integer($v['percent_bps']??null,0,100000,'percentage markup');
        $minimum=self::integer($v['minimum_pence']??null,0,100000,'minimum markup');
        if($method==='fixed')$percent=0;if($method==='percentage')$fixed=0;
        $criteria=[$rim,$brand?:null,$tier,$level,$account,$source?:null];
        $hasCriteria=count(array_filter($criteria,static fn($x)=>$x!==null))>0;
        if($priority===0&&($hasCriteria||$enabled!==1))throw new InvalidArgumentException('The default rule must stay enabled with no conditions and priority zero.');
        if($priority!==0&&!$hasCriteria)throw new InvalidArgumentException('Non-default rules must have at least one condition.');
        return array_combine(self::FIELDS,[$name,$priority,$enabled,...$criteria,$method,$fixed,$percent,$minimum]);
    }
    public static function readRules(PDO $pdo): array {
        return $pdo->query('SELECT * FROM tblportaltradepricingrules ORDER BY priority DESC')->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function activeRules(array $rows): array {
        $active=[];$priorities=[];$default=false;
        foreach($rows as $r){
            $n=self::normalize($r);
            if(isset($priorities[$n['priority']]))throw new RuntimeException('Duplicate rule priority.');
            $priorities[$n['priority']]=true;
            if($n['priority']===0)$default=true;
            if($n['enabled'])$active[]=$n+['id'=>(int)$r['id']];
        }
        if(!$default)throw new RuntimeException('Trade pricing default rule missing.');
        usort($active,static fn($a,$b)=>$b['priority']<=>$a['priority']);return $active;
    }
    public static function tierMap(array $rows): array {
        $map=[];foreach($rows as $row){$k=self::brand((string)$row['Manufacturer']);if($k==='')continue;$t=self::tier($row['banding']??null);if(array_key_exists($k,$map)&&$map[$k]!==$t)$map[$k]=null;else $map[$k]=$t;}
        return $map;
    }
    public static function choose(array $rules,array $context): array {
        foreach($rules as $r){
            foreach(['rim_size','brand_key','tier_key','account_level','account_id','stock_source'] as $k){if($r[$k]!==null&&$r[$k]!==($context[$k]??null))continue 2;}
            return $r;
        }
        throw new RuntimeException('No matching Trade pricing rule.');
    }
    public static function calculate(array $rules,array $context,int $cost): array {
        $r=self::choose($rules,$context);
        return PricingPreview::calculate($cost,$r['method'],$r['fixed_pence'],$r['percent_bps'],$r['minimum_pence'])+['rule_id'=>$r['id'],'rule_name'=>$r['name']];
    }
    public static function readLevel(PDO $pdo,int $userId): string {
        $q=$pdo->prepare('SELECT level_code FROM tblportaltradeaccountpricing WHERE user_id=?');$q->execute([$userId]);$v=$q->fetchColumn();return $v===false?'STANDARD':self::level((string)$v);
    }
    public static function load(PDO $pdo,int $userId): array {
        // Explicit classifications only. Missing/conflicting data does not imply Budget.
        $rules=self::activeRules(self::readRules($pdo));
        $tiers=self::tierMap($pdo->query('SELECT Manufacturer,banding FROM tblmanufacturers')->fetchAll(PDO::FETCH_ASSOC));
        return ['rules'=>$rules,'tiers'=>$tiers,'account_id'=>$userId,'account_level'=>self::readLevel($pdo,$userId)];
    }
    public static function context(array $snapshot,array $row): array {
        $brand=self::brand((string)$row['Manufacturer']);
        try{$rim=self::rim($row['Diameter']);}catch(InvalidArgumentException $e){$rim=null;}
        return ['rim_size'=>$rim,'brand_key'=>$brand,'tier_key'=>$snapshot['tiers'][$brand]??null,'account_id'=>$snapshot['account_id'],'account_level'=>$snapshot['account_level'],'stock_source'=>strtoupper(trim((string)$row['Supplier']))==='LTC'?'LTC':'EXTERNAL'];
    }
    public static function quote(array $snapshot,array $row): string {
        $cost=PricingPreview::amount((string)$row['PricingCost']);
        if($cost<1)throw new RuntimeException('Invalid rounded unit buy cost.');
        $result=self::calculate($snapshot['rules'],self::context($snapshot,$row),$cost);
        return PricingPreview::decimal($result['sell']);
    }
}
