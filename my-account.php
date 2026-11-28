<?php
require_once __DIR__.'/functions/account_security.php';
$actor=portal_current();if(!$actor){header('Location: login.php');exit;}
$error='';$pdo=\App\Db\Db::pdo();
if(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    $old=security_field('current_password');$new=security_field('password');$confirm=security_field('confirm_password');
    if(!security_csrf_valid()){$error='Please refresh and try again.';}
    elseif(!AccountSecurity::passwordValid($new,$confirm)){$error='New passwords must match and be 12–72 bytes long.';}
    else try {
        if(!security_rate('password_change',(string)$actor['id'],30,8,900)){http_response_code(429);$error='Too many attempts. Try again later.';}
        elseif(!AccountSecurity::changePassword($pdo,$actor,$old,$new,(string)$_SESSION['portal_auth_proof'],(string)$_SESSION['portal_access_revision'])){$error='Current password is incorrect or your account has changed. Please try again.';}
        else {security_forget_session();header('Location: login.php?password_changed=1',true,303);exit;}
    }catch(Throwable $e){error_log('LTC password change failure: '.get_class($e));$error='Password could not be changed. Try again later.';}
}
$q=$pdo->prepare('SELECT description,email,telephone FROM tblusers WHERE id=?');$q->execute([$actor['id']]);$details=$q->fetch(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – My Account</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"></head><body class="staff-body"><?php include __DIR__.'/functions/menu.php';?><main class="staff-main" style="max-width:850px"><header class="staff-heading"><div><p class="staff-eyebrow">LTC PORTAL</p><h1>My Account</h1><p>Manage your account security.</p></div></header>
<section class="staff-panel"><h2>Account details</h2><dl><dt>Username</dt><dd><?=security_h($actor['username'])?></dd><dt>Role</dt><dd><?=security_h(portal_role_label($actor['role_code']))?></dd><dt>Name / company / branch</dt><dd><?=security_h($details['description']??'')?></dd><dt>Email</dt><dd><?=security_h($details['email']??'Not set')?></dd><dt>Telephone</dt><dd><?=security_h($details['telephone']??'Not set')?></dd></dl><p>Contact LTC to update your contact information.</p></section>
<section class="staff-panel" style="margin-top:18px"><h2>Change password</h2><p>After a successful change, you will need to sign in again. The change also invalidates existing sessions in the new portal.</p><?php if($error):?><div class="alert alert-danger" role="alert"><?=security_h($error)?></div><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><div class="mb-3"><label for="current">Current password</label><input id="current" class="form-control" name="current_password" type="password" autocomplete="current-password" maxlength="200" required></div><div class="mb-3"><label for="new">New password</label><input id="new" class="form-control" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></div><div class="mb-3"><label for="confirm">Confirm new password</label><input id="confirm" class="form-control" name="confirm_password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></div><button class="btn btn-primary" type="submit">Change password</button></form></section></main></body></html>
