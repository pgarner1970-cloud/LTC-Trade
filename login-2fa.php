<?php
require_once __DIR__.'/functions/portal_totp.php';totp_security_headers();
$p=totp_pending();if(!$p){header('Location: login.php');exit;}
$error='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    if(!security_csrf_valid()){http_response_code(403);$error='Please refresh and try again.';}
    else try{
        $_SESSION['portal_pending_totp']['attempts']++;
        if(!security_rate('totp_login',(string)$p['id'],60,8,900)){http_response_code(429);$error='Too many security code attempts. Try again later.';}
        else{
            $method=security_field('method');$code=security_field('code');
            $u=strlen($code)<=64?TotpSecurity::complete(\App\Db\Db::pdo(),$p,$code,$method):null;
            if($u)portal_finish_login($u);
            $error='Incorrect or previously used security code. Try the latest code or a recovery code.';
        }
    }catch(TotpDenied $e){unset($_SESSION['portal_pending_totp']);$error=$e->getMessage();$p=null;}
    catch(Throwable $e){error_log('LTC TOTP login failure: '.get_class($e));$error='Authenticator verification is unavailable. You can try an unused recovery code or contact LTC.';}
    if($p&&!totp_pending()){$p=null;$error='Sign-in expired. Please start again.';}
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Two-factor authentication</title><link rel="stylesheet" href="css/auth.css?v=20261004-1"><link rel="stylesheet" href="css/two-factor.css?v=1"></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Two-factor authentication</h1><p>Enter a code to complete sign-in.</p></div><div class="auth-body">
<?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?>
<?php if($p):?><form method="post" action="login-2fa.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><input type="hidden" name="method" value="totp"><div class="auth-field"><label for="code">Six-digit authenticator code</label><input id="code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus></div><button class="auth-btn" type="submit">Verify and sign in</button></form>
<details style="margin-top:20px"><summary>Use a recovery code instead</summary><form method="post" action="login-2fa.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><input type="hidden" name="method" value="recovery"><div class="auth-field"><label for="recovery">Unused emergency recovery code</label><input id="recovery" name="code" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" required></div><button class="auth-btn" type="submit">Use recovery code</button></form></details><?php endif;?>
<div class="auth-links"><a href="logout.php">Cancel and return to sign in</a></div></div></section></div></main></body></html>
