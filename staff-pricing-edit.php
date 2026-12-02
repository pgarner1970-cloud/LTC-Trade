<?php
require_once __DIR__.'/functions/portal_auth.php';
$actor=portal_require_permission('pricing_view');
require_once __DIR__.'/app/Services/RimMarkupMaintenance.php';
require_once __DIR__.'/functions/account_security.php';
use App\Services\RimMarkupMaintenance as Maintenance;
use App\Services\PricingPreview as Preview;
if($actor['role_code']!=='system_admin'){http_response_code(403);exit('System Administrator access required.');}
header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
function h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);if(!$id){http_response_code(400);exit('Invalid rim reference.');}
$pdo=\App\Db\Db::pdo();$row=Maintenance::row($pdo,$id);if(!$row){http_response_code(404);exit('Rim record not found.');}
$enabled=Maintenance::mayEdit($actor);$error='';$success='';$proposal=null;
$trade=(string)$row['rimMarkupTrade'];$mail=(string)$row['rimMarkupMailOrder'];$reason='';
try{$trade=Preview::decimal(Maintenance::storedAmount($row['rimMarkupTrade']));$mail=Preview::decimal(Maintenance::storedAmount($row['rimMarkupMailOrder']));}catch(InvalidArgumentException $e){}
$method=$_SERVER['REQUEST_METHOD']??'GET';
if($method==='POST') {
    if(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf'])){http_response_code(403);exit('Refresh the page and try again.');}
    $action=$_POST['action']??'';
    try {
        if($action==='preview') {
            unset($_SESSION['pricing_proposal']);
            foreach(['trade','mail','reason'] as $k){if(!is_string($_POST[$k]??null))throw new InvalidArgumentException('Invalid input.');$$k=trim($_POST[$k]);}
            if(!is_string($_POST['revision']??null)||!hash_equals(Maintenance::snapshot($row),$_POST['revision']))throw new InvalidArgumentException('The rim record changed. Reload and review again.');
            [$trade,$mail,$reason]=Maintenance::validate($trade,$mail,$reason);
            $proposal=['id'=>$id,'actor'=>$actor['id'],'revision'=>Maintenance::snapshot($row),'trade'=>$trade,'mail'=>$mail,'reason'=>$reason,'expires'=>time()+600,'nonce'=>bin2hex(random_bytes(16))];
            $_SESSION['pricing_proposal']=$proposal;
        } elseif($action==='save') {
            $p=$_SESSION['pricing_proposal']??null;unset($_SESSION['pricing_proposal']);
            if(!$enabled)throw new InvalidArgumentException('Live pricing edits are disabled.');
            if(!is_array($p)||$p['id']!==$id||$p['actor']!==$actor['id']||$p['expires']<time()||!is_string($_POST['nonce']??null)||!hash_equals($p['nonce'],$_POST['nonce']))throw new InvalidArgumentException('Preview expired. Review the proposed change again.');
            if(($_POST['confirm']??'')!=='1')throw new InvalidArgumentException('Confirm that LTC has approved this live price change.');
            if(!is_string($_POST['password']??null)||strlen($_POST['password'])>1024)throw new InvalidArgumentException('Enter your current password.');
            if(!security_rate('pricing_edit',$actor['username'],25,8))throw new InvalidArgumentException('Too many attempts. Try again later.');
            Maintenance::save($pdo,$actor,$id,$p['revision'],$p['trade'],$p['mail'],$p['reason'],$_POST['password']);
            $_SESSION['pricing_success_id']=$id;header('Location: staff-pricing-edit.php?id='.$id, true,303);exit;
        } else throw new InvalidArgumentException('Invalid action.');
    }catch(InvalidArgumentException $e){$error=$e->getMessage();}catch(Throwable $e){error_log('LTC pricing maintenance failed: '.get_class($e));$error='The pricing change was not confirmed. Check the database and audit history before retrying.';}
} elseif($method==='GET') {unset($_SESSION['pricing_proposal']);if(($_SESSION['pricing_success_id']??null)===$id){$success='Pricing verification: VERIFIED OK. The approved update and audit record were committed.';unset($_SESSION['pricing_success_id']);}}
else {http_response_code(405);exit('Method not allowed.');}
$audit=[];$auditError=false;try{$q=$pdo->prepare('SELECT actor_user_id,previous_values,new_values,approval_reason,created_at FROM tblportalpricingaudit WHERE rim_ref=? ORDER BY id DESC LIMIT 50');$q->execute([$id]);$audit=$q->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){$auditError=true;}
function markup_summary(string $json): string {$a=json_decode($json,true);return is_array($a)?'Trade £'.($a['rimMarkupTrade']??'—').' / Mail order £'.($a['rimMarkupMailOrder']??'—'):'Unavailable';}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – Rim markup maintenance</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"></head><body class="staff-body"><?php include __DIR__.'/functions/menu.php';?><main class="staff-main"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Rim markup maintenance</h1><p>Rim <?=h($row['rimDesc'])?> · reference <?=h($id)?></p></div><a class="btn btn-outline-primary" href="staff-pricing.php">Back to pricing</a></header>
<section class="staff-panel mb-3"><h2>Live configuration</h2><p>Current Trade markup: £<?=h($row['rimMarkupTrade'])?> · Mail order markup: £<?=h($row['rimMarkupMailOrder'])?>.</p><p>Changes to this shared table can affect the original Admin application and other consumers. The legacy retail formula has not been verified. Existing orders are not edited.</p><?php if(!$enabled):?><p class="staff-muted">Live editing is disabled. You may preview changes, but cannot save them.</p><?php endif;?><?php if($error):?><p class="staff-error" role="alert"><?=h($error)?></p><?php endif;?><?php if($success):?><p class="text-success" role="status"><?=h($success)?></p><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=h(portal_login_csrf())?>"><input type="hidden" name="action" value="preview"><input type="hidden" name="revision" value="<?=h(Maintenance::snapshot($row))?>"><div class="row g-3"><div class="col-md-6"><label class="form-label" for="trade">Trade markup (£)</label><input class="form-control" id="trade" name="trade" type="number" step="0.01" min="0" max="1000" required value="<?=h($trade)?>"></div><div class="col-md-6"><label class="form-label" for="mail">Mail order markup (£)</label><input class="form-control" id="mail" name="mail" type="number" step="0.01" min="0" max="1000" required value="<?=h($mail)?>"></div><div class="col-12"><label class="form-label" for="reason">Approval reference or reason</label><input class="form-control" id="reason" name="reason" minlength="5" maxlength="255" required value="<?=h($reason)?>"></div></div><button class="btn btn-primary mt-3">Preview changes</button></form></section>
<?php if($proposal):?><section class="staff-panel mb-3"><h2>Review proposed changes</h2><p>Trade example for a £50.00 buy cost: £<?=h(number_format(50+(float)$row['rimMarkupTrade'],2))?> → £<?=h(number_format(50+(float)$trade,2))?> excluding VAT. Mail order markup: £<?=h($row['rimMarkupMailOrder'])?> → £<?=h($mail)?>. Approval reason: <?=h($reason)?>.</p><?php if($enabled&&!$auditError):?><form method="post"><input type="hidden" name="csrf" value="<?=h(portal_login_csrf())?>"><input type="hidden" name="action" value="save"><input type="hidden" name="nonce" value="<?=h($proposal['nonce'])?>"><label class="form-label" for="password">Confirm your current password</label><input class="form-control" type="password" id="password" name="password" autocomplete="current-password" required><div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="confirm" name="confirm" value="1" required><label class="form-check-label" for="confirm">LTC has approved this change and I understand it affects live shared pricing.</label></div><button class="btn btn-danger mt-3">Save approved live markup</button></form><?php else:?><p class="staff-muted mb-0">Saving is unavailable.</p><?php endif;?></section><?php endif;?>
<section class="staff-panel"><h2>Pricing audit history</h2><?php if($auditError):?><p class="staff-error">Audit history unavailable. Check the database migration.</p><?php elseif(!$audit):?><p>No changes recorded through this portal.</p><?php else:?><div class="staff-table-scroll"><table><thead><tr><th>Date</th><th>Actor ID</th><th>Previous values</th><th>New values</th><th>Approval reason</th></tr></thead><tbody><?php foreach($audit as $a):?><tr><td><?=h($a['created_at'])?></td><td><?=h($a['actor_user_id'])?></td><td><?=h(markup_summary($a['previous_values']))?></td><td><?=h(markup_summary($a['new_values']))?></td><td><?=h($a['approval_reason'])?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?><p class="mb-0">Changes made directly in the old Admin site are not recorded here.</p></section></main></body></html>
