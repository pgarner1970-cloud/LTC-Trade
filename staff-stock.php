<?php
require_once __DIR__.'/functions/portal_auth.php';
require_once __DIR__.'/app/Services/TyreSearchService.php';
use App\Services\TyreSearchService;
require_once __DIR__.'/app/Services/CustomerPricing.php';
use App\Services\CustomerPricing;
$actor=portal_require_permission('staff_search');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (!in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','POST'],true)) {http_response_code(405);exit('Method not allowed.');}
function ss_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function ss_field(string $key,int $max=120): string {
    $v=$_POST[$key]??'';
    if(!is_string($v)||strlen($v)>$max) throw new InvalidArgumentException('Invalid search input.');
    return trim($v);
}
function ss_money($v): string {return '£'.number_format((float)$v,2);}
function ss_options(array $options,string $selected): void {
    foreach($options as $value=>$label) echo '<option value="'.ss_h($value).'"'.((string)$value===$selected?' selected':'').'>'.ss_h($label).'</option>';
}
$customerView=(($_POST['switch_view']??$_POST['view']??$_GET['view']??'staff')==='customer');$rimMarkup=null;
$sizeText='';$filters=['brand'=>'','supplier'=>'','speed'=>'','fuel'=>'','wet'=>''];$groups=[];$error='';$searched=false;$supplierOptions=[''=>'All active suppliers'];$brandOptions=[''=>'All brands'];$speedOptions=[''=>'All ratings'];$listsError=false;
try {
    $pdo=\App\Db\Db::pdo();
    if(!$customerView)foreach($pdo->query('SELECT DISTINCT Supplier FROM tbltyredataupdates WHERE Active=1 ORDER BY Supplier')->fetchAll(PDO::FETCH_COLUMN) as $v) {if(trim((string)$v)!=='')$supplierOptions[trim((string)$v)]=trim((string)$v);}
    foreach($pdo->query("SELECT DISTINCT Manufacturer FROM tbltyredata WHERE Manufacturer IS NOT NULL AND Manufacturer<>'' ORDER BY Manufacturer")->fetchAll(PDO::FETCH_COLUMN) as $v) {if(trim((string)$v)!=='')$brandOptions[trim((string)$v)]=trim((string)$v);}
    foreach($pdo->query('SELECT DISTINCT speedDesc FROM tblspeed ORDER BY speedDesc')->fetchAll(PDO::FETCH_COLUMN) as $v) {if(trim((string)$v)!=='')$speedOptions[trim((string)$v)]=trim((string)$v);}
} catch(Throwable $e) {$listsError=true;error_log('LTC staff search filters: '.get_class($e));}
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    if(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf'])) {http_response_code(403);exit('Refresh the page and try again.');}
    try {
        $sizeText=ss_field('size',32);
        foreach($filters as $k=>$v) $filters[$k]=ss_field($k);
        if($customerView)$filters['supplier']='';
        if($sizeText==='' && isset($_POST['switch_view'])) { /* mode switch without a search */ } else {
        $size=TyreSearchService::parseSize($sizeText);
        $rimMarkup=CustomerPricing::staffMarkup($pdo,$size['r']);
        $groups=TyreSearchService::staffOffers($pdo,$size,$filters);$searched=true;}
    } catch(InvalidArgumentException $e) {$error=$e->getMessage();http_response_code(400);}
      catch(Throwable $e) {$error='Unable to load tyre results. Try narrowing the search or contact the administrator.';http_response_code(503);error_log('LTC staff search: '.get_class($e));}
}
// Preserve selected values even if a list changes between requests.
foreach(['brand'=>&$brandOptions,'supplier'=>&$supplierOptions,'speed'=>&$speedOptions] as $k=>&$opts) {if($filters[$k]!==''&&!array_key_exists($filters[$k],$opts))$opts[$filters[$k]]=$filters[$k];}unset($opts);
$grades=[''=>'All','A'=>'A only','AB'=>'A–B','ABC'=>'A–C','ABCD'=>'A–D','ABCDE'=>'A–E','ABCDEF'=>'A–F','ABCDEFG'=>'A–G'];
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – Staff tyre search</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><style>.ss-form{margin-bottom:18px}.ss-results table{min-width:900px}.ss-results th,.ss-results td{padding:7px 8px}.ss-alt summary{cursor:pointer;color:#0965d9;white-space:nowrap}.ss-alt ul{padding-left:1.2rem;margin:.5rem 0}.ss-alt li{margin-bottom:.2rem}.ss-buy{font-weight:700;white-space:nowrap}.ss-results .num{white-space:nowrap}</style></head><body class="staff-body">
<?php if(!$customerView) include __DIR__.'/functions/menu.php'; ?>
<main class="staff-main"><header class="staff-heading"><div><p class="staff-eyebrow"><?= $customerView?'LTC TYRES':'LTC STAFF PORTAL' ?></p><h1>Tyre Search<?= $customerView?' – Customer View':'' ?></h1><p><?= $customerView?'Customer prices include VAT.':'Internal supplier stock and purchasing prices · Cheapest available offer per EAN' ?></p></div><a class="btn btn-outline-primary" href="staff-stock.php<?= $customerView?'?view=customer':'' ?>">Clear search</a></header>
<section class="staff-panel ss-form"><form action="staff-stock.php" method="post"><input type="hidden" name="view" value="<?= $customerView?'customer':'staff' ?>"><input type="hidden" name="csrf" value="<?=ss_h(portal_login_csrf())?>"><div class="row g-3 align-items-end">
<div class="col-12 col-md-3"><label for="size" class="form-label">Tyre size</label><input type="text" name="size" id="size" class="form-control" maxlength="32" placeholder="2055516 or 205/55R16" value="<?=ss_h($sizeText)?>" required autofocus></div>
<div class="col-6 col-md-3"><label for="brand" class="form-label">Brand</label><select name="brand" id="brand" class="form-select"><?php ss_options($brandOptions,$filters['brand']);?></select></div>
<?php if(!$customerView):?><div class="col-6 col-md-3"><label for="supplier" class="form-label">Supplier</label><select name="supplier" id="supplier" class="form-select"><?php ss_options($supplierOptions,$filters['supplier']);?></select></div><?php endif;?>
<div class="col-6 col-md-3"><label for="speed" class="form-label">Speed rating</label><select name="speed" id="speed" class="form-select"><?php ss_options($speedOptions,$filters['speed']);?></select></div>
<div class="col-6 col-md-3"><label for="fuel" class="form-label">Fuel efficiency</label><select name="fuel" id="fuel" class="form-select"><?php ss_options($grades,$filters['fuel']);?></select></div>
<div class="col-6 col-md-3"><label for="wet" class="form-label">Wet grip</label><select name="wet" id="wet" class="form-select"><?php ss_options($grades,$filters['wet']);?></select></div>
<div class="col-12 col-md-3"><button type="submit" class="btn btn-primary w-100">Search tyres</button></div><div class="col-12 col-md-3"><button class="btn btn-outline-primary w-100" type="submit" name="switch_view" value="<?= $customerView?'staff':'customer' ?>" formnovalidate><?= $customerView?'Return to Staff View':'Customer View' ?></button></div></div></form>
<?php if($listsError):?><p class="staff-error mt-3 mb-0">Some filter lists could not be loaded. You can still try a size-only search.</p><?php endif; ?>
</section>
<?php if($error):?><div class="alert alert-danger" role="alert"><?=ss_h($error)?></div><?php endif;?>
<?php if($searched):?><section class="staff-panel ss-results"><h2><?=count($groups)?> matching <?=count($groups)===1?'tyre':'tyres'?></h2><p><?= $customerView?'Retail prices include VAT. *Stock as reported by the latest supplier feed; confirm delivery before quoting.':'Buy prices exclude VAT; retail prices include VAT. Stock quantities are not displayed. Active feeds include those not enabled for Trade. *Stock as reported by the latest feed; confirm delivery before quoting.' ?></p>
<?php if(!$groups):?><p>No available tyres found. Try a different size or remove filters.</p><?php else:?><div class="staff-table-scroll" tabindex="0" aria-label="Tyre search results"><table><thead><tr><th>EAN</th><th>Brand</th><th>Description</th><th>Class</th><th>Speed</th><?php if(!$customerView):?><th>Supplier</th><?php endif;?><th>Fuel</th><th>Wet</th><th>Noise</th><?php if(!$customerView):?><th class="num">Buy ex VAT</th><?php endif;?><th class="num">Retail inc VAT</th><?php if(!$customerView):?><th>Other suppliers</th><?php endif;?></tr></thead><tbody>
<?php foreach($groups as $g):$r=$g['best'];?><tr><td><?=ss_h($r['EAN']?:'—')?></td><th scope="row"><?=ss_h($r['Manufacturer'])?></th><td><?=ss_h($r['TyreDesc'])?></td><td><?=ss_h($r['LTCClass'])?></td><td><?=ss_h($r['Speed'])?></td><?php if(!$customerView):?><td><?=ss_h($r['Supplier'])?></td><?php endif;?><td><?=ss_h($r['RollingRes'])?></td><td><?=ss_h($r['WetGrip'])?></td><td><?=ss_h($r['NoisePerf'])?></td><?php if(!$customerView):?><td class="num ss-buy"><?=ss_h(ss_money($r['UnitBuyPrice']))?></td><?php endif;?><?php $retail=CustomerPricing::staffQuote($r['UnitBuyPrice'],$rimMarkup);?><td class="num ss-buy"><?= $retail===null?'Not priced':ss_h('£'.$retail) ?></td><td>In stock*</td><?php if(!$customerView):?><td><?php if($g['alternatives']):?><details class="ss-alt"><summary>+<?=count($g['alternatives'])?> other</summary><ul><?php foreach($g['alternatives'] as $a):?><li><?=ss_h($a['Supplier'])?> · <?=ss_h(ss_money($a['UnitBuyPrice']))?> buy · <?php $ar=CustomerPricing::staffQuote($a['UnitBuyPrice'],$rimMarkup);?><?= $ar===null?'Not priced':ss_h('£'.$ar) ?> retail inc VAT</li><?php endforeach;?></ul></details><?php else:?>—<?php endif;?></td><?php endif;?></tr><?php endforeach;?>
</tbody></table></div><?php endif;?></section><?php endif;?>
<?php if(!$customerView):?><section class="staff-panel staff-transition"><h2>Retail selling prices</h2><p>Retail = (supplier buy + existing retail rim markup) × 1.20. Verified against legacy 16-inch examples; compare other sizes before using for live quotations. Missing or ambiguous rim markups show Not priced.</p></section><?php endif;?></main></body></html>
