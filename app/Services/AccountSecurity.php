<?php
// Shared security operations. No HTML, routing or HTTP session dependencies in this service.
final class AccountSecurity {
    public static function passwordValid($password, $confirmation): bool {
        return is_string($password) && is_string($confirmation) && $password === $confirmation
            && strlen($password) >= 12 && strlen($password) <= 72 && strpos($password, "\0") === false;
    }
    public static function tokenValid($token): bool {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
    }
    public static function resetEligible(array $user): bool {
        // Staff email addresses were never verified in the legacy portal. Do not grant staff recovery by email.
        return ($user['usertype'] ?? '') === 'T' && portal_account_active($user)
            && filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL) !== false;
    }
    public static function binding(array $user): string {
        return hash('sha256', json_encode([(string)$user['id'], $user['username'], $user['hash'], $user['email'], $user['usertype'], $user['role_code'], $user['account_status'], (string)$user['access_revision']], JSON_THROW_ON_ERROR));
    }
    public static function rate(PDO $pdo, string $action, string $ip, string $identity, int $ipMax, int $identityMax, int $seconds): bool {
        // Atomic fixed-window counters shared across sessions and web workers. Never trust forwarded IP headers.
        $pdo->beginTransaction();
        try {
            $now=(int)$pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
            $window=intdiv($now,$seconds); $expiry=($window+1)*$seconds;
            $buckets=[hash('sha256',json_encode([$action,'ip',$ip,$window]))=>$ipMax];
            if ($identity !== '') $buckets[hash('sha256',json_encode([$action,'account',strtolower($identity),$window]))]=$identityMax;
            ksort($buckets); $allowed=true;
            $up=$pdo->prepare('INSERT INTO tblportalratelimit (bucket_key,hits,expires_at) VALUES (?,1,FROM_UNIXTIME(?)) ON DUPLICATE KEY UPDATE hits=LEAST(hits+1,1000000)');
            $get=$pdo->prepare('SELECT hits FROM tblportalratelimit WHERE bucket_key=?');
            foreach ($buckets as $key=>$limit) { $up->execute([$key,$expiry]); $get->execute([$key]); if ((int)$get->fetchColumn()>$limit) $allowed=false; }
            $pdo->commit();
            // Bounded housekeeping, outside the counter transaction.
            if (random_int(1,50)===1) { try {$pdo->exec('DELETE FROM tblportalratelimit WHERE expires_at<NOW() LIMIT 500');}catch(Throwable $e){error_log('LTC rate-limit cleanup failed');} }
            return $allowed;
        } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function audit(PDO $pdo,int $id,string $action,?int $actor=null): void {
        $q=$pdo->prepare('INSERT INTO tblportaluseraudit (actor_user_id,target_user_id,action,details) VALUES (?,?,?,NULL)');
        $q->execute([$actor,$id,$action]);
    }
    public static function lockUser(PDO $pdo,int $id): ?array {
        // Same lock order as the existing staff account editor: access row, then user row.
        $q=$pdo->prepare('SELECT user_id FROM tblportaluseraccess WHERE user_id=? FOR UPDATE');$q->execute([$id]);
        if(!$q->fetchColumn())return null;
        $q=$pdo->prepare('SELECT u.id,u.username,u.email,u.hash,u.usertype,u.otp_code,u.verification_token_hash,p.role_code,p.account_status FROM tblusers u JOIN tblportaluseraccess p ON p.user_id=u.id WHERE u.id=? FOR UPDATE');$q->execute([$id]);$u=$q->fetch(PDO::FETCH_ASSOC);
        if(!$u)return null;
        $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM tblportaluseraudit WHERE target_user_id=?');$q->execute([$id]);$u['access_revision']=(string)$q->fetchColumn();return $u;
    }
    public static function issueReset(PDO $pdo,string $username): ?array {
        $u=portal_lookup($username); if(!$u)return null;
        $pdo->beginTransaction();
        try {
            $fresh=self::lockUser($pdo,(int)$u['id']);
            if(!$fresh || !self::resetEligible($fresh) || $fresh['username']!==$u['username']) {$pdo->rollBack();return null;}
            $token=self::storeReset($pdo,$fresh);
            $pdo->commit();return ['username'=>$fresh['username'],'email'=>$fresh['email'],'token'=>$token];
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    // Staff tokens can only be issued by the assisted recovery service. Keep public
    // email eligibility unchanged and distinguish staff tokens cryptographically.
    public static function staffResetEligible(array $user): bool {
        return in_array($user['usertype']??null,['A','U'],true) && portal_account_active($user);
    }
    public static function redeemEligible(array $user): bool {
        return self::resetEligible($user) || self::staffResetEligible($user);
    }
    public static function resetBinding(array $user): string {
        $binding=self::binding($user);
        return self::staffResetEligible($user)?hash('sha256','staff-assisted-v1:'.$binding):$binding;
    }
    // Caller must own the transaction and hold the user's access and user locks.
    public static function storeReset(PDO $pdo,array $user): string {
        if(!$pdo->inTransaction() || !self::redeemEligible($user))throw new LogicException('Invalid reset issuance');
        $token=bin2hex(random_bytes(32));$digest=hash('sha256',$token);$binding=self::resetBinding($user);
        $q=$pdo->prepare('INSERT INTO tblportalpasswordreset (user_id,token_hash,account_binding,expires_at) VALUES (?,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE)) ON DUPLICATE KEY UPDATE token_hash=VALUES(token_hash),account_binding=VALUES(account_binding),expires_at=VALUES(expires_at)');
        $q->execute([$user['id'],$digest,$binding]);
        $q=$pdo->prepare('SELECT token_hash,account_binding,(expires_at>NOW()) AS live_token FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$user['id']]);$saved=$q->fetch(PDO::FETCH_ASSOC);
        if(!$saved || !hash_equals($digest,$saved['token_hash']) || !hash_equals($binding,$saved['account_binding']) || !(int)$saved['live_token'])throw new RuntimeException('Reset readback failed');
        return $token;
    }
    // Read-only preflight for the reset form. The transactional consumeReset check
    // remains authoritative, including when a token is revoked after rendering.
    public static function resetAvailable(PDO $pdo,$token,bool $staffOnly=false): bool {
        if(!self::tokenValid($token))return false;
        $q=$pdo->prepare('SELECT r.account_binding,u.id,u.username,u.email,u.hash,u.usertype,u.otp_code,u.verification_token_hash,p.role_code,p.account_status,COALESCE((SELECT MAX(a.id) FROM tblportaluseraudit a WHERE a.target_user_id=u.id),0) AS access_revision FROM tblportalpasswordreset r JOIN tblusers u ON u.id=r.user_id JOIN tblportaluseraccess p ON p.user_id=u.id WHERE r.token_hash=? AND r.expires_at>NOW() LIMIT 1');
        $q->execute([hash('sha256',$token)]);$u=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($u) && ($staffOnly?self::staffResetEligible($u):self::resetEligible($u)) && hash_equals($u['account_binding'],self::resetBinding($u));
    }
    public static function consumeReset(PDO $pdo,string $token,string $password,bool $staffOnly=false): bool {
        if(!self::tokenValid($token) || !self::passwordValid($password,$password))return false;
        $digest=hash('sha256',$token);$q=$pdo->prepare('SELECT user_id FROM tblportalpasswordreset WHERE token_hash=? AND expires_at>NOW()');$q->execute([$digest]);$id=$q->fetchColumn();if(!$id)return false;
        $pdo->beginTransaction();
        try {
            $fresh=self::lockUser($pdo,(int)$id);
            $q=$pdo->prepare('SELECT account_binding FROM tblportalpasswordreset WHERE user_id=? AND token_hash=? AND expires_at>NOW() FOR UPDATE');$q->execute([$id,$digest]);$binding=$q->fetchColumn();
            if(!$fresh||!$binding||!($staffOnly?self::staffResetEligible($fresh):self::resetEligible($fresh))||!hash_equals($binding,self::resetBinding($fresh))) {$pdo->rollBack();return false;}
            self::writePassword($pdo,(int)$id,$password,self::staffResetEligible($fresh)?'staff_password_recovered':'password_reset',null);
            $pdo->commit();return true;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function changePassword(PDO $pdo,array $actor,string $old,string $new,string $proof,string $revision): bool {
        if(!self::passwordValid($new,$new)||strlen($old)>1024||strpos($old,"\0")!==false)return false;
        $pdo->beginTransaction();
        try {
            $u=self::lockUser($pdo,(int)$actor['id']);
            if(!$u||!portal_account_active($u)||$u['username']!==$actor['username']||$u['role_code']!==$actor['role_code']||!hash_equals($proof,hash('sha256',$u['hash']))||$revision!==(string)$u['access_revision']||!password_verify($old,$u['hash'])){$pdo->rollBack();return false;}
            self::writePassword($pdo,(int)$u['id'],$new,'password_changed',(int)$u['id']);$pdo->commit();return true;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    private static function writePassword(PDO $pdo,int $id,string $password,string $action,?int $actor): void {
        $hash=password_hash($password,PASSWORD_DEFAULT);$q=$pdo->prepare('UPDATE tblusers SET hash=? WHERE id=?');$q->execute([$hash,$id]);
        $q=$pdo->prepare('DELETE FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$id]);
        self::audit($pdo,$id,$action,$actor);$auditId=(string)$pdo->lastInsertId();
        $q=$pdo->prepare('SELECT hash FROM tblusers WHERE id=?');$q->execute([$id]);$saved=$q->fetchColumn();
        $q=$pdo->prepare('SELECT COUNT(*) FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$id]);$remaining=(int)$q->fetchColumn();
        $q=$pdo->prepare('SELECT COUNT(*) FROM tblportaluseraudit WHERE id=? AND target_user_id=? AND action=?');$q->execute([$auditId,$id,$action]);
        if(!is_string($saved)||!hash_equals($hash,$saved)||$remaining!==0||(int)$q->fetchColumn()!==1)throw new RuntimeException('Password readback failed');
    }
}
