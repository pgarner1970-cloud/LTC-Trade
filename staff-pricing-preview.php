<?php
require_once __DIR__.'/functions/portal_auth.php';
portal_require_permission('pricing_view');
require_once __DIR__.'/app/Services/PricingPreview.php';
use App\Services\PricingPreview as Preview;
header('Cache-Control: no-store, private'); header('X-Robots-Tag: noindex, nofollow');
function h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$values=['cost'=>'50.00','fixed'=>'2.00','percentage'=>'10.00','minimum'=>'0.00','method'=>'combined']; $result=null;$error='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf'])) {http_response_code(403);exit('Refresh the page and try again.');}
    try {
        foreach($values as $k=>$v) {if(!is_string($_POST[$k]??null)||strlen($_POST[$k])>20)throw new InvalidArgumentException('Invalid preview input.');$values[$k]=trim($_POST[$k]);}
        $cost=Preview::amount($values['cost']);$fixed=Preview::amount($values['fixed']);$percent=Preview::amount($values['percentage'],100000);$min=Preview::amount($values['minimum']);
        $result=Preview::calculate($cost,$values['method'],$fixed,$percent,$min);
        $comparisons=[];foreach(['fixed','percentage','combined'] as $m)$comparisons[$m]=Preview::calculate($cost,$m,$fixed,$percent,$min);
    } catch(InvalidArgumentException $e) {$error=$e->getMessage();}
} elseif(($_SERVER['REQUEST_METHOD']??'GET')!=='GET') {http_response_code(405);exit('Method not allowed.');}
$labels=['fixed'=>'Fixed amount','percentage'=>'Percentage of buy cost','combined'=>'Fixed + percentage'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – Pricing rule preview</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"></head><body class="staff-body">
<?php include __DIR__.'/functions/menu.php';?><main class="staff-main"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Pricing rule preview</h1><p>Simulation only · no changes to live pricing</p></div><a class="btn btn-outline-primary" href="staff-pricing.php">Back to pricing</a></header>
<section class="staff-panel mb-3"><h2>Compare proposed markup methods</h2><p>All amounts exclude VAT. Percentage is applied to supplier buy cost, not selling price. Minimum markup acts as a floor, not an additional charge. These are draft calculations; no rule is saved or activated.</p>
<?php if($error):?><p class="staff-error" role="alert"><?=h($error)?></p><?php endif;?>
<form method="post"><input type="hidden" name="csrf" value="<?=h(portal_login_csrf())?>"><div class="row g-3">
<div class="col-md-6"><label class="form-label" for="cost">Example buy price (£)</label><input class="form-control" id="cost" name="cost" type="number" min="0" max="1000000" step="0.01" required value="<?=h($values['cost'])?>"></div>
<div class="col-md-6"><label class="form-label" for="method">Method to highlight</label><select class="form-select" id="method" name="method"><?php foreach($labels as $k=>$label):?><option value="<?=h($k)?>" <?=$values['method']===$k?'selected':''?>><?=h($label)?></option><?php endforeach;?></select></div>
<?php foreach(['fixed'=>'Fixed markup (£)','percentage'=>'Percentage markup (%)','minimum'=>'Minimum markup (£)'] as $k=>$label):?><div class="col-md-4"><label class="form-label" for="<?=h($k)?>"><?=h($label)?></label><input class="form-control" id="<?=h($k)?>" name="<?=h($k)?>" type="number" min="0" max="<?=$k==='percentage'?'1000':'1000000'?>" step="0.01" required value="<?=h($values[$k])?>"></div><?php endforeach;?>
</div><button class="btn btn-primary mt-3" type="submit">Calculate preview</button></form></section>
<?php if($result!==null):?><section class="staff-panel mb-3"><h2>Preview results</h2><p>Selected method: <?=h($labels[$values['method']])?> · selling price <?=h(Preview::money($result['sell']))?> excluding VAT.</p><div class="staff-table-scroll"><table><thead><tr><th>Method</th><th class="num">Markup per tyre</th><th class="num">Selling price ex VAT</th></tr></thead><tbody><?php foreach($comparisons as $k=>$r):?><tr><th scope="row"><?=h($labels[$k])?><?=$values['method']===$k?' (selected)':''?></th><td class="num"><?=h(Preview::money($r['markup']))?></td><td class="num"><?=h(Preview::money($r['sell']))?></td></tr><?php endforeach;?></tbody></table></div></section><?php endif;?>
<section class="staff-panel"><h2>Future pricing rules</h2><p class="mb-0">Rim, brand tier, individual manufacturer, account price level and quantity rules will require an agreed precedence and approved commercial values before any are applied to live prices. This page does not calculate legacy retail or garage Retail View prices.</p></section></main></body></html>
