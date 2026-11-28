<?php
require_once __DIR__.'/functions/account_security.php';
header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, max-age=0');
// Move the bearer token out of the address bar before rendering a form. GET never consumes it.
if(isset($_GET['token'])) {
    unset($_SESSION['portal_reset_token'],$_SESSION['portal_reset_staff']);
    if(AccountSecurity::tokenValid($_GET['token']))$_SESSION['portal_reset_token']=$_GET['token'];
    header('Location: reset-password.php',true,303);exit;
}
$token=$_SESSION['portal_reset_token']??null;$staffOnly=($_SESSION['portal_reset_staff']??false)===true;$error='';$success=false;$available=false;$unavailable=false;
try {
    if(AccountSecurity::tokenValid($token))$available=AccountSecurity::resetAvailable(\App\Db\Db::pdo(),$token,$staffOnly);
    if(!$available){unset($_SESSION['portal_reset_token'],$_SESSION['portal_reset_staff']);$token=null;}
}catch(Throwable $e){
    error_log('LTC reset preflight failure: '.get_class($e));
    http_response_code(503);$unavailable=true;
    $error='Password recovery is temporarily unavailable. Please try again later.';
}

if(($_SERVER['REQUEST_METHOD']??'')==='POST' && !$unavailable && $available) {
    $password=security_field('password');$confirm=security_field('confirm_password');
    if(!security_csrf_valid())$error='Please refresh and try again.';
    elseif(!AccountSecurity::passwordValid($password,$confirm))$error='Passwords must match and be 12–72 bytes long.';
    else try {
        if(!security_rate('reset_submit',hash('sha256',$token),25,6,900)){http_response_code(429);$error='Too many attempts. Please try again later.';}
        elseif(!AccountSecurity::consumeReset(\App\Db\Db::pdo(),$token,$password,$staffOnly)){$error='This reset link has already been used, is invalid or has expired. Please request a new reset link or contact your LTC administrator.';unset($_SESSION['portal_reset_token'],$_SESSION['portal_reset_staff']);$token=null;$available=false;}
        else {security_forget_session();$success=true;}
    }catch(Throwable $e){error_log('LTC password reset failure: '.get_class($e));$error='Password reset could not be completed. Please try again later.';}
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Reset password</title><link rel="stylesheet" href="css/auth.css"></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Reset password</h1><p>Choose a new password for your LTC Portal account.</p></div><div class="auth-body">
<?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?>
<?php if($success):?><div class="auth-success" role="status">Password changed and saved successfully. Please sign in with your new password.</div><a class="auth-btn" href="login.php">Sign in</a>
<?php elseif($available):?><form method="post" action="reset-password.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><div class="auth-grid"><div class="auth-field auth-full"><label for="password">New password</label><input id="password" type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required></div><div class="auth-field auth-full"><label for="confirm">Confirm password</label><input id="confirm" type="password" name="confirm_password" minlength="12" maxlength="72" autocomplete="new-password" required></div><div class="auth-full"><button class="auth-btn" type="submit">Set new password</button></div></div></form>
<?php elseif(!$unavailable && !$error):?><p role="alert">This reset link has already been used, is invalid or has expired. Please request a new reset link or contact your LTC administrator.</p><?php endif;?><div class="auth-links"><a href="uforgotpass.php">Request another reset link</a> · <a href="staff-recovery.php">Staff recovery</a> · <a href="login.php">Sign in</a></div></div></section></div></main></body></html>
