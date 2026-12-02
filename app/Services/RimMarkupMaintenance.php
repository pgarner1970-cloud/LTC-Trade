<?php
declare(strict_types=1);
namespace App\Services;

use PDO;
use RuntimeException;
use InvalidArgumentException;
require_once __DIR__ . '/PricingPreview.php';

final class RimMarkupMaintenance
{
    public static function enabled(): bool { return getenv('PORTAL_PRICING_EDITS') === '1'; }
    public static function mayEdit(array $actor): bool { return self::enabled() && ($actor['role_code'] ?? '') === 'system_admin' && ($actor['usertype'] ?? '') === 'A'; }
    public static function row(PDO $pdo, int $id, bool $lock=false): ?array {
        $q=$pdo->prepare('SELECT rimRef,rimDesc,rimType,rimMarkupTrade,rimMarkupMailOrder FROM tblrim WHERE rimRef=?'.($lock?' FOR UPDATE':''));
        $q->execute([$id]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1) throw new RuntimeException('Duplicate rim reference');
        return $rows[0] ?? null;
    }
    public static function snapshot(array $row): string {
        return hash('sha256',json_encode(array_map(static fn($v)=>$v===null?null:(string)$v, $row),JSON_THROW_ON_ERROR));
    }
    public static function engineCheck(PDO $pdo): void {
        $q=$pdo->query("SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('tblrim','tblportalpricingaudit','tblusers','tblportaluseraccess','tblportaluseraudit','tblportaltotp')");
        $engines=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach(['tblrim','tblportalpricingaudit','tblusers','tblportaluseraccess','tblportaluseraudit','tblportaltotp'] as $table) if(strcasecmp((string)($engines[$table]??''),'InnoDB')!==0) throw new RuntimeException('Required transactional table unavailable');
    }
    public static function storedAmount($value): int {
        if ($value === null) throw new InvalidArgumentException('Existing markup is missing. Review the database first.');
        // Some DECIMAL columns have a scale greater than two. Accept only exact whole pennies.
        $value=(string)$value;
        if (preg_match('/\A([0-9]+\.[0-9]{2})0+\z/', $value, $matches)) $value=$matches[1];
        return PricingPreview::amount($value,100000);
    }
    public static function validate(string $trade,string $mail,string $reason): array {
        // Conservative guardrail for existing per-tyre fixed markups, not a pricing policy.
        $t=PricingPreview::decimal(PricingPreview::amount($trade,100000));
        $m=PricingPreview::decimal(PricingPreview::amount($mail,100000));
        $reason=trim($reason);
        if(strlen($reason)<5 || strlen($reason)>255) throw new InvalidArgumentException('Enter an approval reference or reason (5–255 bytes).');
        return [$t,$m,$reason];
    }
    public static function save(PDO $pdo,array $actor,int $id,string $revision,string $trade,string $mail,string $reason,string $password): void {
        if(!self::mayEdit($actor)) throw new InvalidArgumentException('Live pricing editing is disabled or not authorised.');
        [$trade,$mail,$reason]=self::validate($trade,$mail,$reason);
        self::engineCheck($pdo);
        $pdo->beginTransaction();
        try {
            // Lock portal access in the established administration order and recheck the signed-in actor.
            $pdo->query('SELECT user_id FROM tblportaluseraccess ORDER BY user_id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            $q=$pdo->prepare('SELECT u.id,u.username,u.usertype,u.hash,u.otp_code,u.verification_token_hash,p.role_code,p.account_status,f.factor_id FROM tblusers u JOIN tblportaluseraccess p ON p.user_id=u.id LEFT JOIN tblportaltotp f ON f.user_id=u.id WHERE u.id=? FOR UPDATE');
            $q->execute([$actor['id']]); $fresh=$q->fetch(PDO::FETCH_ASSOC);
            $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM tblportaluseraudit WHERE target_user_id=?'); $q->execute([$actor['id']]); $rev=(string)$q->fetchColumn();
            if(!$fresh || !\portal_account_active($fresh) || !self::mayEdit($fresh) || $fresh['username']!==$actor['username'] || !hash_equals((string)($_SESSION['portal_auth_proof']??''),hash('sha256',$fresh['hash'])) || $rev!==($_SESSION['portal_access_revision']??null) || ($fresh['factor_id']??null)!==($_SESSION['portal_factor_id']??null) || !password_verify($password,$fresh['hash'])) throw new InvalidArgumentException('Password confirmation or current permissions failed.');
            $old=self::row($pdo,$id,true);
            if(!$old || !hash_equals(self::snapshot($old),$revision)) throw new InvalidArgumentException('The rim record changed. Reload and review the prices again.');
            if($old['rimDesc']===null || trim((string)$old['rimDesc'])==='') throw new InvalidArgumentException('Rim size missing.');
            $q=$pdo->prepare('SELECT rimRef FROM tblrim WHERE rimDesc=? FOR UPDATE');$q->execute([$old['rimDesc']]); if(count($q->fetchAll(PDO::FETCH_COLUMN))!==1) throw new InvalidArgumentException('Duplicate rim size; resolve it before editing.');
            $oldTrade=PricingPreview::decimal(self::storedAmount($old['rimMarkupTrade']));
            $oldMail=PricingPreview::decimal(self::storedAmount($old['rimMarkupMailOrder']));
            if($oldTrade===$trade && $oldMail===$mail) throw new InvalidArgumentException('No markup changes to save.');
            $q=$pdo->prepare('UPDATE tblrim SET rimMarkupTrade=?,rimMarkupMailOrder=? WHERE rimRef=?'); $q->execute([$trade,$mail,$id]);
            $saved=self::row($pdo,$id,true);
            if(!$saved || self::storedAmount($saved['rimMarkupTrade'])!==PricingPreview::amount($trade,100000) || self::storedAmount($saved['rimMarkupMailOrder'])!==PricingPreview::amount($mail,100000) || (string)$saved['rimDesc']!==(string)$old['rimDesc'] || $saved['rimType']!==$old['rimType']) throw new RuntimeException('Markup readback mismatch');
            $before=json_encode($old,JSON_THROW_ON_ERROR); $after=json_encode($saved,JSON_THROW_ON_ERROR);
            $q=$pdo->prepare('INSERT INTO tblportalpricingaudit (actor_user_id,rim_ref,previous_values,new_values,approval_reason) VALUES (?,?,?,?,?)');$q->execute([$actor['id'],$id,$before,$after,$reason]);$audit=$pdo->lastInsertId();
            $q=$pdo->prepare('SELECT actor_user_id,rim_ref,previous_values,new_values,approval_reason FROM tblportalpricingaudit WHERE id=?');$q->execute([$audit]);$a=$q->fetch(PDO::FETCH_ASSOC);
            if(!$a || (int)$a['actor_user_id']!==(int)$actor['id'] || (int)$a['rim_ref']!==$id || $a['previous_values']!==$before || $a['new_values']!==$after || $a['approval_reason']!==$reason) throw new RuntimeException('Pricing audit readback mismatch');
            $pdo->commit();
        } catch (\Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
    }
}
