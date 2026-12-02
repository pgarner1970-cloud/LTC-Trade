<?php
require_once __DIR__.'/account_security.php';
require_once __DIR__.'/../app/Services/TotpSecurity.php';
function totp_identity(array $u): array {
    return ['id'=>(int)$u['id'],'username'=>$u['username'],'role_code'=>$u['role_code'],'proof'=>hash('sha256',$u['hash']),'revision'=>(string)$u['access_revision'],'factor_id'=>$u['factor_id']??null];
}
function totp_session_identity(array $actor): array {
    return ['id'=>$actor['id'],'username'=>$actor['username'],'role_code'=>$actor['role_code'],'proof'=>$_SESSION['portal_auth_proof'],'revision'=>$_SESSION['portal_access_revision'],'factor_id'=>$_SESSION['portal_factor_id']??null];
}
function totp_security_headers(): void {
    header('Cache-Control: no-store, private, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
}
function totp_begin(array $user): void {
    if(!session_regenerate_id(true))throw new RuntimeException('Session renewal failed');
    $_SESSION=['portal_pending_totp'=>totp_identity($user)+['expires'=>time()+300,'attempts'=>0]];
    header('Location: login-2fa.php',true,303);exit;
}
function totp_pending(): ?array {
    $p=$_SESSION['portal_pending_totp']??null;
    if(!is_array($p)||($p['expires']??0)<=time()||($p['attempts']??10)>=10||!is_string($p['factor_id']??null)){unset($_SESSION['portal_pending_totp']);return null;}return $p;
}
// Only called by the password login route or after the successful second factor transaction.
function portal_finish_login(array $user): void {
    $q=\App\Db\Db::pdo()->prepare("UPDATE tblportaluseraccess SET last_login_at=NOW() WHERE user_id=? AND account_status='active'");$q->execute([$user['id']]);
    if(!session_regenerate_id(true))throw new RuntimeException('Session renewal failed');
    $_SESSION=['username'=>$user['username'],'usertype'=>$user['usertype'],'portal_user_id'=>(int)$user['id'],'portal_role_code'=>$user['role_code'],'portal_access_revision'=>(string)$user['access_revision'],'portal_auth_proof'=>hash('sha256',$user['hash']),'portal_factor_id'=>$user['factor_id']??null];
    header('Location: '.portal_home(),true,303);exit;
}
