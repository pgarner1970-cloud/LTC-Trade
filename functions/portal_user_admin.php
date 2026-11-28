<?php
// Staff account administration. All mutations are POST-only, CSRF protected and transactional.
require_once __DIR__ . '/portal_auth.php';
class PortalUserInput extends RuntimeException {}
function ua_roles(): array { return ['system_admin'=>'A','ltc_manager'=>'A','ltc_staff'=>'U','trade_customer'=>'T']; }
function ua_statuses(): array { return ['active','pending','suspended']; }
function ua_h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function ua_csrf(): string {
    if (!is_string($_SESSION['ua_csrf'] ?? null)) $_SESSION['ua_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['ua_csrf'];
}
function ua_field(array $data, string $name): string {
    $value = $data[$name] ?? '';
    if (!is_string($value)) throw new PortalUserInput('Invalid form data.');
    return trim($value);
}
function ua_scope(array $actor, array $target): bool {
    return portal_can($actor['role_code'], 'users_all') || (portal_can($actor['role_code'], 'users_trade') && $target['usertype'] === 'T' && ($target['role_code'] === 'trade_customer' || $target['role_code'] === null));
}
function ua_roles_for(array $actor, ?array $target): array {
    if (!portal_can($actor['role_code'], 'users_all') || ($target && $target['usertype'] === 'T')) return ['trade_customer'=>'T'];
    if ($target) return array_filter(ua_roles(), static fn($type)=>$type !== 'T');
    return ua_roles();
}
function ua_select(PDO $pdo, int $id, bool $lock=false): ?array {
    $q=$pdo->prepare('SELECT u.id,u.username,u.usertype,u.description,u.email,u.telephone,p.role_code,p.account_status,p.last_login_at, CASE WHEN u.usertype=\'T\' AND (COALESCE(u.verification_token_hash,\'\')<>\'\' OR COALESCE(u.otp_code,\'\')<>\'\') THEN 1 ELSE 0 END AS unverified, COALESCE((SELECT MAX(a.id) FROM tblportaluseraudit a WHERE a.target_user_id=u.id),0) AS access_revision FROM tblusers u LEFT JOIN tblportaluseraccess p ON p.user_id=u.id WHERE u.id=?'.($lock?' FOR UPDATE':''));
    $q->execute([$id]); return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
function ua_validate(array $actor, ?array $target, array $data): array {
    if ($target && !ua_scope($actor,$target)) throw new PortalUserInput('Account access denied.');
    $role=ua_field($data,'role_code'); $status=ua_field($data,'account_status');
    $roles=ua_roles_for($actor,$target);
    if (!isset($roles[$role]) || !in_array($status,ua_statuses(),true)) throw new PortalUserInput('Invalid role or account status.');
    $type=$roles[$role];
    if ($target && !in_array($target['usertype'],['A','U','T'],true)) throw new PortalUserInput('Unsupported legacy account type.');
    if ($target && (int)$actor['id']===(int)$target['id'] && ($role!==$target['role_code'] || $status!==$target['account_status'])) throw new PortalUserInput('You cannot change your own role or access status.');
    $username=$target ? $target['username'] : ua_field($data,'username');
    if (!$target && !preg_match('/^[A-Za-z0-9._-]{4,50}$/D',$username)) throw new PortalUserInput('Username must be 4–50 letters, numbers, dots, underscores or hyphens.');
    $description=ua_field($data,'description'); $email=ua_field($data,'email'); $telephone=ua_field($data,'telephone');
    if (strlen($description)>255 || strlen($email)>254 || strlen($telephone)>12 || preg_match('/[\x00-\x1f\x7f]/',$description.$email.$telephone) || !preg_match('//u',$description.$email.$telephone) || preg_match('/[\x{10000}-\x{10FFFF}]/u',$description.$email.$telephone)) throw new PortalUserInput('Check the field lengths and characters (telephone maximum 12 characters).');
    $emailChanged=!$target || $email!==(string)$target['email'];
    if (($emailChanged && $email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) || ($type==='T' && $email==='')) throw new PortalUserInput('Enter a valid email address for this account.');
    $password='';
    if (!$target) {
        $password=$data['password'] ?? null;
        if (!is_string($password) || strlen($password)<12 || strlen($password)>72 || strpos($password,"\0")!==false || $password!==($data['confirm_password']??null)) throw new PortalUserInput('Initial passwords must match and be 12–72 bytes.');
    }
    return ['role_code'=>$role,'account_status'=>$status,'usertype'=>$type,'username'=>$username,'description'=>$description!==''?$description:null,'email'=>$email!==''?$email:null,'telephone'=>$telephone!==''?$telephone:null,'email_changed'=>$emailChanged,'password'=>$password];
}
function ua_audit(PDO $pdo,int $actor,int $target,string $action,array $details): void {
    $q=$pdo->prepare('INSERT INTO tblportaluseraudit (actor_user_id,target_user_id,action,details) VALUES (?,?,?,?)');
    $q->execute([$actor,$target,$action,json_encode($details,JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]);
}
function ua_lock_actor(PDO $pdo,array $actor): void {
    // Serialize portal administration, including concurrent attempts to demote the last administrator.
    $pdo->query('SELECT user_id FROM tblportaluseraccess ORDER BY user_id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
    $q=$pdo->prepare('SELECT u.id,u.username,u.usertype,u.hash,u.otp_code,u.verification_token_hash,p.role_code,p.account_status FROM tblusers u JOIN tblportaluseraccess p ON p.user_id=u.id WHERE u.id=? FOR UPDATE');
    $q->execute([$actor['id']]); $fresh=$q->fetch(PDO::FETCH_ASSOC);
    $q=$pdo->prepare('SELECT COALESCE(MAX(id),0) FROM tblportaluseraudit WHERE target_user_id=?'); $q->execute([$actor['id']]); $revision=(string)$q->fetchColumn();
    if (!$fresh || !portal_account_active($fresh) || !portal_can($fresh['role_code'],'users_trade') || $fresh['role_code']!==$actor['role_code'] || $fresh['usertype']!==$actor['usertype'] || $fresh['username']!==$actor['username'] || !hash_equals((string)($_SESSION['portal_auth_proof']??''),hash('sha256',$fresh['hash'])) || $revision!==($_SESSION['portal_access_revision']??null)) throw new PortalUserInput('Your permissions changed. Sign in again.');
}
function ua_save(PDO $pdo,array $actor,?int $id,array $data): array {
    $pdo->beginTransaction();
    try {
        ua_lock_actor($pdo,$actor);
        $target=$id===null?null:ua_select($pdo,$id,true);
        if ($id!==null && (!$target || !ua_scope($actor,$target))) throw new PortalUserInput('Account not found or access denied.');
        if ($target && ua_field($data,'revision')!==(string)$target['access_revision']) throw new PortalUserInput('This account has changed. Refresh before editing.');
        $v=ua_validate($actor,$target,$data);
        $approved=$target && $target['usertype']==='T' && $target['account_status']==='pending' && $v['account_status']==='active';
        if($approved && ((int)$target['unverified'] || $v['email_changed'])) throw new PortalUserInput('Verify the Trade email address before approving this account.');
        // Existing administrators cannot remove their own access; also protect the last active administrator.
        if ($target && $target['role_code']==='system_admin' && $target['account_status']==='active' && ($v['role_code']!=='system_admin'||$v['account_status']!=='active')) {
            $q=$pdo->prepare("SELECT COUNT(*) FROM tblportaluseraccess p JOIN tblusers u ON u.id=p.user_id WHERE p.role_code='system_admin' AND p.account_status='active' AND u.usertype='A' AND p.user_id<>?");
            $q->execute([$id]); if ((int)$q->fetchColumn()<1) throw new PortalUserInput('At least one active System Administrator is required.');
        }
        $token=null;
        if ($v['usertype']==='T' && $v['email_changed']) $token=bin2hex(random_bytes(32));
        if (!$target) {
            $q=$pdo->prepare('INSERT INTO tblusers (username,hash,usertype,description,email,telephone,otp_code,verification_token_hash,verification_expires_at) VALUES (?,?,?,?,?,?,NULL,?,'.($token?'DATE_ADD(NOW(), INTERVAL 60 MINUTE)':'NULL').')');
            $q->execute([$v['username'],password_hash($v['password'],PASSWORD_DEFAULT),$v['usertype'],$v['description'],$v['email'],$v['telephone'],$token?hash('sha256',$token):null]);
            $id=(int)$pdo->lastInsertId();
        } else {
            $sql='UPDATE tblusers SET usertype=?,description=?,email=?,telephone=?'; $params=[$v['usertype'],$v['description'],$v['email'],$v['telephone']];
            if ($token) { $sql.=',otp_code=NULL,verification_token_hash=?,verification_expires_at=DATE_ADD(NOW(), INTERVAL 60 MINUTE)'; $params[]=hash('sha256',$token); }
            $params[]=$id; $q=$pdo->prepare($sql.' WHERE id=?'); $q->execute($params);
        }
        $q=$pdo->prepare('INSERT INTO tblportaluseraccess (user_id,role_code,account_status) VALUES (?,?,?) ON DUPLICATE KEY UPDATE role_code=VALUES(role_code),account_status=VALUES(account_status)');
        $q->execute([$id,$v['role_code'],$v['account_status']]);
        $changes=[];
        foreach (['usertype','role_code','account_status','description','email','telephone'] as $field) {
            if (!$target || ($target[$field]??null)!==$v[$field]) $changes[$field]=in_array($field,['usertype','role_code','account_status'],true)?['from'=>$target[$field]??null,'to'=>$v[$field]]:'changed';
        }
        ua_audit($pdo,(int)$actor['id'],$id,$approved?'trade_account_approved':($target?'account_updated':'account_created'),$changes);
        $saved=ua_select($pdo,$id,true);
        foreach (['username','usertype','role_code','account_status','description','email','telephone'] as $f) if (!$saved || ($saved[$f]??null)!==$v[$f]) throw new RuntimeException('Account readback mismatch');
        if ((int)$saved['access_revision'] <= (int)($target['access_revision'] ?? 0)) throw new RuntimeException('Audit readback mismatch');
        if ($token) ua_verify_token_saved($pdo,$id,$token);
        $pdo->commit();
        return ['id'=>$id,'token'=>$token,'email'=>$v['email'],'username'=>$v['username'],'approved'=>$approved];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ua_verify_token_saved(PDO $pdo,int $id,string $token): void {
    $q=$pdo->prepare('SELECT verification_token_hash, (verification_expires_at>NOW()) AS live_token FROM tblusers WHERE id=? AND usertype=\'T\'');
    $q->execute([$id]); $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row || !(int)$row['live_token'] || !hash_equals(hash('sha256',$token),(string)$row['verification_token_hash'])) throw new RuntimeException('Verification readback mismatch');
}
function ua_send_verification(string $email,string $username,string $token): bool {
    $url='https://trade.tyres4sale.com/verifyemail.php?token='.rawurlencode($token);
    $body="Hello {$username},\n\nPlease verify your LTC Trade email address within 60 minutes:\n{$url}\n\nIf you did not expect this, contact LTC.\n";
    try { return mail($email,'Verify your LTC Trade email address',$body,"From: LTC Tyres <no-reply@tyres4sale.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n"); } catch(Throwable $e) { return false; }
}
function ua_resend(PDO $pdo,array $actor,int $id,string $revision): array {
    $pdo->beginTransaction();
    try {
        ua_lock_actor($pdo,$actor); $target=ua_select($pdo,$id,true);
        if (!$target || !ua_scope($actor,$target) || $target['usertype']!=='T' || !(int)$target['unverified'] || !filter_var($target['email'],FILTER_VALIDATE_EMAIL) || $target['account_status']==='suspended' || $revision!==(string)$target['access_revision']) throw new PortalUserInput('Verification cannot be resent for this account. Refresh and check its details.');
        $q=$pdo->prepare("SELECT COUNT(*) FROM tblportaluseraudit WHERE target_user_id=? AND action='verification_reissued' AND created_at>DATE_SUB(NOW(), INTERVAL 60 SECOND)"); $q->execute([$id]); if ((int)$q->fetchColumn()) throw new PortalUserInput('Please wait at least a minute before resending.');
        $token=bin2hex(random_bytes(32)); $q=$pdo->prepare('UPDATE tblusers SET otp_code=NULL,verification_token_hash=?,verification_expires_at=DATE_ADD(NOW(), INTERVAL 60 MINUTE) WHERE id=? AND usertype=\'T\''); $q->execute([hash('sha256',$token),$id]);
        ua_audit($pdo,(int)$actor['id'],$id,'verification_reissued',[]); ua_verify_token_saved($pdo,$id,$token); $saved=ua_select($pdo,$id,true); if (!$saved || (int)$saved['access_revision'] <= (int)$target['access_revision']) throw new RuntimeException('Audit readback mismatch'); $pdo->commit();
        return ['id'=>$id,'token'=>$token,'email'=>$target['email'],'username'=>$target['username']];
    } catch(Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
