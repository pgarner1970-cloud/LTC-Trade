<?php
require_once __DIR__.'/functions/portal_totp.php';totp_security_headers();
$actor=portal_current();if(!$actor){header('Location: login.php');exit;}
$pdo=\App\Db\Db::pdo();$identity=totp_session_identity($actor);$row=TotpSecurity::row($pdo,$actor['id']);
if(($row['factor_id']??null)!==$identity['factor_id']){security_forget_session();header('Location: login.php');exit;}
$enrolled=$row!==null;$open=TotpSecurity::enrollmentOpen($actor['username']);$error='';$result=null;$codes=[];
function totp_setup(array $identity): ?array {
    $s=$_SESSION['portal_totp_setup']??null;
    if(!is_array($s)||($s['expires']??0)<=time()||($s['identity']??null)!==$identity||!is_string($s['secret']??null)||strlen($s['secret'])!==20){unset($_SESSION['portal_totp_setup']);return null;}return $s;
}
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
    try{
        if(!security_csrf_valid()){http_response_code(403);throw new TotpDenied('Refresh the page and try again.');}
        $action=security_field('action');
        if($action==='cancel'){unset($_SESSION['portal_totp_setup']);header('Location: two-factor.php',true,303);exit;}
        if($action==='start'){
            if($enrolled||!$open)throw new TotpDenied('New authenticator setup is not available.');
            if(!security_rate('totp_setup',(string)$actor['id'],30,8,900)){http_response_code(429);throw new TotpDenied('Too many setup attempts. Try again later.');}
            $_SESSION['portal_totp_setup']=['identity'=>$identity,'secret'=>random_bytes(20),'expires'=>time()+600];header('Location: two-factor.php',true,303);exit;
        }
        if(!in_array($action,['enable','disable','rotate'],true))throw new TotpDenied('Invalid request.');
        if(!security_rate('totp_settings',(string)$actor['id'],30,8,900)){http_response_code(429);throw new TotpDenied('Too many attempts. Try again later.');}
        $setup=totp_setup($identity);$code=security_field('code');
        if(strlen($code)>64)throw new TotpDenied('Invalid security code.');
        if($action==='enable'&&(!$setup||!$open))throw new TotpDenied('Setup expired or unavailable. Start again.');
        $codes=TotpSecurity::change($pdo,$identity,$action,security_field('current_password'),$code,security_field('method'),$setup['secret']??null);
        $result=$action;security_forget_session();
    }catch(TotpDenied $e){$error=$e->getMessage();}catch(Throwable $e){error_log('LTC TOTP settings failure: '.get_class($e));$error='The security change could not be completed. Try again later.';}
}
$setup=($result===null&&!$enrolled&&$open)?totp_setup($identity):null;
if($result===null&&!$setup)unset($_SESSION['portal_totp_setup']);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Two-factor authentication</title><link rel="stylesheet" href="css/auth.css?v=20261004-1"><link rel="stylesheet" href="css/two-factor.css?v=1"></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Two-factor authentication</h1><p>Optional account security using an authenticator app.</p></div><div class="auth-body">
<?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?>
<?php if($result!==null):?>
<div class="auth-success" role="status"><?=security_h(['enable'=>'Two-factor authentication enabled.','disable'=>'Two-factor authentication disabled.','rotate'=>'Recovery codes replaced.'][$result])?> Database verification passed.</div>
<?php if($codes):?><h2>Save your emergency recovery codes</h2><p>Each code can be used once instead of your six-digit authenticator code. Store these securely, separately from your password. These codes are shown only now. Do not share them with anyone.</p><div class="recovery-grid"><?php foreach($codes as $code):?><code><?=security_h($code)?></code><?php endforeach;?></div><p>If you replace recovery codes later, all previous codes stop working.</p><?php endif;?>
<p>All portal sessions have been invalidated. Sign in again. If you just used an authenticator code, wait for the next code to appear.</p><div class="auth-links"><a href="login.php">Return to sign in</a></div>
<?php elseif($enrolled):?>
<div class="auth-success">Two-factor authentication is enabled.</div><p>Sign in with your password followed by the six-digit code from your authenticator. Unused emergency recovery codes: <strong><?=count(TotpSecurity::decodeHashes($row['recovery_hashes']))?></strong>.</p>
<p>To replace recovery codes or turn off 2FA, confirm your current password and an unused authenticator or recovery code. Either action signs you out of the new portal.</p>
<?php if(TotpSecurity::key()===null):?><div class="auth-error">Authenticator verification is currently unavailable. Use an unused emergency recovery code or contact LTC.</div><?php endif;?>
<form method="post" action="two-factor.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><div class="auth-field"><label for="current">Current password</label><input id="current" name="current_password" type="password" maxlength="200" autocomplete="current-password" required></div><div class="auth-field"><label for="method">Verification method</label><select id="method" name="method"><option value="totp">Authenticator code</option><option value="recovery">Emergency recovery code</option></select></div><div class="auth-field"><label for="code">Security code</label><input id="code" name="code" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" required></div><div class="totp-actions"><button class="auth-btn" name="action" value="rotate" type="submit">Replace recovery codes</button><button class="totp-secondary" name="action" value="disable" type="submit">Disable 2FA</button></div></form>
<p class="totp-note">If you lose your phone and all recovery codes, password reset alone cannot restore access. Contact LTC.</p><div class="auth-links"><a href="my-account.php">Back to My Account</a></div>
<?php elseif($setup):?>
<h2>Set up your authenticator</h2><p>Open Google Authenticator, Microsoft Authenticator (choose Other account), or another TOTP-compatible app. Add an account by scanning this QR code.</p>
<div class="totp-qr" id="totp-qr" data-uri="<?=security_h(TotpSecurity::uri($actor['username'],$setup['secret']))?>"><canvas id="totp-canvas" aria-label="Scan this QR code with your authenticator"></canvas></div><script src="js/totp-qr.js?v=1" defer></script>
<p>Alternatively, enter the setup key manually (time-based, six digits, 30 seconds):</p><code class="totp-key"><?=security_h(TotpSecurity::base32($setup['secret']))?></code><p class="totp-note">This key is confidential. Setup expires after 10 minutes. Once enabled, save your emergency recovery codes before leaving the next page.</p>
<form method="post" action="two-factor.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><input type="hidden" name="action" value="enable"><input type="hidden" name="method" value="totp"><div class="auth-field"><label for="password">Current password</label><input id="password" name="current_password" type="password" maxlength="200" autocomplete="current-password" required></div><div class="auth-field"><label for="code">Six-digit authenticator code</label><input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></div><button class="auth-btn" type="submit">Confirm and enable 2FA</button></form>
<form method="post" action="two-factor.php" class="totp-cancel"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><button class="totp-secondary" name="action" value="cancel" type="submit">Cancel setup</button></form>
<?php else:?>
<p><strong>Two-factor authentication is not enabled.</strong> Your normal username and password login is unchanged.</p>
<?php if($open):?><p>Enable this optional feature to protect your account with a code from your authenticator app at every sign-in.</p><form method="post" action="two-factor.php"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><button class="auth-btn" name="action" value="start" type="submit">Set up two-factor authentication</button></form><?php else:?><p>New setup is currently paused. LTC will make it available after testing.</p><?php endif;?>
<div class="auth-links"><a href="my-account.php">Back to My Account</a></div>
<?php endif;?>
</div></section></div></main></body></html>
