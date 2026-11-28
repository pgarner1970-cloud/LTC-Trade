<?php
require_once __DIR__.'/functions/portal_user_admin.php';
require_once __DIR__.'/functions/account_security.php';
require_once __DIR__.'/app/Services/AssistedRecovery.php';
$actor=portal_require_permission('users_trade');
$pdo=\App\Db\Db::pdo();
$idRaw=$_GET['id']??null;
if ($idRaw!==null && (!is_string($idRaw)||!preg_match('/^[1-9][0-9]{0,9}$/D',$idRaw)||(float)$idRaw>2147483647)) {http_response_code(404);exit('Account not found.');}
$id=$idRaw===null?null:(int)$idRaw;
$target=$id===null?null:ua_select($pdo,$id);
if ($id!==null && (!$target||!ua_scope($actor,$target))) {http_response_code(404);exit('Account not found.');}
$error='';
if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
    if (!is_string($_POST['csrf']??null)||!hash_equals(ua_csrf(),$_POST['csrf'])) {http_response_code(403);exit('Refresh the page and try again.');}
    try {
        $action=ua_field($_POST,'action');
        if ($action==='save') $result=ua_save($pdo,$actor,$id,$_POST);
        elseif ($action==='resend' && $id!==null) $result=ua_resend($pdo,$actor,$id,ua_field($_POST,'revision'));
        else throw new PortalUserInput('Invalid action.');
        $message=$action==='resend'?'Verification link renewed.':'Account saved and database values verified.';
        if ($result['token']) $message.=ua_send_verification($result['email'],$result['username'],$result['token'])?' Verification email handed to the mail server.':' Verification email could not be sent. Use Resend verification on the account.';
        if (!empty($result['approved'])) $message.=security_mail($result['email'],'Your LTC Trade account has been approved',"Your Trade account is active. Sign in at https://trade.tyres4sale.com/login.php\n")?' Approval email handed to the mail server.':' Account approved, but the notification email could not be sent. Please notify the customer.';
        $_SESSION['ua_flash']=$message;
        header('Location: staff-user-edit.php?id='.$result['id'],true,303);exit;
    } catch(PortalUserInput $e) {http_response_code(400);$error=$e->getMessage();}
    catch(PDOException $e) {http_response_code(409);$error=($e->getCode()==='23000')?'That username or email is already in use for this account type. Nothing was saved.':'The account could not be saved. Refresh and try again.';error_log('LTC user administration database failure: '.$e->getCode());}
    catch(Throwable $e) {http_response_code(500);$error='The account could not be saved. No unverified changes have been accepted.';error_log('LTC user administration failure: '.get_class($e));}
    if ($id!==null) $target=ua_select($pdo,$id);
}
$flash=$_SESSION['ua_flash']??'';unset($_SESSION['ua_flash']);
$roles=ua_roles_for($actor,$target);
$self=$target && (int)$target['id']===$actor['id'];
$values=$target??['username'=>'','description'=>'','email'=>'','telephone'=>'','role_code'=>'trade_customer','account_status'=>'pending'];
if (!$target && !isset($roles[$values['role_code']])) $values['role_code']=array_key_first($roles);
$history=[];
if ($target) { $q=$pdo->prepare('SELECT a.action,a.details,a.created_at,u.username AS actor FROM tblportaluseraudit a LEFT JOIN tblusers u ON u.id=a.actor_user_id WHERE a.target_user_id=? ORDER BY a.id DESC LIMIT 30');$q->execute([$id]);$history=$q->fetchAll(PDO::FETCH_ASSOC); }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – <?= $target?'Edit account':'Create account' ?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><style>.ua-editor{max-width:1000px}.ua-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.ua-wide{grid-column:1/-1}.ua-form label{font-weight:600;margin-bottom:5px}.ua-history{margin-top:18px}.ua-history table{min-width:570px}@media(max-width:650px){.ua-form{grid-template-columns:1fr}}</style></head>
<body class="staff-body"><?php include __DIR__.'/functions/menu.php';?><main class="staff-main ua-editor"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1><?= $target?'Edit account':'Create account' ?></h1><p><?= $target?ua_h($target['username']):'Create a new portal account' ?></p></div><a class="btn btn-outline-primary" href="staff-users.php">Back to users</a></header>
<?php if ($error):?><div class="alert alert-danger" role="alert"><?=ua_h($error)?> Re-enter any changes before saving.</div><?php endif;?>
<?php if ($flash):?><div class="alert alert-info" role="status"><?=ua_h($flash)?></div><?php endif;?>
<section class="staff-panel"><h2>Account details</h2><p>Changes apply to the new portal. The old Admin application still uses the original A/U/T user types and does not enforce portal suspensions.</p>
<form method="post" action="staff-user-edit.php<?= $id!==null?'?id='.$id:'' ?>" class="ua-form" autocomplete="off"><input type="hidden" name="csrf" value="<?=ua_h(ua_csrf())?>"><input type="hidden" name="action" value="save"><input type="hidden" name="revision" value="<?=ua_h($target['access_revision']??'')?>">
<div><label for="username">Username</label><input class="form-control" id="username" name="username" value="<?=ua_h($values['username'])?>" <?= $target?'readonly':'required minlength="4" maxlength="50" pattern="[A-Za-z0-9._\-]{4,50}" autocomplete="off"' ?>><div class="form-text">Usernames cannot be renamed; orders may refer to them.</div></div>
<div><label for="description">Name / company / branch</label><input class="form-control" id="description" name="description" maxlength="255" value="<?=ua_h($values['description'])?>"></div>
<div><label for="email">Email address</label><input class="form-control" id="email" name="email" maxlength="254" inputmode="email" value="<?=ua_h($values['email'])?>"><div class="form-text">Required for Trade. A changed Trade email must be verified again.</div></div>
<div><label for="telephone">Telephone</label><input class="form-control" id="telephone" name="telephone" maxlength="12" value="<?=ua_h($values['telephone'])?>"></div>
<div><label for="role">Portal role</label><select class="form-select" id="role" name="role_code" <?= $self?'disabled':'' ?>><?php foreach($roles as $r=>$type):?><option value="<?=ua_h($r)?>" <?= $values['role_code']===$r?'selected':'' ?>><?=ua_h(portal_role_label($r))?> (<?=ua_h($type)?>)</option><?php endforeach;?></select><?php if($self):?><input type="hidden" name="role_code" value="<?=ua_h($values['role_code'])?>"><?php endif;?></div>
<div><label for="status">Portal access</label><select class="form-select" id="status" name="account_status" <?= $self?'disabled':'' ?>><?php foreach(ua_statuses() as $s):?><option value="<?=$s?>" <?= $values['account_status']===$s?'selected':'' ?>><?=ucfirst($s)?></option><?php endforeach;?></select><?php if($self):?><input type="hidden" name="account_status" value="<?=ua_h($values['account_status'])?>"><?php endif;?></div>
<?php if (!$target):?><div><label for="password">Initial password</label><input class="form-control" id="password" name="password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></div><div><label for="confirm_password">Confirm initial password</label><input class="form-control" id="confirm_password" name="confirm_password" type="password" minlength="12" maxlength="72" required autocomplete="new-password"></div><div class="ua-wide form-text">Provide the initial password securely to the intended user; it is never emailed or logged. New accounts default to Pending; Trade accounts also require email verification. Verified active Trade accounts can request password recovery; staff recovery is managed separately.</div><?php else:?><div class="ua-wide form-text"><?= $self?'You cannot change your own role or status. Saving will require you to sign in again.':'Saved changes invalidate the account’s existing portal sessions. Staff-to-Trade conversion is not permitted. Staff role changes can change the legacy A/U type.' ?></div><?php endif;?>
<div class="ua-wide d-flex gap-2 flex-wrap"><button type="submit" class="btn btn-primary"><?= $target?'Save changes':'Create account' ?></button><a href="staff-users.php" class="btn btn-outline-secondary">Cancel</a></div></form></section>
<?php if($target && $target['usertype']==='T'):?><section class="staff-panel ua-history"><h2>Email verification</h2><?php if($target['account_status']==='pending'):?><p>To approve this account, first confirm email verification and then set Portal access to Active and save.</p><?php endif;?><p><?= (int)$target['unverified']?'Verification outstanding.':'Verified / legacy account.' ?></p><?php if((int)$target['unverified'] && $target['account_status']!=='suspended'):?><form method="post" action="staff-user-edit.php?id=<?=$id?>"><input type="hidden" name="csrf" value="<?=ua_h(ua_csrf())?>"><input type="hidden" name="revision" value="<?=ua_h($target['access_revision'])?>"><button class="btn btn-outline-primary" name="action" value="resend">Resend verification</button></form><?php endif;?></section><?php endif;?>
<?php if($target): $recoveryTarget=$target; $recoveryTarget['otp_code']=$target['unverified']?'outstanding':null;$recoveryTarget['verification_token_hash']=null; if(AssistedRecovery::canManage($actor,$recoveryTarget)):?><section class="staff-panel ua-history"><h2>Password recovery</h2><p><?= $target['usertype']==='T'?'Send a secure reset link to the registered email address.':'Issue a private one-time recovery code for this staff account.' ?> Your current password is required to authorise recovery.</p><a class="btn btn-outline-primary" href="staff-user-recovery.php?id=<?=$id?>">Manage password recovery</a></section><?php endif;endif;?>
<?php if($target):?><section class="staff-panel ua-history"><h2>Recent account changes</h2><?php if(!$history):?><p>No portal administration changes recorded yet.</p><?php else:?><div class="staff-table-scroll"><table><thead><tr><th>Date</th><th>Changed by</th><th>Action</th><th>Changes</th></tr></thead><tbody><?php foreach($history as $event):?><tr><td><?=ua_h($event['created_at'])?></td><td><?=ua_h($event['actor']??(in_array($event['action'],['staff_password_recovered','password_reset'],true)?'Recovery credential':'System / unknown'))?></td><td><?=ua_h(str_replace('_',' ',$event['action']))?></td><td><?php $details=json_decode((string)$event['details'],true);if(is_array($details))foreach($details as $field=>$change){if(!in_array($field,['usertype','role_code','account_status','description','email','telephone'],true))continue;echo ua_h(str_replace('_',' ',$field).': '.(is_array($change)?(($change['from']??'—').' → '.($change['to']??'—')):'changed')).'<br>'; }?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section><?php endif;?>
</main></body></html>
