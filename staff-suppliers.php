<?php
require_once __DIR__.'/functions/portal_auth.php';
require_once __DIR__.'/app/Services/SupplierMaintenance.php';
require_once __DIR__.'/functions/deliveryfunctions.php';
use App\Services\SupplierMaintenance as SM;
$actor=portal_require_permission('suppliers_manage');
header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){http_response_code(405);exit('Method not allowed.');}
$pdo=\App\Db\Db::pdo();
function sup_h($value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function sup_name($v): string {if(!is_string($v)||!preg_match('/\A[A-Za-z0-9_-]{1,10}\z/D',$v))throw new InvalidArgumentException('Invalid supplier.');return $v;}
$error='';$flash='';$selected=null;$rows=[];$history=[];$data=null;$estimate=null;$auditReady=false;
$tz=new DateTimeZone('Europe/London');$now=new DateTimeImmutable('now',$tz);
try {$pdo->query('SELECT id FROM tblportalsupplieraudit LIMIT 1');$auditReady=true;}catch(Throwable $e){error_log('LTC supplier audit unavailable: '.get_class($e));}
if($method==='POST'){
    if(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf'])){http_response_code(403);exit('Refresh the page and try again.');}
    try{
        $selected=sup_name($_POST['supplier']??null);
        if(!$auditReady)throw new InvalidArgumentException('Install the supplier audit table before saving.');
        $rev=$_POST['revision']??null;
        if(!is_string($rev)||!preg_match('/\A[a-f0-9]{64}\z/D',$rev))throw new InvalidArgumentException('Refresh the page before saving.');
        $next=SM::validate($_POST);
        $saved=SM::save($pdo,$actor,$selected,$rev,$next);
        $_SESSION['supplier_flash']=$saved?'Supplier settings saved and verified.':'No changes to save.';
        header('Location: staff-suppliers.php?supplier='.rawurlencode($selected),true,303);exit;
    }catch(InvalidArgumentException $e){$error=$e->getMessage();http_response_code(400);}
     catch(Throwable $e){$error='Save could not be confirmed. Review the current saved settings before trying again.';http_response_code(503);error_log('LTC supplier save: '.get_class($e));}
}else{
    $flash=(string)($_SESSION['supplier_flash']??'');unset($_SESSION['supplier_flash']);
    if(isset($_GET['supplier']))try{$selected=sup_name($_GET['supplier']);}catch(InvalidArgumentException $e){$error=$e->getMessage();http_response_code(400);}
}
try{
    $rows=$pdo->query('SELECT u.Supplier,u.LastUpdate,u.Active,u.TradeEnabled,u.ProcessingBufferMinutes,(SELECT COUNT(*) FROM tblsupplierdeliveryrules r WHERE r.Supplier=u.Supplier AND r.OrderDay BETWEEN 1 AND 7) AS rule_count FROM tbltyredataupdates u ORDER BY u.Supplier')->fetchAll(PDO::FETCH_ASSOC);
    if($selected!==null){
        $data=SM::load($pdo,$selected);
        if(!$data){$error='Supplier not found.';http_response_code(404);}
        else{
            $selected=$data['supplier'];
            $estimate=trade_delivery_estimate($pdo,$selected,$now);
            if($auditReady){$q=$pdo->prepare('SELECT actor_name,created_at,previous_values,new_values FROM tblportalsupplieraudit WHERE supplier=? ORDER BY id DESC LIMIT 20');$q->execute([$selected]);$history=$q->fetchAll(PDO::FETCH_ASSOC);}
        }
    }
}catch(Throwable $e){$error='Supplier configuration could not be fully loaded.';http_response_code(503);error_log('LTC supplier load: '.get_class($e));$data=null;}
function sup_feed($value,DateTimeImmutable $now): array {
    if($value===null||$value==='')return ['Not recorded','text-secondary'];
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$value,$now->getTimezone());
    if(!$dt||$dt->format('Y-m-d H:i:s')!==$value)return ['Unrecognised timestamp','text-warning'];
    $age=$now->getTimestamp()-$dt->getTimestamp();
    if($age<0)return ['Future timestamp – check clock','text-warning'];
    return [$age>=86400?'Over 24 hours old':($age>=3600?floor($age/3600).' hours ago':floor($age/60).' minutes ago'),$age>=86400?'text-danger':'text-secondary'];
}
function sup_date(DateTimeImmutable $day,int $days): string {return $day->modify('+'.$days.' days')->format('D j M');}
function sup_preview(array $r,int $buffer,int $day,DateTimeImmutable $now): string {
    $base=$now->setTime(0,0)->modify('+'.(($day-(int)$now->format('N')+7)%7).' days');
    if($r['cutoff']===null)return sup_date($base,$r['before']).' (all day)';
    $cut=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$base->format('Y-m-d').' '.$r['cutoff'],$now->getTimezone());
    if(!$cut)return 'Invalid cutoff';
    $effective=$cut->modify('-'.$buffer.' minutes');
    return 'Before '.$effective->format('H:i').': '.sup_date($base,$r['before']).'; otherwise: '.($r['after']===null?'Unavailable':sup_date($base,$r['after']));
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – Suppliers</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><style>
.sup-panel{margin-bottom:16px}.sup-fields{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;margin:16px 0}.sup-days{display:grid;gap:10px}.sup-day{border:1px solid #dce4ed;border-radius:8px;padding:12px;display:grid;grid-template-columns:minmax(94px,.9fr) repeat(3,minmax(0,1fr));gap:10px;align-items:start}.sup-day h3{font-size:1rem;margin:4px 0 8px}.sup-preview{grid-column:1/-1;font-size:.85rem;color:#536579}.sup-day label,.sup-fields label{font-size:.84rem;font-weight:600}.sup-day small{display:block;color:#536579}.sup-audit pre{white-space:pre-wrap;overflow-wrap:anywhere;font-size:.8rem}.sup-list{min-width:680px}.sup-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-top:16px}.sup-note{font-size:.85rem;color:#536579}.sup-feed{font-size:.8rem;display:block}@media(max-width:680px){.sup-fields{grid-template-columns:1fr}.sup-day{grid-template-columns:repeat(2,minmax(0,1fr))}.sup-day>div:first-child{grid-column:1/-1}.sup-list{min-width:0}.sup-list thead{display:none}.sup-list tr{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));border-bottom:1px solid #dce4ed;padding:8px 0}.sup-list td,.sup-list th{border:0;padding:5px}.sup-list td:before{content:attr(data-label);display:block;color:#536579;font-size:.72rem;font-weight:600}.sup-list th{grid-column:1/-1}.sup-list td:last-child{grid-column:1/-1}.sup-list td:last-child a{width:100%}}
</style></head><body class="staff-body"><?php include __DIR__.'/functions/menu.php';?><main class="staff-main"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Suppliers</h1><p>Stock feed visibility, processing buffers and weekly delivery rules</p></div><a class="btn btn-outline-primary" href="staff-suppliers.php">Supplier list</a></header>
<?php if($error!==''):?><div class="alert alert-danger" role="alert"><?=sup_h($error)?> Submitted changes are not retained in the form; review the saved values.</div><?php endif;?>
<?php if($flash!==''):?><div class="alert alert-success" role="status"><?=sup_h($flash)?></div><?php endif;?>
<?php if(!$auditReady):?><div class="alert alert-warning">Audit table unavailable. Editing is disabled until the audit migration is installed.</div><?php endif;?>
<section class="staff-panel sup-panel"><h2>Supplier overview</h2><p>Trade requires both Active and Trade enabled, plus a usable delivery estimate from weekly rules and dated calendar exceptions. Stock feed warnings use a provisional 24-hour threshold and do not automatically disable suppliers.</p><div class="staff-table-scroll"><table class="sup-list"><thead><tr><th>Supplier</th><th>Last recorded update</th><th>Active</th><th>Trade enabled</th><th>Buffer</th><th>Weekly rules</th><th>Action</th></tr></thead><tbody>
<?php foreach($rows as $r):$feed=sup_feed($r['LastUpdate'],$now);?><tr><th scope="row"><?=sup_h($r['Supplier'])?></th><td data-label="Last update"><?=sup_h($r['LastUpdate']??'—')?><span class="sup-feed <?=sup_h($feed[1])?>"><?=sup_h($feed[0])?></span></td><td data-label="Active"><?=((int)$r['Active']===1)?'Yes':'No'?></td><td data-label="Trade enabled"><?=((int)$r['TradeEnabled']===1)?'Yes':'No'?></td><td data-label="Buffer"><?=(int)$r['ProcessingBufferMinutes']?> min</td><td data-label="Weekly rules" class="<?=((int)$r['rule_count']!==7)?'text-secondary':''?>"><?=(int)$r['rule_count']?> / 7</td><td><a class="btn btn-outline-primary btn-sm" href="staff-suppliers.php?supplier=<?=rawurlencode($r['Supplier'])?>#supplier-editor"><?=$auditReady?'Edit':'View'?></a></td></tr><?php endforeach;?>
</tbody></table></div></section>
<?php if($data!==null):?><section id="supplier-editor" class="staff-panel sup-panel" style="scroll-margin-top:70px"><h2><?=sup_h($selected)?> – configuration</h2><p>Saved Trade delivery estimate as at <?=sup_h($now->format('D j M H:i T'))?>: <strong><?=sup_h($estimate?$estimate['label']:'Unavailable or not enabled')?></strong><?php if($estimate&&$estimate['effective_cutoff']!==null):?> · effective cut-off <?=sup_h($estimate['effective_cutoff'])?><?php endif;?></p>
<div class="alert alert-warning">Active is a shared database flag. Changing it affects new Staff and Trade search eligibility and may affect other systems using this database. Trade enabled controls Trade visibility. Confirm delivery arrangements before making changes.</div>
<form method="post" action="staff-suppliers.php?supplier=<?=rawurlencode($selected)?>#supplier-editor"><input type="hidden" name="supplier" value="<?=sup_h($selected)?>"><input type="hidden" name="csrf" value="<?=sup_h(portal_login_csrf())?>"><input type="hidden" name="revision" value="<?=sup_h(SM::revision($data))?>"><fieldset <?=$auditReady?'':'disabled'?>>
<div class="sup-fields"><div><label for="sup-active">Active</label><select class="form-select" id="sup-active" name="active"><option value="1" <?=$data['active']===1?'selected':''?>>Yes – active</option><option value="0" <?=$data['active']===0?'selected':''?>>No – disabled</option></select></div><div><label for="sup-trade">Trade enabled</label><select class="form-select" id="sup-trade" name="trade"><option value="1" <?=$data['trade']===1?'selected':''?>>Yes – show in Trade</option><option value="0" <?=$data['trade']===0?'selected':''?>>No – Staff only if active</option></select></div><div><label for="sup-buffer">Processing buffer (minutes)</label><input class="form-control" id="sup-buffer" type="number" min="0" max="1439" step="1" name="buffer" required value="<?=sup_h($data['buffer'])?>"></div></div>
<h2>Weekly delivery rules</h2><p>Lead times are calendar days: 0 = same day, 1 = next day. A blank cut-off means the before value applies all day; leave after blank. With a cut-off, blank after means unavailable after that time. The effective cut-off deducts the processing buffer. At the exact cut-off the after rule applies. Dated exceptions are maintained in the Delivery Calendar. The weekly previews below exclude calendar overrides.</p>
<div class="sup-days"><?php foreach(['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'] as $idx=>$label):$i=$idx+1;$r=$data['days'][$i]??null;$prefix='days['.$i.']';?><div class="sup-day"><div><h3><?=sup_h($label)?></h3><label for="configured-<?=$i?>">Rule</label><select class="form-select form-select-sm" id="configured-<?=$i?>" name="<?=$prefix?>[configured]"><option value="1" <?=$r!==null?'selected':''?>>Configured</option><option value="0" <?=$r===null?'selected':''?>>Not configured</option></select></div><div><label for="cutoff-<?=$i?>">Actual cut-off</label><input class="form-control" id="cutoff-<?=$i?>" type="time" step="1" name="<?=$prefix?>[cutoff]" value="<?=sup_h($r['cutoff']??'')?>"><small>Blank = no cut-off</small></div><div><label for="before-<?=$i?>">Before (days)</label><input class="form-control" id="before-<?=$i?>" type="number" min="0" max="255" name="<?=$prefix?>[before]" value="<?=sup_h($r['before']??'')?>"></div><div><label for="after-<?=$i?>">After (days)</label><input class="form-control" id="after-<?=$i?>" type="number" min="0" max="255" name="<?=$prefix?>[after]" value="<?=sup_h($r['after']??'')?>"></div><div class="sup-preview">Saved rule: <?=sup_h($r===null?'Not configured':sup_preview($r,$data['buffer'],$i,$now))?></div></div><?php endforeach;?></div>
<p class="mt-3">All seven days must be configured for an active Trade-enabled supplier. Setting a day to Not configured removes that day's rule when saved. Existing rule IDs are preserved when editing.</p><div class="sup-actions"><button class="btn btn-primary" type="submit">Save and verify settings</button><a class="btn btn-outline-secondary" href="staff-suppliers.php?supplier=<?=rawurlencode($selected)?>#supplier-editor">Reload saved values</a></div></fieldset></form></section>
<section class="staff-panel sup-panel"><h2>Legacy reference (read-only)</h2><p>Display name: <?=sup_h($data['display_name']??'—')?> · DeliveryRule: <?=sup_h($data['legacy_rule']??'—')?> · SupplierCutoff: <?=sup_h($data['legacy_cutoff']??'—')?></p><p class="mb-0">These columns and the stock import timestamp are not changed by this screen. Current Trade delivery estimates use the weekly rules plus dated calendar exceptions.</p></section>
<section class="staff-panel sup-panel sup-audit"><h2>Recent changes</h2><?php if(!$history):?><p>No audit entries available.</p><?php else:foreach($history as $h):?><details class="border-bottom py-2"><summary><?=sup_h($h['created_at'])?> · <?=sup_h($h['actor_name'])?></summary><p>Previous values</p><pre><?=sup_h(json_encode(json_decode($h['previous_values'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES))?></pre><p>New values</p><pre><?=sup_h(json_encode(json_decode($h['new_values'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES))?></pre></details><?php endforeach;endif;?></section><?php endif;?>
</main></body></html>
