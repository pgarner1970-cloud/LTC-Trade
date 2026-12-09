<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__.'/RimTradePricing.php';
require_once __DIR__.'/AccountSecurity.php';

final class RimTradePricingAdmin
{
    public static function mayEdit(array $actor): bool {
        return getenv('PORTAL_TRADE_PRICING_EDITS')==='1' && ($actor['role_code']??'')==='system_admin' && ($actor['usertype']??'')==='A';
    }
    private static function tables(string $kind): array {
        if($kind==='trade') return ['tblportaltraderimpricing','tblportaltraderimpricinghistory'];
        if($kind==='retail') return ['tblportalretailrimpricing','tblportalretailrimpricinghistory'];
        throw new InvalidArgumentException('Invalid pricing type.');
    }
    private static function checkEngines(PDO $pdo,string $kind): void {
        $tables=array_merge(self::tables($kind),['tblusers','tblportaluseraccess','tblportaluseraudit','tblportaltotp']);
        $q=$pdo->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');
        $q->execute($tables); $engines=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach($tables as $t) if(strcasecmp((string)($engines[$t]??''),'InnoDB')!==0) throw new RuntimeException('Transactional pricing tables required.');
    }
    private static function checkActor(PDO $pdo,array $actor): void {
        if(!self::mayEdit($actor)) throw new InvalidArgumentException('Editing is disabled or not authorised.');
        $u=\AccountSecurity::lockUser($pdo,(int)$actor['id']);
        $q=$pdo->prepare('SELECT factor_id FROM tblportaltotp WHERE user_id=? FOR UPDATE');$q->execute([$actor['id']]);$factor=$q->fetchColumn();
        if(!$u || !\portal_account_active($u) || !self::mayEdit($u) || $u['username']!==$actor['username'] || (int)$u['id']!==(int)($_SESSION['portal_user_id']??0) || !hash_equals((string)($_SESSION['portal_auth_proof']??''),hash('sha256',$u['hash'])) || (string)$u['access_revision']!==($_SESSION['portal_access_revision']??null) || ($factor===false?null:$factor)!==($_SESSION['portal_factor_id']??null)) throw new InvalidArgumentException('Your session or permissions have changed. Sign in again.');
    }
    private static function row(PDO $pdo,string $rim,string $table): ?array {
        $q=$pdo->prepare('SELECT rim_size,method,markup_value,revision FROM '.$table.' WHERE rim_size=? FOR UPDATE');$q->execute([$rim]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row?RimTradePricing::normalize($row):null;
    }
    public static function save(PDO $pdo,array $actor,string $rim,int $revision,string $method,string $value,string $kind='trade'): bool {
        [$table,$history]=self::tables($kind);
        $rim=RimTradePricing::rim($rim);$data=RimTradePricing::fromForm($method,$value);
        if(!self::mayEdit($actor)) throw new InvalidArgumentException('Editing is disabled or not authorised.');
        self::checkEngines($pdo,$kind);$pdo->beginTransaction();
        try {
            self::checkActor($pdo,$actor);
            // Serialize all pricing writes and verify the baseline remains complete.
            $rows=RimTradePricing::index($pdo->query('SELECT rim_size,method,markup_value,revision FROM '.$table.' ORDER BY rim_size FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC),$kind==='trade');
            $old=$rows[$rim]??null;
            if(($old['revision']??0)!==$revision) throw new InvalidArgumentException('This markup has changed. Refresh and try again.');
            if($old!==null && $old['method']===$data['method'] && $old['markup_value']===$data['markup_value']){$pdo->rollBack();return false;}
            if($old===null){
                $q=$pdo->prepare('INSERT INTO '.$table.' (rim_size,method,markup_value) VALUES (?,?,?)');$q->execute([$rim,$data['method'],$data['markup_value']]);
            }else{
                $q=$pdo->prepare('UPDATE '.$table.' SET method=?,markup_value=?,revision=revision+1 WHERE rim_size=? AND revision=?');$q->execute([$data['method'],$data['markup_value'],$rim,$revision]);
                if($q->rowCount()!==1) throw new RuntimeException('Markup update mismatch.');
            }
            $expected=['rim_size'=>$rim,'method'=>$data['method'],'markup_value'=>$data['markup_value'],'revision'=>$revision+1];
            $saved=self::row($pdo,$rim,$table);
            if($saved!==$expected) throw new RuntimeException('Markup readback mismatch.');
            $before=json_encode($old,JSON_THROW_ON_ERROR);$after=json_encode($saved,JSON_THROW_ON_ERROR);
            $q=$pdo->prepare('INSERT INTO '.$history.' (rim_size,actor_user_id,previous_values,new_values) VALUES (?,?,?,?)');$q->execute([$rim,$actor['id'],$before,$after]);$audit=$pdo->lastInsertId();
            $q=$pdo->prepare('SELECT rim_size,actor_user_id,previous_values,new_values FROM '.$history.' WHERE id=?');$q->execute([$audit]);$a=$q->fetch(PDO::FETCH_ASSOC);
            if(!$a || RimTradePricing::rim($a['rim_size'])!==$rim || (int)$a['actor_user_id']!==(int)$actor['id'] || $a['previous_values']!==$before || $a['new_values']!==$after) throw new RuntimeException('Pricing audit readback mismatch.');
            $pdo->commit();return true;
        } catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function history(PDO $pdo,string $kind='trade'): array {
        [, $history]=self::tables($kind);
        return $pdo->query('SELECT h.*,u.username AS actor_name FROM '.$history.' h LEFT JOIN tblusers u ON u.id=h.actor_user_id ORDER BY h.id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
    }
}
