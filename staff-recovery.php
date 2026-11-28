<?php
require_once __DIR__.'/functions/account_security.php';
header('Cache-Control: no-store, private, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
$error='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    unset($_SESSION['portal_reset_token'],$_SESSION['portal_reset_staff']);
    $code=trim(security_field('recovery_code'));
    if(!security_csrf_valid()){http_response_code(403);$error='Refresh the page and try again.';}
    else try{
        if(!security_rate('staff_recovery_entry','',30,30,900)){http_response_code(429);$error='Too many attempts. Try again later.';}
        elseif(!AccountSecurity::resetAvailable(\App\Db\Db::pdo(),$code,true))$error='This recovery code has been used, is invalid or has expired. Contact your LTC administrator.';
        else{$_SESSION['portal_reset_token']=$code;$_SESSION['portal_reset_staff']=true;header('Location: reset-password.php',true,303);exit;}
    }catch(Throwable $e){http_response_code(503);$error='Recovery is temporarily unavailable. Contact your LTC administrator.';error_log('LTC staff recovery entry failure: '.get_class($e));}
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Staff recovery</title><link rel="stylesheet" href="css/auth.css"></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Staff password recovery</h1><p>Use the one-time code issued by your LTC administrator.</p></div><div class="auth-body"><?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?><form method="post" action="staff-recovery.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><div class="auth-field" style="margin-bottom:16px"><label for="recovery_code">Recovery code</label><input id="recovery_code" name="recovery_code" type="password" minlength="64" maxlength="64" pattern="[a-f0-9]{64}" required autocomplete="off" spellcheck="false"></div><button class="auth-btn" type="submit">Continue</button></form><div class="auth-links"><a href="login.php">Return to sign in</a></div></div></section></div></main></body></html>
