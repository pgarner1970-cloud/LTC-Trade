<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__.'/TyreAttributes.php';

final class ManufacturerMaintenance {
    public const TIERS=['Budget','Mid-range','Premium'];
    public static function key(string $name): string {return strtoupper(TyreAttributes::brand($name));}
    public static function rawKey(string $name): string {return strtoupper(trim($name));}
    public static function tier($value): ?string {
        return ['budget'=>'Budget','mid-range'=>'Mid-range','mid range'=>'Mid-range','midrange'=>'Mid-range','premium'=>'Premium'][strtolower(trim((string)$value))]??null;
    }
    public static function placeholder(string $key): bool {return in_array($key,['','-','BUDGET','MISC','UNKNOWN','N/A','NA'],true);}
    public static function mappings(PDO $pdo,bool $lock=false): array {
        return $pdo->query('SELECT Manufacturer,banding FROM tblmanufacturers'.($lock?' FOR UPDATE':''))->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function stock(PDO $pdo): array {
        return $pdo->query('SELECT MIN(Manufacturer) AS Manufacturer,COUNT(*) AS products,SUM(CASE WHEN Stock>0 THEN 1 ELSE 0 END) AS available FROM tbltyredata GROUP BY BINARY Manufacturer')->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function groups(array $mappings,array $stock): array {
        $groups=[];
        foreach ($mappings as $r) {
            $name=(string)($r['Manufacturer']??'');$key=self::key($name);
            $groups[$key]['mappings'][]=['name'=>$r['Manufacturer'],'banding'=>$r['banding']];
            $groups[$key]['names'][$name]=true;
        }
        foreach ($stock as $r) {
            $name=(string)($r['Manufacturer']??'');$key=self::key($name);
            $groups[$key]['stock'][$name]=($groups[$key]['stock'][$name]??0)+(int)$r['products'];
            $groups[$key]['available']=($groups[$key]['available']??0)+(int)$r['available'];
            $groups[$key]['names'][$name]=true;
        }
        $similar=[];
        foreach ($groups as $key=>&$g) {
            $key=(string)$key;
            $g['key']=$key;$g['mappings']=$g['mappings']??[];$g['stock']=$g['stock']??[];
            $g['names']=array_map('strval',array_keys($g['names']));sort($g['names'],SORT_STRING);
            $g['available']=$g['available']??0;$g['products']=array_sum($g['stock']);
            $g['label']=TyreAttributes::brand($g['names'][0]);
            $g['placeholder']=self::placeholder($key);
            $g['related']=[];
            usort($g['mappings'],static function($a,$b){return strcmp(serialize($a),serialize($b));});
            $values=[];$mapped=[];
            foreach($g['mappings'] as $m){$values[]=self::tier($m['banding']);$mapped[self::rawKey((string)$m['name'])]=true;}
            $values=array_values(array_unique($values,SORT_REGULAR));
            $g['tier']=count($values)===1?$values[0]:null;
            $g['conflict']=count($values)>1;
            $g['missing']=[];
            foreach($g['names'] as $name) if(!isset($mapped[self::rawKey($name)]))$g['missing'][]=$name;
            $g['duplicate']=count($g['names'])>1 || count($g['mappings'])>count($mapped);
            $g['revision']=hash('sha256',serialize([$g['names'],$g['mappings']]));
            if(!$g['placeholder']){
                $signature=preg_replace('/[^A-Z0-9]/','',$key);
                if($signature!=='')$similar[$signature][]=$key;
            }
        }unset($g);
        foreach($similar as $keys)if(count($keys)>1)foreach($keys as $key){$groups[$key]['related']=array_values(array_diff($keys,[$key]));$groups[$key]['duplicate']=true;}
        uasort($groups,static function($a,$b){return strnatcasecmp($a['label'],$b['label']);});
        return $groups;
    }
    public static function ready(PDO $pdo): bool {
        // Refuse writes if either table cannot participate in a rollback.
        $rows=$pdo->query("SELECT LOWER(TABLE_NAME) AS name,UPPER(ENGINE) AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LOWER(TABLE_NAME) IN ('tblmanufacturers','tblportalmanufactureraudit')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if(($rows['tblmanufacturers']??'')!=='INNODB'||($rows['tblportalmanufactureraudit']??'')!=='INNODB')return false;
        $pdo->query('SELECT id,brand_key,actor_user_id,actor_name,previous_values,new_values,created_at FROM tblportalmanufactureraudit LIMIT 0');
        return true;
    }
    public static function save(PDO $pdo,array $actor,string $key,string $revision,string $tier): bool {
        if(!in_array($actor['role_code']??'', ['system_admin','ltc_manager'],true))throw new InvalidArgumentException('Manufacturer maintenance access required.');
        if(!in_array($tier,self::TIERS,true)||self::placeholder($key)||strlen($key)>200||!preg_match('/\A[a-f0-9]{64}\z/D',$revision))throw new InvalidArgumentException('Invalid manufacturer or tier.');
        if(!self::ready($pdo))throw new InvalidArgumentException('Transactional tables and audit migration are required before editing.');
        if($pdo->getAttribute(PDO::ATTR_ERRMODE)!==PDO::ERRMODE_EXCEPTION)throw new RuntimeException('Exception-mode PDO required.');
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        try {
            $before=self::groups(self::mappings($pdo,true),self::stock($pdo))[$key]??null;
            if(!$before||!hash_equals($before['revision'],$revision))throw new InvalidArgumentException('The manufacturer mappings have changed. Reload and review before saving.');
            $change=false;
            $update=$pdo->prepare('UPDATE tblmanufacturers SET banding=? WHERE BINARY Manufacturer=BINARY ?');
            $insert=$pdo->prepare('INSERT INTO tblmanufacturers (Manufacturer,banding) VALUES (?,?)');
            $done=[];
            foreach($before['mappings'] as $r){
                $name=$r['name'];if($name===null||trim((string)$name)==='')throw new InvalidArgumentException('Blank manufacturer names cannot be edited.');
                if($r['banding']!==$tier&&!isset($done[$name])){$update->execute([$tier,$name]);$done[$name]=true;$change=true;}
            }
            // Keep the original supplier spellings available to legacy exact-name lookups.
            $added=0;$missing=[];
            foreach($before['missing'] as $name){$raw=self::rawKey($name);if($raw===''||isset($missing[$raw]))continue;$insert->execute([$name,$tier]);$missing[$raw]=true;$added++;$change=true;}
            $after=self::groups(self::mappings($pdo,true),self::stock($pdo))[$key]??null;
            if(!$after||$after['tier']!==$tier||$after['conflict']||$after['missing']||count($after['mappings'])!==count($before['mappings'])+$added)throw new RuntimeException('Manufacturer readback mismatch.');
            foreach($after['mappings'] as $r)if($r['banding']!==$tier)throw new RuntimeException('Manufacturer tier readback mismatch.');
            if($change){
                $audit=$pdo->prepare('INSERT INTO tblportalmanufactureraudit (brand_key,actor_user_id,actor_name,previous_values,new_values) VALUES (?,?,?,?,?)');
                $old=json_encode($before['mappings'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $new=json_encode($after['mappings'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                $audit->execute([$key,$actor['id'],$actor['username'],$old,$new]);
                $id=$pdo->lastInsertId();$verify=$pdo->prepare('SELECT brand_key,actor_user_id,actor_name,previous_values,new_values FROM tblportalmanufactureraudit WHERE id=?');$verify->execute([$id]);$r=$verify->fetch(PDO::FETCH_ASSOC);
                if(!$r||$r['brand_key']!==$key||(int)$r['actor_user_id']!==(int)$actor['id']||$r['actor_name']!==$actor['username']||$r['previous_values']!==$old||$r['new_values']!==$new)throw new RuntimeException('Manufacturer audit readback mismatch.');
            }
            $pdo->commit();return $change;
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
