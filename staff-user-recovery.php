<?php
require_once __DIR__.'/functions/portal_user_admin.php';
require_once __DIR__.'/functions/account_security.php';
require_once __DIR__.'/app/Services/AssistedRecovery.php';
header('Cache-Control: no-store, private, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
$actor=portal_require_permission('users_trade');$pdo=\App\Db\Db::pdo();
$idRaw=$_GET['id']??null;
if(!is_string($idRaw)||!preg_match('/^[1-9][0-9]{0,9}$/D',$idRaw)||(float)$idRaw>2147483647){http_response_code(404);exit('Account not found.');}
$id=(int)$idRaw;$target=ua_select($pdo,$id);
if(!$target||!ua_scope($actor,$target)||$id===$actor['id']){http_response_code(404);exit('Account not found.');}
// ua_select intentionally returns only the verification flag, not token hashes.
function recovery_view_eligible(array $actor,array $target): bool {
    $target['otp_code']=$target['unverified']?'outstanding':null;$target['verification_token_hash']=null;
    return AssistedRecovery::canManage($actor,$target);
}
if(!recovery_view_eligible($actor,$target)){http_response_code(403);exit('Recovery is not available for this account. Check account status and email verification.');}
$error='';$message='';$code=null;
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    try{
        if(!security_csrf_valid()){http_response_code(403);throw new AssistedRecoveryDenied('Refresh the page and try again.');}
        $action=security_field('action');
        if(!in_array($action,['issue','revoke'],true)||security_field('confirmed')!=='yes')throw new AssistedRecoveryDenied('Confirm the account identity and requested action before proceeding.');
        if(!security_rate('assisted_recovery',(string)$actor['id'],30,6,900)){http_response_code(429);throw new AssistedRecoveryDenied('Too many recovery attempts. Try again later.');}
        $result=AssistedRecovery::apply($pdo,$actor,$id,security_field('revision'),(string)($_SESSION['portal_auth_proof']??''),(string)($_SESSION['portal_access_revision']??''),security_field('current_password'),$action);
        if($action==='revoke')$message='Outstanding reset credentials revoked. Database verification passed.';
        elseif($result['staff']){$code=$result['token'];$message='One-time staff recovery code issued. Database verification passed.';}
        else {
            $url='https://trade.tyres4sale.com/reset-password.php?token='.$result['token'];
            $sent=security_mail($result['email'],'Reset your LTC Portal password',"LTC has arranged a password reset for your Trade account.\n\nOpen this link within 30 minutes:\n{$url}\n\nIf you did not request this, contact LTC.");
            $message=$sent?'Reset link issued and handed to the mail server. Database verification passed.':'Reset link saved, but email could not be handed to the mail server. Revoke it or try again after one minute.';
        }
        unset($result,$url);
        $target=ua_select($pdo,$id);
    }catch(AssistedRecoveryDenied $e){$error=$e->getMessage();}
    catch(Throwable $e){http_response_code(500);$error='Recovery could not be completed or confirmed. Refresh the account before trying again.';error_log('LTC assisted recovery failure: '.get_class($e));}
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Account recovery</title><link rel="stylesheet" href="css/auth.css"><style>.recovery-code{display:block;overflow-wrap:anywhere;user-select:all;background:#eef3f9;padding:12px;border-radius:6px;font-family:monospace}.recovery-check{display:flex;align-items:flex-start;gap:8px;margin:12px 0}.recovery-check input{width:auto}.recovery-secondary{margin-top:8px;background:#fff!important;color:#075bb7!important;border:1px solid #075bb7!important}</style></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Account recovery</h1><p><?=security_h($target['username'])?> · <?=security_h(portal_role_label($target['role_code']))?></p></div><div class="auth-body">
<?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?>
<?php if($message):?><div class="auth-success" role="status"><?=security_h($message)?></div><?php endif;?>
<?php if($code!==null):?><p>Give this code privately to the verified staff member, preferably in person. It is displayed only here and expires in 30 minutes. Do not put it in email, tickets or audit notes.</p><code class="recovery-code"><?=security_h($code)?></code><p>Ask the staff member to visit <strong>https://trade.tyres4sale.com/staff-recovery.php</strong> and enter the code. They choose their own password.</p><p>Do not send this page or sign in as the other user.</p><?php endif;?>
<?php if($target&&recovery_view_eligible($actor,$target)):?>
<p><?= $target['usertype']==='T'?'The reset link is sent only to the account’s registered email address.':'A recovery code is shown once, for private handover. Staff email addresses are not used for recovery.' ?></p>
<p>Issuing or revoking recovery credentials invalidates existing sessions in the new portal and supersedes any previous password reset link. It does not change the password until the recipient completes recovery.</p>
<form method="post" action="staff-user-recovery.php?id=<?=$id?>" autocomplete="off"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><input type="hidden" name="revision" value="<?=security_h($target['access_revision'])?>"><div class="auth-field"><label for="current_password">Your current password</label><input id="current_password" name="current_password" type="password" required autocomplete="current-password" maxlength="200"></div><label class="recovery-check"><input type="checkbox" name="confirmed" value="yes" required><span>I have independently confirmed the account holder’s identity and authorise this recovery action.</span></label><button class="auth-btn" name="action" value="issue" type="submit"><?= $target['usertype']==='T'?'Send reset link':'Generate recovery code' ?></button><button class="auth-btn recovery-secondary" name="action" value="revoke" type="submit">Revoke outstanding reset credentials</button></form><?php endif;?>
<div class="auth-links"><a href="staff-user-edit.php?id=<?=$id?>">Return to account</a></div></div></section></div></main></body></html>
