<?php
require_once __DIR__.'/functions/account_security.php';
$actor=portal_current();if(!$actor){header('Location: login.php');exit;}
require_once __DIR__.'/app/Services/CustomerPricing.php';
use App\Services\CustomerPricing;
$retailError='';$retail=null;$retailAvailable=true;$isTrade=($actor['role_code']==='trade_customer');
$error='';$pdo=\App\Db\Db::pdo();
if(($_SERVER['REQUEST_METHOD']??'')==='POST' && security_field('action')==='save_retail') {
    if(!$isTrade){http_response_code(403);exit('Trade access required.');}
    if(!security_csrf_valid()){http_response_code(403);exit('Refresh the page and try again.');}
    try {
        $rule=CustomerPricing::fromForm(security_field('markup_method'),security_field('markup_amount'));
        CustomerPricing::save($pdo,(int)$actor['id'],$rule);
        header('Location: my-account.php?retail_saved=1',true,303);exit;
    }catch(InvalidArgumentException $e){$retailError=$e->getMessage();}
    catch(Throwable $e){error_log('LTC retail markup save: '.get_class($e));$retailError='Could not save retail markup. Please try again.';}
} elseif(($_SERVER['REQUEST_METHOD']??'')==='POST') {
    $old=security_field('current_password');$new=security_field('password');$confirm=security_field('confirm_password');
    if(!security_csrf_valid()){$error='Please refresh and try again.';}
    elseif(!AccountSecurity::passwordValid($new,$confirm)){$error='New passwords must match and be 12–72 bytes long.';}
    else try {
        if(!security_rate('password_change',(string)$actor['id'],30,8,900)){http_response_code(429);$error='Too many attempts. Try again later.';}
        elseif(!AccountSecurity::changePassword($pdo,$actor,$old,$new,(string)$_SESSION['portal_auth_proof'],(string)$_SESSION['portal_access_revision'])){$error='Current password is incorrect or your account has changed. Please try again.';}
        else {security_forget_session();header('Location: login.php?password_changed=1',true,303);exit;}
    }catch(Throwable $e){error_log('LTC password change failure: '.get_class($e));$error='Password could not be changed. Try again later.';}
}
if($isTrade)try{$retail=CustomerPricing::load($pdo,(int)$actor['id']);}catch(Throwable $e){$retailAvailable=false;error_log('LTC retail markup read: '.get_class($e));}
$q=$pdo->prepare('SELECT description,email,telephone FROM tblusers WHERE id=?');$q->execute([$actor['id']]);$details=$q->fetch(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – My Account</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"></head><body class="staff-body"><?php include __DIR__.'/functions/menu.php';?><main class="staff-main" style="max-width:850px"><header class="staff-heading"><div><p class="staff-eyebrow">LTC PORTAL</p><h1>My Account</h1><p>Manage your account security.</p></div></header>
<section class="staff-panel"><h2>Account details</h2><dl><dt>Username</dt><dd><?=security_h($actor['username'])?></dd><dt>Role</dt><dd><?=security_h(portal_role_label($actor['role_code']))?></dd><dt>Name / company / branch</dt><dd><?=security_h($details['description']??'')?></dd><dt>Email</dt><dd><?=security_h($details['email']??'Not set')?></dd><dt>Telephone</dt><dd><?=security_h($details['telephone']??'Not set')?></dd></dl><p>Contact LTC to update your contact information.</p></section>
<?php if($isTrade):?><section id="retail-pricing" class="staff-panel" style="margin-top:18px"><h2>Customer View pricing</h2><?php if(isset($_GET['retail_required'])&&!$retail):?><div class="alert alert-info">Save your own retail markup before using Customer View. Your Trade prices are not affected.</div><?php endif;?><p>Set one uplift for all tyres. Fixed amounts exclude VAT. Both fixed and percentage uplifts are applied to the Trade price excluding VAT, then 20% VAT is added to the total. This only changes the prices you show your customers, never the price you pay LTC. Any previously saved fixed uplift is now treated as excluding VAT.</p>
<?php if($retailError):?><div class="alert alert-danger"><?=security_h($retailError)?></div><?php endif;?>
<?php if(isset($_GET['retail_saved']) && $retailAvailable && $retail):?><div class="alert alert-success">Saved retail markup.</div><?php endif;?>
<?php if(!$retailAvailable):?><p>Retail markup settings are currently unavailable.</p><?php else:?>
<form method="post"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><input type="hidden" name="action" value="save_retail"><div class="row g-3"><div class="col-md-6"><label for="markup_method" class="form-label">Markup method</label><select class="form-select" name="markup_method" id="markup_method"><option value="fixed" <?=($retail['method']??'fixed')==='fixed'?'selected':''?>>Fixed amount (£ ex VAT)</option><option value="percentage" <?=($retail['method']??'')==='percentage'?'selected':''?>>Percentage (%)</option></select></div><div class="col-md-6"><label for="markup_amount" class="form-label">Uplift value</label><input class="form-control" type="number" id="markup_amount" name="markup_amount" min="0" max="1000" step="0.01" required value="<?=security_h($retail?\App\Services\PricingPreview::decimal($retail['markup_value']):'')?>"></div></div><button class="btn btn-primary mt-3" type="submit">Save retail markup</button></form>
<?php if($retail):?><p class="mt-3 mb-0">Example: £50.00 Trade ex VAT → <strong>£<?=security_h(CustomerPricing::garageQuote('50.00',$retail))?> inc VAT</strong>.</p><a class="btn btn-outline-primary mt-3" href="smart-search.php?view=customer">Open Customer View</a><?php else:?><p class="mt-3 mb-0">Set a markup before using Customer View.</p><?php endif;?><?php endif;?></section><?php endif;?>
<section class="staff-panel" style="margin-top:18px"><h2>Change password</h2><p>After a successful change, you will need to sign in again. The change also invalidates existing sessions in the new portal.</p><?php if($error):?><div class="alert alert-danger" role="alert"><?=security_h($error)?></div><?php endif;?><form method="post"><input type="hidden" name="csrf" value="<?=security_h(security_csrf())?>"><div class="mb-3"><label for="current">Current password</label><input id="current" class="form-control" name="current_password" type="password" autocomplete="current-password" maxlength="200" required></div><div class="mb-3"><label for="new">New password</label><input id="new" class="form-control" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></div><div class="mb-3"><label for="confirm">Confirm new password</label><input id="confirm" class="form-control" name="confirm_password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></div><button class="btn btn-primary" type="submit">Change password</button></form></section><section class="staff-panel" style="margin-top:18px"><h2>Two-factor authentication</h2><p><?=empty($_SESSION['portal_factor_id'])?'Not enabled. Optional additional account security.':'Enabled. Manage your authenticator and emergency recovery codes.'?></p><a href="two-factor.php" class="btn btn-outline-primary">Manage two-factor authentication</a></section></main></body></html>
