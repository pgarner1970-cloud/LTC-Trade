<?php
require_once __DIR__.'/functions/trade_pricing_staff.php';
use App\Services\PricingService as Pricing;
use App\Services\RimTradePricing as Rim;
use App\Services\RimTradePricingAdmin as Admin;
use App\Services\PricingPreview as Preview;
$actor=tp_guard();$pdo=\App\Db\Db::pdo();$edit=Admin::mayEdit($actor);$active=Pricing::rulesEnabled();$error='';$success='';$rows=[];$history=[];$loaded=false;
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if(!$edit){http_response_code(403);exit('Pricing editing is not authorised.');}
    try {
        $rim=Rim::rim(tp_field('rim_size'));
        $revision=Rim::integer(tp_field('revision'),0,2147483646,'revision');
        if($revision===0 && $rim==='0.00') throw new InvalidArgumentException('The default markup already exists. Edit its row.');
        $changed=Admin::save($pdo,$actor,$rim,$revision,tp_field('method'),tp_field('markup'));
        $_SESSION['rim_pricing_flash']=$changed?'Markup saved and verified.':'No changes to save.';
        header('Location: staff-pricing.php',true,303);exit;
    } catch(InvalidArgumentException $e){$error=$e->getMessage();http_response_code(400);}
      catch(Throwable $e){$error='Could not save the markup. No successful change has been confirmed. Refresh before trying again.';http_response_code(503);error_log('LTC rim pricing save: '.get_class($e));}
} else {
    $success=(string)($_SESSION['rim_pricing_flash']??'');unset($_SESSION['rim_pricing_flash']);
}
try{$rows=Rim::load($pdo);$loaded=true;}catch(Throwable $e){$error='Rim pricing is unavailable. Check that the new migration was completed.';http_response_code(503);error_log('LTC rim pricing load: '.get_class($e));}
$historyError=false;
if($loaded){try{$history=Admin::history($pdo);}catch(Throwable $e){$historyError=true;error_log('LTC rim pricing audit: '.get_class($e));}}
function rim_display_history($value): string {
    try{$r=json_decode((string)$value,true,512,JSON_THROW_ON_ERROR);return $r===null?'New rim size':Rim::label(Rim::normalize($r));}catch(Throwable $e){return 'Unavailable';}
}
function rim_method_select(string $method,string $id): void { ?>
<select name="method" class="form-select form-select-sm tp-method" form="<?=tp_h($id)?>" aria-label="Markup method"><option value="fixed" <?=$method==='fixed'?'selected':''?>>Fixed (£)</option><option value="percentage" <?=$method==='percentage'?'selected':''?>>Percentage (%)</option></select>
<?php }
tp_head('Trade rim markups','One markup per rim size · All prices exclude VAT');tp_messages($error,$success);
?>
<section class="staff-panel tp-panel"><h2>Trade pricing</h2><p><strong><?=$active?'Independent rim pricing enabled':'Legacy read-only calculation (rollback mode)'?></strong> · <?=$edit?'Editing enabled':'Read-only for your account'?></p><p>Choose a fixed amount in pounds or a percentage of supplier buy cost. Save each rim individually. The fallback applies to sizes without their own entry. Brand, tier and account uplifts are not applied.</p><p class="mb-0">Changes affect Trade only. The original Admin and <code>tblrim</code> are unchanged. Existing basket prices are checked again before ordering.</p></section>
<?php if($loaded):?>
<section class="staff-panel tp-panel"><h2>Rim markups</h2><p>The example column uses a £50.00 buy price and shows the currently saved selling price, excluding VAT.</p><div class="staff-table-scroll"><table style="min-width:660px"><thead><tr><th>Rim size</th><th>Method</th><th>Markup value</th><th class="num">Saved £50 example</th><?php if($edit):?><th>Action</th><?php endif;?></tr></thead><tbody>
<?php foreach($rows as $r):$rim=$r['rim_size'];$id='rim-'.str_replace('.','-',$rim);$example=Rim::calculate(5000,$r);?>
<tr><th scope="row"><?=tp_h(Rim::rimLabel($rim))?></th>
<?php if($edit):?><td><?php rim_method_select($r['method'],$id);?></td><td><input name="markup" type="number" min="0" max="1000" step="0.01" required class="form-control form-control-sm tp-markup-input" form="<?=tp_h($id)?>" aria-label="Markup value for <?=tp_h(Rim::rimLabel($rim))?>" value="<?=tp_h(Preview::decimal($r['markup_value']))?>"></td><?php else:?><td><?=tp_h($r['method']==='fixed'?'Fixed (£)':'Percentage (%)')?></td><td><?=tp_h(Rim::label($r))?></td><?php endif;?>
<td class="num"><?=tp_h(Preview::money($example['sell']))?></td><?php if($edit):?><td><form id="<?=tp_h($id)?>" method="post" action="staff-pricing.php"><?php tp_csrf();?><input type="hidden" name="rim_size" value="<?=tp_h($rim)?>"><input type="hidden" name="revision" value="<?=tp_h($r['revision'])?>"><button type="submit" class="btn btn-primary btn-sm">Save</button></form></td><?php endif;?></tr>
<?php endforeach;?></tbody></table></div></section>
<?php if($edit):?><section class="staff-panel tp-panel"><h2>Add a rim size</h2><form method="post" action="staff-pricing.php" id="new-rim"><?php tp_csrf();?><input type="hidden" name="revision" value="0"><div class="row g-2 align-items-end"><div class="col-md-3"><label class="form-label" for="new-size">Rim size (inches)</label><input id="new-size" class="form-control" type="number" name="rim_size" min="1" max="99" step="0.01" required></div><div class="col-md-4"><label class="form-label">Markup method</label><?php rim_method_select('fixed','new-rim');?></div><div class="col-md-3"><label class="form-label" for="new-markup">Markup value</label><input id="new-markup" class="form-control" type="number" name="markup" min="0" max="1000" step="0.01" value="2.00" required></div><div class="col-md-2"><button type="submit" class="btn btn-primary">Add size</button></div></div></form></section><?php endif;?>
<section class="staff-panel tp-panel"><h2>Recent markup changes</h2><?php if($historyError):?><p>Audit history unavailable.</p><?php elseif(!$history):?><p>No changes recorded yet.</p><?php else:?><div class="staff-table-scroll"><table><thead><tr><th>Date</th><th>Rim</th><th>By</th><th>Previous</th><th>New</th></tr></thead><tbody><?php foreach($history as $h):?><tr><td><?=tp_h($h['created_at'])?></td><td><?=tp_h(Rim::rimLabel(Rim::rim($h['rim_size'])))?></td><td><?=tp_h($h['actor_name']??$h['actor_user_id'])?></td><td><?=tp_h(rim_display_history($h['previous_values']))?></td><td><?=tp_h(rim_display_history($h['new_values']))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section>
<?php endif;?><section class="staff-panel"><a class="btn btn-outline-secondary" href="staff-pricing-legacy.php">Legacy rim reference (read-only)</a></section><?php tp_end();
