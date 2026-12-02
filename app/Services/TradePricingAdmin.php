<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use RuntimeException;
use InvalidArgumentException;
require_once __DIR__.'/TradePricingRules.php';
require_once __DIR__.'/AccountSecurity.php';

/** Only Trade-specific rules, assignments and history are writable. */
final class TradePricingAdmin
{
    public static function mayEdit(array $actor): bool {return getenv('PORTAL_TRADE_PRICING_EDITS')==='1'&&($actor['role_code']??'')==='system_admin'&&($actor['usertype']??'')==='A';}
    public static function reason(string $v): string {$v=trim($v);if(strlen($v)<5||strlen($v)>255||!preg_match('//u',$v))throw new InvalidArgumentException('Enter a reason (5–255 bytes).');return $v;}
    public static function row(PDO $pdo,int $id,bool $lock=false): ?array {
        $q=$pdo->prepare('SELECT * FROM tblportaltradepricingrules WHERE id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public static function accountRow(PDO $pdo,int $id,bool $lock=false): ?array {
        $q=$pdo->prepare('SELECT user_id,level_code,revision FROM tblportaltradeaccountpricing WHERE user_id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public static function revision(?array $r): int {return $r===null?0:(int)$r['revision'];}
    public static function customers(PDO $pdo): array {return $pdo->query("SELECT id,username,description FROM tblusers WHERE usertype='T' ORDER BY username")->fetchAll(PDO::FETCH_ASSOC);}
    private static function ensureCustomer(PDO $pdo,int $id): void {
        $q=$pdo->prepare("SELECT id FROM tblusers WHERE id=? AND usertype='T' FOR UPDATE");$q->execute([$id]);if(!$q->fetchColumn())throw new InvalidArgumentException('Trade account no longer exists.');
    }
    private static function checkEngines(PDO $pdo): void {
        $tables=['tblportaltradepricingrules','tblportaltradeaccountpricing','tblportaltradepricinghistory','tblusers','tblportaluseraccess','tblportaluseraudit','tblportaltotp'];
        $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');$q->execute($tables);$engines=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach($tables as $t)if(strcasecmp((string)($engines[$t]??''),'InnoDB')!==0)throw new RuntimeException('Transactional pricing tables required.');
    }
    private static function checkActor(PDO $pdo,array $actor,string $password): void {
        if(!self::mayEdit($actor)||strlen($password)>1024||strpos($password,"\0")!==false)throw new InvalidArgumentException('Editing is disabled or not authorised.');
        $u=\AccountSecurity::lockUser($pdo,(int)$actor['id']);
        $q=$pdo->prepare('SELECT factor_id FROM tblportaltotp WHERE user_id=? FOR UPDATE');$q->execute([$actor['id']]);$factor=$q->fetchColumn();
        if(!$u||!\portal_account_active($u)||!self::mayEdit($u)||$u['username']!==$actor['username']||!hash_equals((string)($_SESSION['portal_auth_proof']??''),hash('sha256',$u['hash']))||(string)$u['access_revision']!==($_SESSION['portal_access_revision']??null)||($factor===false?null:$factor)!==($_SESSION['portal_factor_id']??null)||!password_verify($password,$u['hash']))throw new InvalidArgumentException('Password confirmation or current permissions failed.');
    }
    private static function audit(PDO $pdo,int $actor,string $type,int $id,?array $before,array $after,string $reason): void {
        $old=json_encode($before,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$new=json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $q=$pdo->prepare('INSERT INTO tblportaltradepricinghistory (actor_user_id,object_type,object_id,previous_values,new_values,reason) VALUES (?,?,?,?,?,?)');$q->execute([$actor,$type,$id,$old,$new,$reason]);$audit=$pdo->lastInsertId();
        $q=$pdo->prepare('SELECT actor_user_id,object_type,object_id,previous_values,new_values,reason FROM tblportaltradepricinghistory WHERE id=?');$q->execute([$audit]);$a=$q->fetch(PDO::FETCH_ASSOC);
        if(!$a||(int)$a['actor_user_id']!==$actor||$a['object_type']!==$type||(int)$a['object_id']!==$id||$a['previous_values']!==$old||$a['new_values']!==$new||$a['reason']!==$reason)throw new RuntimeException('Pricing audit readback mismatch.');
    }
    public static function saveRule(PDO $pdo,array $actor,int $id,int $revision,array $data,string $reason,string $password): int {
        $data=TradePricingRules::normalize($data);$reason=self::reason($reason);self::checkEngines($pdo);$pdo->beginTransaction();
        try{
            self::checkActor($pdo,$actor,$password);
            if($data['account_id']!==null)self::ensureCustomer($pdo,$data['account_id']);
            // Serialize changes to rules, including creation; lock in priority order.
            $rows=$pdo->query('SELECT * FROM tblportaltradepricingrules ORDER BY priority FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
            TradePricingRules::activeRules($rows);$old=null;
            foreach($rows as $r){if((int)$r['id']===$id)$old=$r;elseif((int)$r['priority']===$data['priority'])throw new InvalidArgumentException('That priority is already assigned to another rule.');}
            if(($id>0&&$old===null)||self::revision($old)!==$revision)throw new InvalidArgumentException('Rule changed. Reload and preview again.');
            if(($old!==null&&(int)$old['priority']===0)!==($data['priority']===0))throw new InvalidArgumentException('The existing default rule cannot be replaced or changed into a conditional rule.');
            if($old&&TradePricingRules::normalize($old)===$data)throw new InvalidArgumentException('No rule changes to save.');
            $fields=TradePricingRules::FIELDS;
            if($id===0){$q=$pdo->prepare('INSERT INTO tblportaltradepricingrules ('.implode(',',$fields).') VALUES ('.implode(',',array_fill(0,count($fields),'?')).')');$q->execute(array_values($data));$id=(int)$pdo->lastInsertId();}
            else{$q=$pdo->prepare('UPDATE tblportaltradepricingrules SET '.implode(',',array_map(static fn($f)=>$f.'=?',$fields)).',revision=revision+1 WHERE id=? AND revision=?');$q->execute([...array_values($data),$id,$revision]);if($q->rowCount()!==1)throw new RuntimeException('Rule write mismatch.');}
            $saved=self::row($pdo,$id,true);
            if(!$saved||TradePricingRules::normalize($saved)!==$data||self::revision($saved)!==($old?$revision+1:1))throw new RuntimeException('Pricing rule readback mismatch.');
            self::audit($pdo,(int)$actor['id'],'rule',$id,$old,$saved,$reason);$pdo->commit();return $id;
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function saveLevel(PDO $pdo,array $actor,int $id,int $revision,string $level,string $reason,string $password): void {
        $level=TradePricingRules::level($level);$reason=self::reason($reason);self::checkEngines($pdo);$pdo->beginTransaction();
        try{
            self::checkActor($pdo,$actor,$password);self::ensureCustomer($pdo,$id);$old=self::accountRow($pdo,$id,true);
            if(self::revision($old)!==$revision)throw new InvalidArgumentException('Account pricing changed. Reload and preview again.');
            if(($old['level_code']??'STANDARD')===$level)throw new InvalidArgumentException('No level change to save.');
            if($old===null){$q=$pdo->prepare('INSERT INTO tblportaltradeaccountpricing (user_id,level_code) VALUES (?,?)');$q->execute([$id,$level]);}
            else{$q=$pdo->prepare('UPDATE tblportaltradeaccountpricing SET level_code=?,revision=revision+1 WHERE user_id=? AND revision=?');$q->execute([$level,$id,$revision]);if($q->rowCount()!==1)throw new RuntimeException('Account level write mismatch.');}
            $saved=self::accountRow($pdo,$id,true);if(!$saved||(int)$saved['user_id']!==$id||$saved['level_code']!==$level||self::revision($saved)!==($old?$revision+1:1))throw new RuntimeException('Account level readback mismatch.');
            self::audit($pdo,(int)$actor['id'],'account_level',$id,$old,$saved,$reason);$pdo->commit();
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function history(PDO $pdo,string $type,int $id): array {$q=$pdo->prepare('SELECT h.*,u.username AS actor_name FROM tblportaltradepricinghistory h LEFT JOIN tblusers u ON u.id=h.actor_user_id WHERE object_type=? AND object_id=? ORDER BY h.id DESC LIMIT 30');$q->execute([$type,$id]);return $q->fetchAll(PDO::FETCH_ASSOC);}
}
