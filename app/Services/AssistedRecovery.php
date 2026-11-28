<?php
// Shared administrator-assisted password recovery. Does not authenticate a user,
// change a role, activate an account, or modify any future second factor.
require_once __DIR__.'/AccountSecurity.php';
final class AssistedRecoveryDenied extends RuntimeException {}
final class AssistedRecovery {
    public static function canManage(array $actor,array $target): bool {
        if ((int)($actor['id']??0)<=0 || (int)($target['id']??0)<=0 || (int)$actor['id']===(int)$target['id'])return false;
        $role=$actor['role_code']??'';
        if (!in_array($role,['system_admin','ltc_manager'],true))return false;
        if (($target['usertype']??null)==='T')return AccountSecurity::resetEligible($target);
        return $role==='system_admin' && AccountSecurity::staffResetEligible($target);
    }
    public static function apply(PDO $pdo,array $actor,int $targetId,string $targetRevision,string $proof,string $actorRevision,string $password,string $action): array {
        if (!in_array($action,['issue','revoke'],true) || $password==='' || strlen($password)>1024 || strpos($password,"\0")!==false || !preg_match('/^[0-9]+$/D',$targetRevision) || (int)$actor['id']===$targetId)throw new AssistedRecoveryDenied('Invalid recovery request.');
        $pdo->beginTransaction();
        try {
            // Same ordering as the account editor: access locks before user locks.
            $ids=[(int)$actor['id'],$targetId];sort($ids,SORT_NUMERIC);
            $q=$pdo->prepare('SELECT user_id FROM tblportaluseraccess WHERE user_id IN (?,?) ORDER BY user_id FOR UPDATE');$q->execute($ids);
            if(count($q->fetchAll(PDO::FETCH_COLUMN))!==2)throw new AssistedRecoveryDenied('Account recovery is unavailable.');
            $a=AccountSecurity::lockUser($pdo,(int)$actor['id']);$t=AccountSecurity::lockUser($pdo,$targetId);
            if (!$a || !$t || !portal_account_active($a) || $a['username']!==$actor['username'] || $a['usertype']!==$actor['usertype'] || $a['role_code']!==$actor['role_code'] || !hash_equals($proof,hash('sha256',$a['hash'])) || $actorRevision!==(string)$a['access_revision'] || !self::canManage($a,$t))throw new AssistedRecoveryDenied('Account recovery is unavailable or your access has changed.');
            if ($targetRevision!==(string)$t['access_revision'])throw new AssistedRecoveryDenied('The account has changed. Refresh and try again.');
            if (!password_verify($password,$a['hash']))throw new AssistedRecoveryDenied('Your current password is incorrect.');
            if ($action==='issue') {
                $q=$pdo->prepare("SELECT COUNT(*) FROM tblportaluseraudit WHERE target_user_id=? AND action='assisted_reset_issued' AND created_at>DATE_SUB(NOW(),INTERVAL 60 SECOND)");$q->execute([$targetId]);
                if((int)$q->fetchColumn()>0)throw new AssistedRecoveryDenied('Wait at least one minute before issuing another code or link.');
            }
            $event=$action==='issue'?'assisted_reset_issued':'assisted_reset_revoked';
            AccountSecurity::audit($pdo,$targetId,$event,(int)$a['id']);$auditId=(string)$pdo->lastInsertId();
            $q=$pdo->prepare('SELECT COUNT(*) FROM tblportaluseraudit WHERE id=? AND target_user_id=? AND actor_user_id=? AND action=?');$q->execute([$auditId,$targetId,$a['id'],$event]);
            if ((int)$q->fetchColumn()!==1)throw new RuntimeException('Recovery audit readback failed');
            $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM tblportaluseraudit WHERE target_user_id=?');$q->execute([$targetId]);$t['access_revision']=(string)$q->fetchColumn();
            if ($t['access_revision']!==$auditId)throw new RuntimeException('Recovery revision readback failed');
            $token=null;
            if ($action==='issue')$token=AccountSecurity::storeReset($pdo,$t);
            else {
                $q=$pdo->prepare('DELETE FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$targetId]);
                $q=$pdo->prepare('SELECT COUNT(*) FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$targetId]);
                if((int)$q->fetchColumn()!==0)throw new RuntimeException('Recovery revocation readback failed');
            }
            $pdo->commit();
            return ['token'=>$token,'email'=>$t['email'],'staff'=>AccountSecurity::staffResetEligible($t),'username'=>$t['username']];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
