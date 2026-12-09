<?php
require_once __DIR__.'/functions/portal_auth.php';
require_once __DIR__.'/app/Services/StaffOrders.php';
use App\Services\StaffOrders as Orders;
$actor=portal_require_permission('orders_manage');
header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
$pdo=\App\Db\Db::pdo();
function so_h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function so_money($v): string {return $v===null?'—':'£'.number_format((float)$v,2);}
function so_date($v): string {if(!$v)return 'Not recorded';$d=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$v);return $d && $d->format('Y-m-d')===$v?$d->format('D j M Y'):(string)$v;}
function so_url(string $stage,string $q='',int $page=1): string {return 'staff-orders.php?'.http_build_query(['stage'=>$stage,'q'=>$q,'page'=>$page]);}
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){http_response_code(405);exit('Method not allowed.');}
$stage=$_GET['stage']??'Open';if(!in_array($stage,Orders::STAGES,true))$stage='Open';
$search=$_GET['q']??'';if(!is_string($search)||strlen($search)>200)$search='';$search=trim($search);
$page=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;
$auditReady=Orders::auditReady($pdo);$canCorrect=portal_can($actor['role_code'],'orders_correct');
$error='';$flash='';$notice='';$history=[];$counts=null;$data=null;
if($method==='POST'){
    if(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf'])){http_response_code(403);exit('Refresh the page and try again.');}
    $id=filter_var($_POST['order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>2147483647]]);
    $from=$_POST['from']??null;$to=$_POST['to']??null;$rev=$_POST['revision']??null;
    try {
        if(!$id||!is_string($from)||!is_string($to)||!is_string($rev)||!Orders::allowed($actor['role_code'],$from,$to)) {http_response_code(403);throw new InvalidArgumentException('This status change is not permitted.');}
        $auditId=Orders::change($pdo,$actor,$id,$from,$to,$rev);
        $_SESSION['staff_order_flash']='Order #'.$id.' moved to '.$to.' — saved and verified.';
        // Email result never changes the verified order update.
        try {
            require_once __DIR__.'/app/Services/OrderNotifications.php';
            $result=\App\Services\OrderNotifications::status($pdo,$id,$auditId,$from,$to);
            if($result==='accepted')$_SESSION['staff_order_flash'].=' Customer email accepted by mail service.';
            elseif($result==='not eligible')$_SESSION['staff_order_notice']='Customer email not sent: no eligible verified portal account or the status changed again.';
            elseif($result==='failed'||$result==='already recorded')$_SESSION['staff_order_notice']='Customer email not confirmed. Order status is saved; review notification history on the dashboard.';
        } catch(Throwable $e){$_SESSION['staff_order_notice']='Customer email not confirmed. Order status is saved.';error_log('LTC customer status notification not confirmed for order #'.$id);}
        header('Location: '.so_url($from,$search,$page),true,303);exit;
    } catch(InvalidArgumentException $e){$error=$e->getMessage();if(http_response_code()!==403)http_response_code(409);}
    catch(Throwable $e){$error='The update could not be confirmed. Review the saved status before trying again.';http_response_code(503);error_log('LTC Staff Orders update: '.get_class($e));}
} else {$flash=(string)($_SESSION['staff_order_flash']??'');$notice=(string)($_SESSION['staff_order_notice']??'');unset($_SESSION['staff_order_flash'],$_SESSION['staff_order_notice']);}
try {
    $counts=Orders::counts($pdo);$data=Orders::listing($pdo,$stage,$search,$page,$auditReady);
    if($canCorrect&&$auditReady)foreach($data['orders'] as $o)$history[$o['order_id']]=Orders::history($pdo,(int)$o['order_id']);
} catch(Throwable $e){$data=null;$error='Orders could not be fully loaded. Please refresh and try again.';http_response_code(503);error_log('LTC Staff Orders read: '.get_class($e));}
function so_action(array $o,string $to,string $label,string $style,string $url): void {?>
<form method="post" action="<?=so_h($url)?>" class="so-action" data-confirm="<?=so_h('Move order #'.$o['order_id'].' to '.$to.'?')?>">
<input type="hidden" name="csrf" value="<?=so_h(portal_login_csrf())?>"><input type="hidden" name="order_id" value="<?=so_h($o['order_id'])?>"><input type="hidden" name="from" value="<?=so_h($o['order_processed'])?>"><input type="hidden" name="to" value="<?=so_h($to)?>"><input type="hidden" name="revision" value="<?=so_h($o['revision'])?>"><button type="submit" class="btn btn-sm <?=so_h($style)?>"><?=so_h($label)?></button></form><?php }
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – Staff Orders</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><link rel="stylesheet" href="css/staff-orders.css?v=20261203-4b"></head><body class="staff-body">
<?php include __DIR__.'/functions/menu.php'; ?>
<main class="staff-main so-main"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Orders</h1><p>Review and process Trade orders.</p></div><a class="btn btn-outline-primary" href="<?=so_h(so_url($stage,$search,$page))?>">Refresh orders</a></header>
<?php if($flash!==''):?><div class="alert alert-success" role="status"><?=so_h($flash)?></div><?php endif;?>
<?php if($notice!==''):?><div class="alert alert-warning" role="alert"><?=so_h($notice)?></div><?php endif;?>
<?php if($error!==''):?><div class="alert alert-danger" role="alert"><?=so_h($error)?></div><?php endif;?>
<?php if(!$auditReady):?><div class="alert alert-warning">Status changes are disabled until the order status audit table is available and transactional.</div><?php endif;?>
<nav class="so-stages" aria-label="Order stages"><?php foreach(Orders::STAGES as $s):?><a class="so-stage <?=$s===$stage?'selected':''?>" href="<?=so_h(so_url($s,$search))?>" <?=$s===$stage?'aria-current="page"':''?>><span><?=so_h($s)?></span><strong data-ltc-stage="<?=so_h($s)?>"><?=so_h($counts[$s]??'—')?></strong></a><?php endforeach;?></nav>
<form class="so-search" method="get" action="staff-orders.php"><input type="hidden" name="stage" value="<?=so_h($stage)?>"><label for="so-q" class="visually-hidden">Search orders</label><input class="form-control" id="so-q" type="search" name="q" maxlength="200" placeholder="Order number, account, name or reference" value="<?=so_h($search)?>"><button class="btn btn-primary">Search</button><?php if($search!==''):?><a class="btn btn-outline-secondary" href="<?=so_h(so_url($stage))?>">Clear</a><?php endif;?></form>
<?php if($data!==null):?><div class="so-list-heading"><h2><?=so_h($stage)?> orders</h2><span><?=so_h($data['total'])?> matching · page <?=so_h($data['page'])?> of <?=so_h($data['pages'])?></span></div>
<?php if(!$data['orders']):?><section class="staff-panel"><p class="mb-0">No matching orders at this stage.</p></section><?php endif;?>
<?php foreach($data['orders'] as $o):$id=(int)$o['order_id'];$next=Orders::next($stage);$prev=Orders::previous($stage);$url=so_url($stage,$search,$data['page']);$lines=$data['lines'][$id]??[];?><article class="staff-panel so-order" id="order-<?=$id?>">
<div class="so-summary"><div><h3>Order #<?=$id?></h3><span class="so-muted"><?=so_h(so_date($o['order_date']))?></span></div><div><span class="so-muted">Trade account</span><strong><?=so_h($o['order_user']??'—')?></strong></div><div><span class="so-muted">Reference / PO</span><strong><?=so_h($o['order_ref']??'—')?></strong></div><div><span class="so-muted">Tyres</span><strong><?=so_h($o['order_quantity']??'—')?></strong></div><div><span class="so-muted">Order ex VAT</span><strong><?=so_money($o['order_value'])?></strong></div><div class="so-actions"><?php if($auditReady && $next!==null):so_action($o,$next,$stage==='Open'?'Start processing':'Mark complete','btn-primary',$url);elseif($stage==='Complete'):?><span class="so-complete">Complete</span><?php endif;?></div></div>
<details class="so-details"><summary>Order details</summary><div class="so-detail-body"><div class="so-info"><div><span class="so-muted">Placed by</span><strong><?=so_h($o['order_name']??'—')?></strong></div><div><span class="so-muted">Delivery notes</span><div class="so-notes"><?=so_h($o['order_notes']?:'None recorded')?></div></div></div>
<?php if(!$lines):?><p>No order lines recorded.</p><?php else:?><table class="so-lines"><thead><tr><th>Tyre / EAN</th><th>Supplier</th><th>Qty</th><th>Unit buy ex VAT</th><th>Unit sell ex VAT</th><th>Line sell ex VAT</th><th>Estimated delivery</th></tr></thead><tbody><?php foreach($lines as $l):?><tr><td data-label="Tyre"><strong><?=so_h($l['TyreDesc']??'—')?></strong><small><?=so_h($l['EAN'])?></small></td><td data-label="Supplier"><?=so_h($l['Supplier'])?></td><td data-label="Quantity"><?=so_h($l['Quantity']??'—')?></td><td data-label="Unit buy ex VAT"><?=so_money($l['UnitBuyPrice'])?></td><td data-label="Unit sell ex VAT"><?=so_money($l['UnitSellPrice'])?></td><td data-label="Line sell ex VAT"><?=so_money($l['UnitSellPrice']===null||$l['Quantity']===null?null:(float)$l['UnitSellPrice']*(int)$l['Quantity'])?></td><td data-label="Estimated delivery"><?=so_h(so_date($l['delivery_date']))?></td></tr><?php endforeach;?></tbody></table><?php endif;?>
<?php if($canCorrect):?><div class="so-history"><h4>Status history</h4><?php if(empty($history[$id])):?><p>No new-portal status changes recorded.</p><?php else:foreach($history[$id] as $h):?><p><?=so_h($h['created_at'])?> · <?=so_h($h['actor_name'])?> · <?=so_h($h['previous_status'])?> → <?=so_h($h['new_status'])?></p><?php endforeach;endif;?><p class="so-muted">Latest 20 changes through this portal. Legacy Admin changes are not audited here.</p><?php if($auditReady&&$prev!==null)so_action($o,$prev,'Move back to '.$prev,'btn-outline-secondary',$url);?></div><?php endif;?></div></details></article><?php endforeach;?>
<?php if($data['pages']>1):?><nav class="so-pagination" aria-label="Order pages"><?php if($data['page']>1):?><a class="btn btn-outline-primary" href="<?=so_h(so_url($stage,$search,$data['page']-1))?>">Previous</a><?php endif;?><span>Page <?=$data['page']?> of <?=$data['pages']?></span><?php if($data['page']<$data['pages']):?><a class="btn btn-outline-primary" href="<?=so_h(so_url($stage,$search,$data['page']+1))?>">Next</a><?php endif;?></nav><?php endif;?>
<?php endif;?><p class="so-muted so-footer">Order status changes are shared with the existing Admin site. Optional customer status emails are sent only for eligible forward changes through this portal. Orders are never deleted here.</p></main>
<script>document.querySelectorAll('.so-action').forEach(function(form){form.addEventListener('submit',function(e){if(form.dataset.submitting==='1'||!window.confirm(form.dataset.confirm)){e.preventDefault();return;}form.dataset.submitting='1';form.querySelector('button').disabled=true;});});window.addEventListener('pageshow',function(){document.querySelectorAll('.so-action').forEach(function(f){delete f.dataset.submitting;f.querySelector('button').disabled=false;});});</script></body></html>
