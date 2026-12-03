<?php
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class SupplierMaintenance {
    public static function load(PDO $pdo, string $supplier, bool $lock = false): ?array {
        $q=$pdo->prepare('SELECT Supplier,LastUpdate,Active,TradeEnabled,TradeDisplayName,DeliveryRule,SupplierCutoff,ProcessingBufferMinutes FROM tbltyredataupdates WHERE Supplier=?'.($lock?' FOR UPDATE':''));
        $q->execute([$supplier]); $s=$q->fetch(PDO::FETCH_ASSOC);
        if(!$s) return null;
        $q=$pdo->prepare('SELECT OrderDay,CutoffTime,BeforeCutoffDeliveryDays,AfterCutoffDeliveryDays FROM tblsupplierdeliveryrules WHERE Supplier=? ORDER BY OrderDay'.($lock?' FOR UPDATE':''));
        $q->execute([$s['Supplier']]); $days=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $days[(int)$r['OrderDay']]=['cutoff'=>$r['CutoffTime']===null?null:(string)$r['CutoffTime'],'before'=>(int)$r['BeforeCutoffDeliveryDays'],'after'=>$r['AfterCutoffDeliveryDays']===null?null:(int)$r['AfterCutoffDeliveryDays']];
        }
        return ['supplier'=>$s['Supplier'],'last_update'=>$s['LastUpdate'],'legacy_rule'=>$s['DeliveryRule'],'legacy_cutoff'=>$s['SupplierCutoff'],'display_name'=>$s['TradeDisplayName'],'active'=>(int)$s['Active'],'trade'=>(int)$s['TradeEnabled'],'buffer'=>(int)$s['ProcessingBufferMinutes'],'days'=>$days];
    }
    public static function config(array $s): array {
        return ['active'=>$s['active'],'trade'=>$s['trade'],'buffer'=>$s['buffer'],'days'=>$s['days']];
    }
    public static function encode(array $data): string {return json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);}
    public static function revision(array $s): string {return hash('sha256',self::encode(self::config($s)));}
    private static function number($v,int $max,string $label): int {
        if(!is_string($v)||!preg_match('/\A[0-9]{1,5}\z/D',$v)||(int)$v>$max) throw new InvalidArgumentException('Invalid '.$label.'.');
        return (int)$v;
    }
    public static function validate(array $post): array {
        $active=self::number($post['active']??null,1,'active setting');
        $trade=self::number($post['trade']??null,1,'Trade setting');
        $buffer=self::number($post['buffer']??null,1439,'processing buffer (0–1439 minutes)');
        $raw=$post['days']??null; $days=[];
        if(!is_array($raw)||count($raw)!==7) throw new InvalidArgumentException('All seven days must be submitted.');
        for($i=1;$i<=7;$i++) {
            $r=$raw[$i]??null;
            if(!is_array($r)) throw new InvalidArgumentException('Missing day.');
            if(self::number($r['configured']??null,1,'day setting')===0) continue;
            $cutoff=$r['cutoff']??null; $after=$r['after']??null;
            if(!is_string($cutoff)||!is_string($after)) throw new InvalidArgumentException('Invalid day values.');
            $before=self::number($r['before']??null,255,'delivery days');
            if($cutoff==='') {
                if($after!=='') throw new InvalidArgumentException('Day '.$i.': leave after-cutoff days blank when there is no cutoff.');
                $days[$i]=['cutoff'=>null,'before'=>$before,'after'=>null];
            } else {
                if(!preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?\z/D',$cutoff)) throw new InvalidArgumentException('Day '.$i.': invalid cutoff.');
                if(strlen($cutoff)===5) $cutoff.=':00';
                $seconds=(int)substr($cutoff,0,2)*3600+(int)substr($cutoff,3,2)*60+(int)substr($cutoff,6,2);
                if($buffer*60 >= $seconds) throw new InvalidArgumentException('Day '.$i.': processing buffer must leave a cutoff after midnight.');
                $afterDays=$after===''?null:self::number($after,255,'after-cutoff days');
                if($afterDays!==null && $afterDays<$before) throw new InvalidArgumentException('Day '.$i.': after-cutoff delivery cannot be earlier than before-cutoff delivery.');
                $days[$i]=['cutoff'=>$cutoff,'before'=>$before,'after'=>$afterDays];
            }
        }
        if($active && $trade && count($days)!==7) throw new InvalidArgumentException('Configure all seven days before making an active supplier available to Trade.');
        return ['active'=>$active,'trade'=>$trade,'buffer'=>$buffer,'days'=>$days];
    }
    public static function save(PDO $pdo,array $actor,string $supplier,string $revision,array $next): bool {
        if(!in_array($actor['role_code']??'', ['system_admin','ltc_manager'],true)) throw new RuntimeException('Not authorised.');
        $pdo->beginTransaction();
        try {
            $current=self::load($pdo,$supplier,true);
            if(!$current||!hash_equals(self::revision($current),$revision)) throw new InvalidArgumentException('Settings changed since opening this page. Review the current values and try again.');
            $old=self::config($current);
            if($old===$next){$pdo->rollBack();return false;}
            $q=$pdo->prepare('UPDATE tbltyredataupdates SET Active=?,TradeEnabled=?,ProcessingBufferMinutes=? WHERE Supplier=?');
            $q->execute([$next['active'],$next['trade'],$next['buffer'],$supplier]);
            // Only explicitly changed days are written; preserve row IDs on update.
            $up=$pdo->prepare('INSERT INTO tblsupplierdeliveryrules (Supplier,OrderDay,CutoffTime,BeforeCutoffDeliveryDays,AfterCutoffDeliveryDays) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE CutoffTime=VALUES(CutoffTime),BeforeCutoffDeliveryDays=VALUES(BeforeCutoffDeliveryDays),AfterCutoffDeliveryDays=VALUES(AfterCutoffDeliveryDays)');
            $del=$pdo->prepare('DELETE FROM tblsupplierdeliveryrules WHERE Supplier=? AND OrderDay=?');
            foreach($next['days'] as $i=>$r) if(($old['days'][$i]??null)!==$r) $up->execute([$supplier,$i,$r['cutoff'],$r['before'],$r['after']]);
            foreach($old['days'] as $i=>$r) if(!isset($next['days'][$i])) $del->execute([$supplier,$i]);
            $saved=self::load($pdo,$supplier,true);
            if(!$saved||self::config($saved)!==$next) throw new RuntimeException('Readback mismatch.');
            $q=$pdo->prepare('INSERT INTO tblportalsupplieraudit (supplier,actor_user_id,actor_name,previous_values,new_values) VALUES (?,?,?,?,?)');
            $q->execute([$supplier,$actor['id'],$actor['username'],self::encode($old),self::encode($next)]);
            $id=$pdo->lastInsertId();
            $q=$pdo->prepare('SELECT supplier,actor_user_id,actor_name,previous_values,new_values FROM tblportalsupplieraudit WHERE id=?');$q->execute([$id]);$a=$q->fetch(PDO::FETCH_ASSOC);
            if(!$a||$a['supplier']!==$supplier||(int)$a['actor_user_id']!==(int)$actor['id']||$a['actor_name']!==$actor['username']||$a['previous_values']!==self::encode($old)||$a['new_values']!==self::encode($next)) throw new RuntimeException('Audit readback mismatch.');
            $pdo->commit();return true;
        } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
