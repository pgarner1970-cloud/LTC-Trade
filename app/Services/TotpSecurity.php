<?php
// RFC 4226 / RFC 6238 (HMAC-SHA1, six digits, 30 seconds). No external network calls.
require_once __DIR__.'/AccountSecurity.php';
final class TotpDenied extends RuntimeException {}
final class TotpSecurity {
    public static function key(): ?string {
        $hex=getenv('PORTAL_TOTP_KEY');
        if(PHP_INT_SIZE<8||!is_string($hex)||!preg_match('/^[a-fA-F0-9]{64}$/D',$hex)||!function_exists('openssl_encrypt')||!in_array('aes-256-gcm',openssl_get_cipher_methods(),true))return null;
        return hex2bin($hex);
    }
    public static function enrollmentOpen(string $username): bool {
        if(getenv('PORTAL_TOTP_ENROLMENT')!=='1'||self::key()===null)return false;
        $pilot=trim((string)getenv('PORTAL_TOTP_PILOT_USERS'));
        return $pilot===''||in_array($username,array_map('trim',explode(',',$pilot)),true);
    }
    public static function base32(string $raw): string {
        $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bits=0;$acc=0;$out='';
        foreach(str_split($raw) as $c){$acc=($acc<<8)|ord($c);$bits+=8;while($bits>=5){$bits-=5;$out.=$alphabet[($acc>>$bits)&31];}$acc&=(1<<$bits)-1;}
        if($bits)$out.=$alphabet[($acc<<(5-$bits))&31];return $out;
    }
    public static function uri(string $username,string $secret): string {
        return 'otpauth://totp/'.rawurlencode('LTC Portal').':'.rawurlencode($username).'?secret='.self::base32($secret).'&issuer='.rawurlencode('LTC Portal').'&algorithm=SHA1&digits=6&period=30';
    }
    public static function code(string $secret,int $step,int $digits=6): string {
        if($step<0 || !in_array($digits,[6,8],true))throw new InvalidArgumentException('Invalid TOTP counter');
        $hash=hash_hmac('sha1',pack('N2',intdiv($step,4294967296),$step%4294967296),$secret,true);
        $offset=ord($hash[19])&15;$num=unpack('N',substr($hash,$offset,4))[1]&0x7fffffff;
        return str_pad((string)($num%(10**$digits)),$digits,'0',STR_PAD_LEFT);
    }
    // Accept at most one adjacent 30-second time step; never accept an already used counter.
    public static function match(string $secret,string $code,int $last,int $now): ?int {
        if(strlen($secret)!==20||!preg_match('/^[0-9]{6}$/D',$code))return null;
        $step=intdiv($now,30);
        foreach([$step,$step-1,$step+1] as $s){if($s>=0&&$s>$last&&hash_equals(self::code($secret,$s),$code))return $s;}
        return null;
    }
    public static function encrypt(string $secret,int $id,string $factor): string {
        $key=self::key();if($key===null||strlen($secret)!==20)throw new RuntimeException('Authenticator key unavailable');
        $iv=random_bytes(12);$tag='';$ct=openssl_encrypt($secret,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'ltc-totp-v1:'.$id.':'.$factor,16);
        if($ct===false||strlen($tag)!==16)throw new RuntimeException('Authenticator encryption failed');
        return base64_encode($iv.$tag.$ct);
    }
    public static function decrypt(string $stored,int $id,string $factor): string {
        $key=self::key();$raw=base64_decode($stored,true);
        if($key===null||$raw===false||strlen($raw)!==48)throw new RuntimeException('Authenticator key unavailable');
        $secret=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'ltc-totp-v1:'.$id.':'.$factor);
        if($secret===false||strlen($secret)!==20)throw new RuntimeException('Authenticator decryption failed');return $secret;
    }
    public static function makeRecovery(): array {
        $codes=[];$hashes=[];
        for($i=0;$i<10;$i++){do{$raw=bin2hex(random_bytes(16));$h=hash('sha256',$raw);}while(in_array($h,$hashes,true));$codes[]=strtoupper(implode('-',str_split($raw,8)));$hashes[]=$h;}
        return [$codes,$hashes];
    }
    public static function recoveryDigest(string $code): ?string {
        $raw=strtolower(str_replace('-','',trim($code)));return preg_match('/^[a-f0-9]{32}$/D',$raw)?hash('sha256',$raw):null;
    }
    public static function decodeHashes(string $json): array {
        $hashes=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($hashes)||array_values($hashes)!==$hashes||count($hashes)>10)throw new RuntimeException('Recovery storage invalid');
        foreach($hashes as $h){if(!is_string($h)||!preg_match('/^[a-f0-9]{64}$/D',$h))throw new RuntimeException('Recovery storage invalid');}if(count(array_unique($hashes,SORT_STRING))!==count($hashes))throw new RuntimeException('Recovery storage invalid');return $hashes;
    }
    public static function row(PDO $pdo,int $id,bool $lock=false): ?array {
        $q=$pdo->prepare('SELECT factor_id,secret_encrypted,last_step,recovery_hashes FROM tblportaltotp WHERE user_id=?'.($lock?' FOR UPDATE':''));$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    private static function matchesUser(?array $u,array $identity): bool {
        return $u && portal_account_active($u) && (int)$u['id']===(int)$identity['id'] && $u['username']===$identity['username'] && $u['role_code']===$identity['role_code'] && hash_equals(hash('sha256',$u['hash']),$identity['proof']) && (string)$u['access_revision']===$identity['revision'];
    }
    // Caller holds user and factor row locks. Returns updated values only after valid proof.
    private static function proof(array $r,int $id,string $code,string $method): ?array {
        $hashes=self::decodeHashes($r['recovery_hashes']);$last=(int)$r['last_step'];
        if($method==='recovery'){
            $digest=self::recoveryDigest($code);if($digest===null)return null;
            foreach($hashes as $i=>$h){if(hash_equals($h,$digest)){unset($hashes[$i]);return [$last,array_values($hashes)];}}return null;
        }
        if($method!=='totp')return null;
        $secret=self::decrypt($r['secret_encrypted'],$id,$r['factor_id']);$step=self::match($secret,trim($code),$last,time());
        return $step===null?null:[$step,$hashes];
    }
    private static function checkRow(PDO $pdo,int $id,string $factor,string $encrypted,int $last,array $hashes): void {
        $r=self::row($pdo,$id,true);
        if(!$r||!hash_equals($factor,$r['factor_id'])||!hash_equals($encrypted,$r['secret_encrypted'])||(int)$r['last_step']!==$last||self::decodeHashes($r['recovery_hashes'])!==$hashes)throw new RuntimeException('Authenticator readback failed');
    }
    private static function audit(PDO $pdo,int $id,string $action): string {
        AccountSecurity::audit($pdo,$id,$action,$id);$auditId=(string)$pdo->lastInsertId();
        $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM tblportaluseraudit WHERE target_user_id=?');$q->execute([$id]);
        if((string)$q->fetchColumn()!==$auditId)throw new RuntimeException('Authenticator audit readback failed');return $auditId;
    }
    // Password verification has already occurred. The pending login is not an authenticated session.
    public static function complete(PDO $pdo,array $identity,string $code,string $method): ?array {
        $id=(int)$identity['id'];$pdo->beginTransaction();
        try{
            $u=AccountSecurity::lockUser($pdo,$id);$r=self::row($pdo,$id,true);
            if(!self::matchesUser($u,$identity)||!$r||!hash_equals($r['factor_id'],$identity['factor_id']))throw new TotpDenied('Sign-in expired or account changed. Please start again.');
            $proof=self::proof($r,$id,$code,$method);if($proof===null){$pdo->rollBack();return null;}
            [$last,$hashes]=$proof;
            $q=$pdo->prepare('UPDATE tblportaltotp SET last_step=?,recovery_hashes=? WHERE user_id=?');$q->execute([$last,json_encode($hashes,JSON_THROW_ON_ERROR),$id]);
            self::checkRow($pdo,$id,$r['factor_id'],$r['secret_encrypted'],$last,$hashes);
            if($method==='recovery')$u['access_revision']=self::audit($pdo,$id,'totp_recovery_code_used');
            $u['factor_id']=$r['factor_id'];$pdo->commit();return $u;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    // Enable / disable / replace recovery codes; requires fresh password and current factor where enabled.
    public static function change(PDO $pdo,array $identity,string $action,string $password,string $code,string $method,?string $newSecret): array {
        if(!in_array($action,['enable','disable','rotate'],true)||$password===''||strlen($password)>1024||strpos($password,"\0")!==false)throw new TotpDenied('Invalid request.');
        $id=(int)$identity['id'];$pdo->beginTransaction();
        try{
            $u=AccountSecurity::lockUser($pdo,$id);$r=self::row($pdo,$id,true);
            if(!self::matchesUser($u,$identity)||($r['factor_id']??null)!==($identity['factor_id']??null))throw new TotpDenied('Account changed. Sign in again.');
            if(!password_verify($password,$u['hash']))throw new TotpDenied('Current password is incorrect.');
            $codes=[];
            if($action==='enable'){
                if($r||!self::enrollmentOpen($u['username'])||$newSecret===null||$method!=='totp')throw new TotpDenied('Setup is unavailable. Start again.');
                $last=self::match($newSecret,trim($code),-1,time());if($last===null)throw new TotpDenied('Authenticator code is incorrect. Try the latest code.');
                $factor=bin2hex(random_bytes(16));$encrypted=self::encrypt($newSecret,$id,$factor);[$codes,$hashes]=self::makeRecovery();
                $q=$pdo->prepare('INSERT INTO tblportaltotp (user_id,factor_id,secret_encrypted,last_step,recovery_hashes) VALUES (?,?,?,?,?)');$q->execute([$id,$factor,$encrypted,$last,json_encode($hashes,JSON_THROW_ON_ERROR)]);
                self::checkRow($pdo,$id,$factor,$encrypted,$last,$hashes);
            }else{
                if(!$r)throw new TotpDenied('Two-factor authentication is not enabled.');
                $proof=self::proof($r,$id,$code,$method);if($proof===null)throw new TotpDenied('Invalid or previously used security code.');
                if($action==='disable'){
                    $q=$pdo->prepare('DELETE FROM tblportaltotp WHERE user_id=?');$q->execute([$id]);if(self::row($pdo,$id,true)!==null)throw new RuntimeException('Authenticator removal readback failed');
                }else{
                    [$last]=$proof;[$codes,$hashes]=self::makeRecovery();
                    $q=$pdo->prepare('UPDATE tblportaltotp SET last_step=?,recovery_hashes=? WHERE user_id=?');$q->execute([$last,json_encode($hashes,JSON_THROW_ON_ERROR),$id]);
                    self::checkRow($pdo,$id,$r['factor_id'],$r['secret_encrypted'],$last,$hashes);
                }
            }
            self::audit($pdo,$id,['enable'=>'totp_enabled','disable'=>'totp_disabled','rotate'=>'totp_recovery_codes_replaced'][$action]);
            // Previously issued password links must not survive a factor change.
            $q=$pdo->prepare('DELETE FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$id]);
            $q=$pdo->prepare('SELECT COUNT(*) FROM tblportalpasswordreset WHERE user_id=?');$q->execute([$id]);if((int)$q->fetchColumn()!==0)throw new RuntimeException('Reset revocation readback failed');
            $pdo->commit();return $codes;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
