<?php
require_once __DIR__.'/functions/account_security.php';
header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
if(isset($_GET['token'])) {
    unset($_SESSION['portal_verify_token']);
    if(AccountSecurity::tokenValid($_GET['token']))$_SESSION['portal_verify_token']=$_GET['token'];
    header('Location: verifyemail.php',true,303);exit;
}
$token=$_SESSION['portal_verify_token']??null;$error='';$success='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if(!security_csrf_valid())$error='Please refresh and try again.';
    elseif(!AccountSecurity::tokenValid($token))$error='This verification link is invalid or has expired.';
    else {
        $pdo=\App\Db\Db::pdo();
        try {
            if(!security_rate('email_verify',hash('sha256',$token),30,8,900)){http_response_code(429);$error='Too many attempts. Please try again later.';}
            else {
                $digest=hash('sha256',$token);
                $q=$pdo->prepare("SELECT id FROM tblusers WHERE usertype='T' AND verification_token_hash=? AND verification_expires_at>=NOW() LIMIT 1");$q->execute([$digest]);$id=$q->fetchColumn();
                if(!$id)$error='This verification link is invalid or has expired. Contact LTC to request a replacement.';
                else {
                    $pdo->beginTransaction();$u=AccountSecurity::lockUser($pdo,(int)$id);
                    if(!$u||$u['usertype']!=='T'||$u['role_code']!=='trade_customer'||$u['account_status']==='suspended'||!hash_equals($digest,(string)$u['verification_token_hash']))throw new DomainException('Invalid verification');
                    $q=$pdo->prepare("UPDATE tblusers SET verification_token_hash=NULL,verification_expires_at=NULL,otp_code=NULL WHERE id=? AND usertype='T' AND verification_token_hash=? AND verification_expires_at>=NOW()");$q->execute([$id,$digest]);
                    if($q->rowCount()!==1)throw new DomainException('Invalid verification');
                    AccountSecurity::audit($pdo,(int)$id,'email_verified',(int)$id);
                    $q=$pdo->prepare('SELECT verification_token_hash,verification_expires_at,otp_code FROM tblusers WHERE id=?');$q->execute([$id]);$saved=$q->fetch(PDO::FETCH_ASSOC);
                    if(!$saved||$saved['verification_token_hash']!==null||$saved['verification_expires_at']!==null||$saved['otp_code']!==null)throw new RuntimeException('Verification readback failed');
                    $pdo->commit();unset($_SESSION['portal_verify_token']);
                    $success=$u['account_status']==='pending'?'Email verified. Your account is awaiting LTC approval. You will be notified when it is activated.':'Email verified. You can now sign in.';
                    if($u['account_status']==='pending'){
                        $notify=getenv('PORTAL_APPROVAL_NOTIFY_EMAIL');
                        if(is_string($notify)&&filter_var($notify,FILTER_VALIDATE_EMAIL)&&!security_mail($notify,'LTC Trade account awaiting approval',"A Trade account has verified its email and is awaiting approval.\n\nReview it in User Administration:\nhttps://trade.tyres4sale.com/staff-user-edit.php?id=".(int)$id))error_log('LTC approval notification email failed');
                    }
                }
            }
        }catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();$error='This verification link is invalid or has expired. Contact LTC for assistance.';}
        catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('LTC verification failure: '.get_class($e));$error='Verification could not be completed. Please try again later.';}
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Verify email</title><link rel="stylesheet" href="css/auth.css"></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Email verification</h1><p>Confirm your LTC Trade email address.</p></div><div class="auth-body">
<?php if($success):?><div class="auth-success" role="status"><?=security_h($success)?></div><?php else:?>
<?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?>
<?php if(AccountSecurity::tokenValid($token)):?><form method="post" action="verifyemail.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><button class="auth-btn" type="submit">Verify my email</button></form><?php else:?><p>This verification link is invalid or has expired. Contact LTC for a replacement.</p><?php endif;?>
<?php endif;?><div class="auth-links"><a href="login.php">Return to sign in</a></div></div></section></div></main></body></html>
