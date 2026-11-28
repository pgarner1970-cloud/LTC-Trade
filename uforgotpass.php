<?php
require_once __DIR__.'/functions/account_security.php';
$message='';$error='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    $username=trim(security_field('username'));
    if(!security_csrf_valid()){$error='Please refresh and try again.';}
    elseif($username===''||strlen($username)>50){$error='Enter your username.';}
    else {
        try {
            if(security_rate('reset_request',$username,20,3,900)) {
                $reset=AccountSecurity::issueReset(\App\Db\Db::pdo(),$username);
                if($reset){$url='https://trade.tyres4sale.com/reset-password.php?token='.$reset['token'];if(!security_mail($reset['email'],'Reset your LTC Portal password',"A password reset was requested for your LTC Trade account.\n\nOpen this link within 30 minutes:\n{$url}\n\nIf you did not request a reset, ignore this email."))error_log('LTC reset email could not be handed to mail server');}
            }
            // Always return the same message for known, unknown, suspended or rate-limited accounts.
            $message='If your Trade account is eligible, a password reset link will be sent to its registered email address. Check your junk folder as well. Staff or users needing assistance should contact LTC.';
        }catch(Throwable $e){error_log('LTC password request failure: '.get_class($e));$error='Password recovery is temporarily unavailable. Please contact LTC.';}
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Password help</title><link rel="stylesheet" href="css/auth.css"></head><body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres"><section class="auth-card"><div class="auth-head"><h1>Forgotten password?</h1><p>Request a secure link for your Trade account.</p></div><div class="auth-body">
<?php if($error):?><div class="auth-error" role="alert"><?=security_h($error)?></div><?php endif;?>
<?php if($message):?><div class="auth-success" role="status"><?=security_h($message)?></div><?php else:?><form method="post"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><div class="auth-grid"><div class="auth-field auth-full"><label for="username">Username</label><input id="username" name="username" maxlength="50" autocomplete="username" required></div><div class="auth-full"><button class="auth-btn" type="submit">Send reset link</button></div></div></form><?php endif;?>
<p>Staff account recovery: contact an authorised LTC administrator. If you already have a one-time code, <a href="staff-recovery.php">enter your staff recovery code</a>. Signed-in staff can change their own password in My Account.</p><div class="auth-links"><a href="login.php">Return to sign in</a></div></div></section></div></main></body></html>
