<?php
require_once __DIR__.'/functions/trade_pricing_staff.php';
use App\Services\TradePricingRules as Rules;
use App\Services\TradePricingAdmin as Admin;
use App\Services\PricingPreview as Preview;
$actor=tp_guard();$pdo=\App\Db\Db::pdo();$edit=Admin::mayEdit($actor);$error='';$success='';$proposal=null;
try{$id=tp_id('id',true);if(!$id&&!$edit){http_response_code(403);exit('Editing disabled or not authorised.');}$row=$id?Admin::row($pdo,$id):null;if($id&&!$row){http_response_code(404);exit('Rule not found.');}$customers=Admin::customers($pdo);$all=Rules::readRules($pdo);Rules::activeRules($all);}catch(Throwable $e){http_response_code(503);exit('Trade rules unavailable. Check the database migration.');}
$default=$id&&(int)$row['priority']===0;
$new=['name'=>'','priority'=>10000,'enabled'=>0,'rim_size'=>null,'brand_key'=>null,'tier_key'=>null,'account_level'=>null,'account_id'=>null,'stock_source'=>null,'method'=>'fixed','fixed_pence'=>200,'percent_bps'=>0,'minimum_pence'=>0];
$used=array_map(static fn($r)=>(int)$r['priority'],$all);while(in_array($new['priority'],$used,true))$new['priority']++;
$v=$row?Rules::normalize($row):$new;$reason='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    try{
        if(tp_field('action')==='preview'){
            unset($_SESSION['trade_pricing_proposal']);$reason=Admin::reason(tp_field('reason'));
            $revision=Rules::integer(tp_field('revision'),0,4294967295,'revision');if($revision!==Admin::revision($row))throw new InvalidArgumentException('Rule changed. Reload and preview again.');
            $v=Rules::fromForm($_POST);
            if($default!==($v['priority']===0))throw new InvalidArgumentException('The default rule cannot be replaced or made conditional.');
            foreach($all as $other)if((int)$other['id']!==$id&&(int)$other['priority']===$v['priority'])throw new InvalidArgumentException('That priority is already assigned to another rule.');
            if($v['account_id']!==null&&!in_array($v['account_id'],array_map(static fn($c)=>(int)$c['id'],$customers),true))throw new InvalidArgumentException('Choose a valid Trade account.');
            $proposal=tp_proposal('rule',$id,$actor,$revision,$v,$reason);
        }elseif(tp_field('action')==='save'){
            $p=tp_consume('rule',$id,$actor);$saved=Admin::saveRule($pdo,$actor,$id,$p['rev'],$p['data'],$p['reason'],tp_field('password'));
            $_SESSION['trade_pricing_success']='rule:'.$saved;header('Location: staff-trade-pricing-rule.php?id='.$saved,true,303);exit;
        }else throw new InvalidArgumentException('Invalid action.');
    }catch(InvalidArgumentException $e){$error=$e->getMessage();}catch(Throwable $e){error_log('LTC Trade rule write failed: '.get_class($e));$error='The change was not confirmed. Check the stored rule and audit history before retrying.';}
}elseif(($_SESSION['trade_pricing_success']??null)==='rule:'.$id){$success='Pricing verification: VERIFIED OK. The Trade rule and audit record were committed.';unset($_SESSION['trade_pricing_success']);}
// Canonical amounts are used even if a user entered an invalid proposal.
function tp_option($a,$b): string {return (string)$a===(string)$b?' selected':'';}
function tp_input(string $label,string $name,$value,string $type='text',string $extra=''): void {echo '<div class="col-md-6"><label class="form-label" for="'.tp_h($name).'">'.tp_h($label).'</label><input class="form-control" id="'.tp_h($name).'" name="'.tp_h($name).'" type="'.tp_h($type).'" value="'.tp_h($value).'" '.$extra.'></div>';}
tp_head($id?'Review Trade pricing rule':'Create Trade pricing rule','Trade-only configuration · Preview before saving');tp_messages($error,$success);
?>
<section class="staff-panel tp-panel"><h2><?=$row?'Current rule':'New rule'?></h2><?php if($row):?><p><?=tp_h($row['name'])?> · Priority <?=tp_h($row['priority'])?> · <?=tp_h(tp_conditions($row))?> · <?=tp_h(tp_summary($row))?> · <?=((int)$row['enabled']?'Enabled':'Disabled')?></p><?php else:?><p>New rules start disabled. Choose Enabled to apply one when the rules engine is on.</p><?php endif;?><p>Conditions left blank match any value. A rule's priority must be unique. Higher priority wins; conditions do not stack. The default (priority 0) always stays enabled and unconditional.</p>
<form method="post"><?php tp_csrf();?><input type="hidden" name="action" value="preview"><input type="hidden" name="revision" value="<?=Admin::revision($row)?>"><div class="row g-3">
<?php tp_input('Rule name','name',$v['name'],'text','maxlength="120" required');tp_input('Priority','priority',$v['priority'],'number','min="'.($default?'0':'1').'" max="1000000" step="1" required '.($default?'readonly':''));?>
<div class="col-md-6"><label for="enabled" class="form-label">Status</label><select name="enabled" id="enabled" class="form-select"><option value="1"<?=tp_option($v['enabled'],1)?>>Enabled</option><?php if(!$default):?><option value="0"<?=tp_option($v['enabled'],0)?>>Disabled / draft</option><?php endif;?></select></div>
<div class="col-md-6"><label for="method" class="form-label">Markup method</label><select id="method" name="method" class="form-select"><?php foreach(['fixed'=>'Fixed amount','percentage'=>'Percentage of buy cost','combined'=>'Fixed + percentage'] as $k=>$l):?><option value="<?=tp_h($k)?>"<?=tp_option($v['method'],$k)?>><?=tp_h($l)?></option><?php endforeach;?></select></div>
<?php tp_input('Fixed amount (£)','fixed',Preview::decimal($v['fixed_pence']),'number','min="0" max="1000" step="0.01" required');tp_input('Markup percentage (%)','percentage',Preview::decimal($v['percent_bps']),'number','min="0" max="1000" step="0.01" required');tp_input('Minimum markup (£)','minimum',Preview::decimal($v['minimum_pence']),'number','min="0" max="1000" step="0.01" required');?>
<div class="col-12 tp-help">Percentage applies to the buy price, not margin. Minimum is a floor. Fixed and percentage fields not used by the selected method are cleared when previewed.</div>
<div class="col-12"><h2>Matching conditions</h2></div>
<?php if($default):foreach(['rim_size','brand_key','tier_key','account_level','account_id','stock_source'] as $k):?><input type="hidden" name="<?=tp_h($k)?>" value=""><?php endforeach;?><div class="col-12"><p>Default rule applies only when no higher-priority rule matches.</p></div><?php else:
tp_input('Rim size (inches; blank = any)','rim_size',$v['rim_size'],'number','min="1" max="99" step="0.01"');tp_input('Manufacturer (blank = any)','brand_key',$v['brand_key'],'text','maxlength="100"');tp_input('Account level code (blank = any)','account_level',$v['account_level'],'text','maxlength="40"'); ?>
<div class="col-md-6"><label for="tier_key" class="form-label">Brand tier</label><select class="form-select" id="tier_key" name="tier_key"><option value="">Any</option><?php foreach(['Budget','Mid-range','Premium'] as $t):?><option value="<?=tp_h($t)?>"<?=tp_option($v['tier_key'],$t)?>><?=tp_h($t)?></option><?php endforeach;?></select></div>
<div class="col-md-6"><label for="account_id" class="form-label">Specific Trade account</label><select class="form-select" id="account_id" name="account_id"><option value="">Any</option><?php foreach($customers as $c):?><option value="<?=tp_h($c['id'])?>"<?=tp_option($v['account_id'],$c['id'])?>><?=tp_h($c['username'].' — '.($c['description']??''))?></option><?php endforeach;?></select></div>
<div class="col-md-6"><label for="stock_source" class="form-label">Stock source</label><select class="form-select" id="stock_source" name="stock_source"><option value="">Any</option><option value="LTC"<?=tp_option($v['stock_source'],'LTC')?>>LTC own stock</option><option value="EXTERNAL"<?=tp_option($v['stock_source'],'EXTERNAL')?>>External supplier</option></select></div><?php endif;?>
<div class="col-12"><label class="form-label" for="reason">Reason / development test reference</label><input class="form-control" name="reason" id="reason" minlength="5" maxlength="255" required value="<?=tp_h($reason)?>"></div></div><button class="btn btn-primary mt-3">Preview rule</button></form></section>
<?php if($proposal):?><section class="staff-panel tp-panel"><h2>Proposed rule</h2><p><?=tp_h($v['name'])?> · Priority <?=tp_h($v['priority'])?> · <?=tp_h(tp_conditions($v))?> · <?=tp_h(tp_summary($v))?> · <?=$v['enabled']?'Enabled':'Disabled'?></p><p>These examples assume this rule wins for a matching tyre. Test matching rules from the Pricing home to verify precedence after saving.</p><div class="staff-table-scroll"><table><thead><tr><th>Buy ex VAT</th><th>Markup</th><th>Proposed sell ex VAT</th></tr></thead><tbody><?php foreach([2000,5000,10000] as $cost):$p=Preview::calculate($cost,$v['method'],$v['fixed_pence'],$v['percent_bps'],$v['minimum_pence']);?><tr><td><?=tp_h(Preview::money($cost))?></td><td><?=tp_h(Preview::money($p['markup']))?></td><td><?=tp_h(Preview::money($p['sell']))?></td></tr><?php endforeach;?></tbody></table></div><p class="mt-3">Reason: <?=tp_h($reason)?></p><?php tp_confirm($proposal,$actor);?></section><?php endif;tp_history($pdo,'rule',$id);tp_end();
