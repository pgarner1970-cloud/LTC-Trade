<?php
require_once __DIR__.'/functions/trade_pricing_staff.php';
require_once __DIR__.'/app/Services/RimRetailPricing.php';
use App\Services\PricingService as Pricing;
use App\Services\RimTradePricing as Rim;
use App\Services\RimRetailPricing as Retail;
use App\Services\RimTradePricingAdmin as Admin;
use App\Services\PricingPreview as Preview;
$actor=tp_guard();$pdo=\App\Db\Db::pdo();$edit=Admin::mayEdit($actor);$active=Pricing::rulesEnabled();$error='';$success='';$rows=[];$history=[];$loadErrors=[];
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if(!$edit){http_response_code(403);exit('Pricing editing is not authorised.');}
    try {
        $kind=tp_field('kind');
        $rim=Rim::rim(tp_field('rim_size'));
        if($kind==='row'){
            $settings=[];
            foreach(['retail','trade'] as $type){
                $revision=Rim::integer(tp_field($type.'_revision'),0,2147483646,'revision');
                $settings[$type]=['revision'=>$revision];
                if($revision!==0){$settings[$type]['method']=tp_field($type.'_method');$settings[$type]['markup']=tp_field($type.'_markup');}
            }
            $changed=Admin::saveRow($pdo,$actor,$rim,$settings);
            $_SESSION['rim_pricing_flash']=$changed?'Rim markups saved and verified.':'Rim markups unchanged.';
        }else{
            if(!in_array($kind,['trade','retail'],true))throw new InvalidArgumentException('Invalid pricing type.');
            $revision=Rim::integer(tp_field('revision'),0,2147483646,'revision');
            if($revision!==0)throw new InvalidArgumentException('Use Save row to edit existing markups.');
            if($kind==='trade'&&$rim==='0.00')throw new InvalidArgumentException('Edit the existing Trade default row.');
            $changed=Admin::save($pdo,$actor,$rim,$revision,tp_field('method'),tp_field('markup'),$kind);
            $_SESSION['rim_pricing_flash']=($kind==='trade'?'Trade':'LTC retail').($changed?' markup saved and verified.':' markup unchanged.');
        }
        header('Location: staff-pricing.php',true,303);exit;
    } catch(InvalidArgumentException $e){$error=$e->getMessage();http_response_code(400);}
      catch(Throwable $e){$error='Could not save the markup. No successful change has been confirmed. Refresh before trying again.';http_response_code(503);error_log('LTC rim pricing save: '.get_class($e));}
} else {$success=(string)($_SESSION['rim_pricing_flash']??'');unset($_SESSION['rim_pricing_flash']);}
foreach(['trade','retail'] as $kind){
    try{$rows[$kind]=$kind==='trade'?Rim::load($pdo):Retail::load($pdo);}catch(Throwable $e){$loadErrors[$kind]=true;http_response_code(503);error_log('LTC '.$kind.' rim pricing load: '.get_class($e));}
    try{$history[$kind]=Admin::history($pdo,$kind);}catch(Throwable $e){$history[$kind]=null;error_log('LTC '.$kind.' rim pricing audit: '.get_class($e));}
}
$rowEdit=$edit && isset($rows['retail'],$rows['trade']);
$rims=array_unique(array_merge(array_keys($rows['trade']??[]),array_keys($rows['retail']??[])));usort($rims,static fn($a,$b)=>(float)$a<=>(float)$b);
function rim_display_history($value): string {try{$r=json_decode((string)$value,true,512,JSON_THROW_ON_ERROR);return $r===null?'New rim size':Rim::label(Rim::normalize($r));}catch(Throwable $e){return 'Unavailable';}}
function rim_method_select(string $method,string $id,string $label,string $name='method'): void { ?>
<select name="<?=tp_h($name)?>" class="form-select form-select-sm tp-method" form="<?=tp_h($id)?>" aria-label="<?=tp_h($label)?>"><option value="fixed" <?=$method==='fixed'?'selected':''?>>Fixed (£)</option><option value="percentage" <?=$method==='percentage'?'selected':''?>>Percentage (%)</option></select>
<?php }
function rim_cells(string $kind,string $rim,?array $r,bool $edit,bool $loaded): void {
    $id='rim-row-'.str_replace('.','-',$rim);$label=($kind==='trade'?'Trade':'Retail').' '.Rim::rimLabel($rim);$example=$r===null?null:($kind==='trade'?Rim::calculate(5000,$r)['sell']:Retail::calculate(5000,$r)['total']);
    if(!$loaded){echo '<td colspan="3">Unavailable</td>';return;}
    if($edit&&$r!==null){?><td><?php rim_method_select($r['method'],$id,$label.' markup method',$kind.'_method');?></td><td><input name="<?=tp_h($kind)?>_markup" type="number" min="0" max="1000" step="0.01" required class="form-control form-control-sm tp-markup-input" form="<?=tp_h($id)?>" aria-label="<?=tp_h($label)?> markup value" value="<?=tp_h(Preview::decimal($r['markup_value']))?>"></td><?php }
    else{?><td><?=$r===null?'—':tp_h($r['method']==='fixed'?'Fixed (£)':'Percentage (%)')?></td><td><?=$r===null?'Not set':tp_h(Rim::label($r))?></td><?php }
    ?><td class="num"><?=$example===null?'—':tp_h(Preview::money($example))?></td><?php
}
tp_head('LTC rim pricing','Independent retail and Trade markups');tp_messages($error,$success);
?>
<section class="staff-panel tp-panel"><h2>Pricing settings</h2><p><strong>Trade: <?=$active?'Independent rim pricing enabled':'Legacy read-only calculation (rollback mode)'?></strong> · <?=$edit?'Editing enabled':'Read-only for your account'?></p><p>Both markups are applied independently to supplier buy cost excluding VAT. LTC retail prices include VAT; Trade search prices exclude VAT. Garage retail markups remain separate in My Account.</p><p class="mb-0">Save both settings for a rim together using Save row. Only changed values are recorded in the audit history. Existing orders, original Admin and <code>tblrim</code> are unchanged. Trade basket prices are rechecked before ordering.</p></section>
<?php if($loadErrors):?><div class="alert alert-danger">Some pricing rules are unavailable. Check the SQL migration before using the affected prices.</div><?php endif;?>
<section class="staff-panel tp-panel"><h2>Rim markups</h2><p>Examples use a £50.00 supplier buy price and the currently saved settings. The Trade default applies to unmapped sizes. Retail shows Not priced for unmapped sizes unless a retail default is explicitly configured.</p><div class="staff-table-scroll" tabindex="0" aria-label="Retail and Trade rim pricing"><table style="min-width:1050px"><thead><tr><th rowspan="2">Rim size</th><th colspan="3" style="background:#dceafb">LTC retail</th><th colspan="3" style="background:#e9eef4">Trade</th><?php if($rowEdit):?><th rowspan="2">Action</th><?php endif;?></tr><tr><?php foreach(['retail','trade'] as $kind):?><th>Method</th><th>Markup</th><th class="num">£50 example <?=$kind==='retail'?'inc VAT':'ex VAT'?></th><?php endforeach;?></tr></thead><tbody>
<?php foreach($rims as $rim):$id='rim-row-'.str_replace('.','-',$rim);?><tr><th scope="row"><?=tp_h(Rim::rimLabel($rim))?></th><?php rim_cells('retail',$rim,$rows['retail'][$rim]??null,$rowEdit,isset($rows['retail']));rim_cells('trade',$rim,$rows['trade'][$rim]??null,$rowEdit,isset($rows['trade']));?><?php if($rowEdit):?><td><form id="<?=tp_h($id)?>" method="post" action="staff-pricing.php"><?php tp_csrf();?><input type="hidden" name="kind" value="row"><input type="hidden" name="rim_size" value="<?=tp_h($rim)?>"><input type="hidden" name="retail_revision" value="<?=tp_h($rows['retail'][$rim]['revision']??0)?>"><input type="hidden" name="trade_revision" value="<?=tp_h($rows['trade'][$rim]['revision']??0)?>"><button type="submit" class="btn btn-primary btn-sm text-nowrap" aria-label="Save <?=tp_h(Rim::rimLabel($rim))?> pricing row">Save row</button></form></td><?php endif;?></tr><?php endforeach;?></tbody></table></div></section>
<?php if($rowEdit):?><section class="staff-panel tp-panel"><h2>Add a rim setting</h2><p>Enter 0 only to create an explicit retail default. Existing rules must be edited in their rows.</p><form method="post" action="staff-pricing.php" id="new-rim"><?php tp_csrf();?><input type="hidden" name="revision" value="0"><div class="row g-2 align-items-end"><div class="col-md-2"><label class="form-label" for="new-kind">Pricing type</label><select id="new-kind" name="kind" class="form-select"><?php foreach(['retail'=>'LTC retail','trade'=>'Trade'] as $kind=>$label):if(isset($rows[$kind])):?><option value="<?=tp_h($kind)?>"><?=tp_h($label)?></option><?php endif;endforeach;?></select></div><div class="col-md-2"><label class="form-label" for="new-size">Rim size</label><input id="new-size" class="form-control" type="number" name="rim_size" min="0" max="99" step="0.01" required></div><div class="col-md-3"><label class="form-label">Markup method</label><?php rim_method_select('fixed','new-rim','New markup method');?></div><div class="col-md-3"><label class="form-label" for="new-markup">Markup value</label><input id="new-markup" class="form-control" type="number" name="markup" min="0" max="1000" step="0.01" required></div><div class="col-md-2"><button type="submit" class="btn btn-primary">Add setting</button></div></div></form></section><?php endif;?>
<?php foreach(['retail'=>'LTC retail','trade'=>'Trade'] as $kind=>$label):?><section class="staff-panel tp-panel"><h2><?=tp_h($label)?> – recent markup changes</h2><?php if($history[$kind]===null):?><p>Audit history unavailable.</p><?php elseif(!$history[$kind]):?><p>No changes recorded yet.</p><?php else:?><div class="staff-table-scroll"><table><thead><tr><th>Date</th><th>Rim</th><th>By</th><th>Previous</th><th>New</th></tr></thead><tbody><?php foreach($history[$kind] as $h):?><tr><td><?=tp_h($h['created_at'])?></td><td><?=tp_h(Rim::rimLabel(Rim::rim($h['rim_size'])))?></td><td><?=tp_h($h['actor_name']??$h['actor_user_id'])?></td><td><?=tp_h(rim_display_history($h['previous_values']))?></td><td><?=tp_h(rim_display_history($h['new_values']))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section><?php endforeach;?><section class="staff-panel"><a class="btn btn-outline-secondary" href="staff-pricing-legacy.php">Legacy rim reference (read-only)</a></section><?php tp_end();
