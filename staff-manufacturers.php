<?php
require_once __DIR__.'/functions/portal_auth.php';
require_once __DIR__.'/app/Services/ManufacturerMaintenance.php';
use App\Services\ManufacturerMaintenance as MM;
$actor=portal_require_permission('manufacturers_manage');
header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
function mf_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function mf_arg($value,int $limit=200): string {return is_string($value)&&strlen($value)<=$limit?$value:'';}
$method=$_SERVER['REQUEST_METHOD']??'GET';
if(!in_array($method,['GET','POST'],true)){http_response_code(405);exit('Method not allowed.');}
$filters=['q'=>mf_arg($_GET['q']??'',200),'letter'=>mf_arg($_GET['letter']??'',1),'filter'=>mf_arg($_GET['filter']??'',30),'page'=>mf_arg($_GET['page']??'',6)];
if(!preg_match('/\A[A-Z#]?\z/D',$filters['letter']))$filters['letter']='';
if(!in_array($filters['filter'],['','Budget','Mid-range','Premium','unknown','duplicates','missing','conflict','placeholder','unused'],true))$filters['filter']='';
if(!preg_match('/\A\d{0,6}\z/D',$filters['page']))$filters['page']='';
$return='staff-manufacturers.php?'.http_build_query(array_filter($filters,static function($v){return $v!=='';}));
$pdo=\App\Db\Db::pdo();$error='';$flash='';$groups=[];$history=[];$ready=false;$loaded=false;
try{$ready=MM::ready($pdo);}catch(Throwable $e){error_log('LTC manufacturer audit readiness: '.get_class($e));}
if($method==='POST'){
    if(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf'])){http_response_code(403);exit('Refresh the page and try again.');}
    try{
        if(!$ready)throw new InvalidArgumentException('Manufacturer editing is unavailable until the transactional audit setup is complete.');
        $key=mf_arg($_POST['brand_key']??'');$revision=mf_arg($_POST['revision']??'',64);$tier=mf_arg($_POST['tier']??'',20);
        $saved=MM::save($pdo,$actor,$key,$revision,$tier);
        $_SESSION['manufacturer_flash']=$saved?'Manufacturer tier saved and verified.':'No changes to save.';
        header('Location: '.$return,true,303);exit;
    }catch(InvalidArgumentException $e){$error=$e->getMessage();http_response_code(400);}
    catch(Throwable $e){$error='Save could not be confirmed. Review the current saved values before retrying.';http_response_code(503);error_log('LTC manufacturer save: '.get_class($e));}
}else{$flash=(string)($_SESSION['manufacturer_flash']??'');unset($_SESSION['manufacturer_flash']);}
try{$groups=MM::groups(MM::mappings($pdo),MM::stock($pdo));$loaded=true;}
catch(Throwable $e){$error='Manufacturer data could not be loaded.';http_response_code(503);error_log('LTC manufacturer load: '.get_class($e));}
if($ready)try{$history=$pdo->query('SELECT brand_key,actor_name,previous_values,new_values,created_at FROM tblportalmanufactureraudit ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){$ready=false;error_log('LTC manufacturer history: '.get_class($e));}
$stats=['brands'=>0,'unknown'=>0,'duplicates'=>0,'missing'=>0];
foreach($groups as $g){if($g['placeholder'])continue;$stats['brands']++;if($g['tier']===null)$stats['unknown']++;if($g['duplicate'])$stats['duplicates']++;if($g['missing'])$stats['missing']++;}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – Manufacturers</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><link rel="stylesheet" href="css/staff-manufacturers.css?v=20261209-1"></head>
<body class="staff-body"><?php include __DIR__.'/functions/menu.php';?><main class="staff-main">
<header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Manufacturers</h1><p>Find brands, maintain tiers and review alternative names.</p></div><a class="btn btn-outline-primary" href="staff-manufacturers.php">Reload data</a></header>
<?php if($error!==''):?><div class="alert alert-danger" role="alert"><?=mf_h($error)?></div><?php endif;?>
<?php if($flash!==''):?><div class="alert alert-success" role="status"><?=mf_h($flash)?></div><?php endif;?>
<?php if(!$ready):?><div class="alert alert-warning">Read-only: check the audit migration and confirm both manufacturer and audit tables use InnoDB. No edits are allowed until these checks pass.</div><?php endif;?>
<?php if($loaded):?>
<div class="mf-metrics" aria-label="Manufacturer overview">
<?php foreach(['brands'=>'Manufacturer groups','unknown'=>'Unknown or conflicting tier','duplicates'=>'Duplicate / related names','missing'=>'Missing mappings'] as $k=>$label):?>
<button class="mf-metric" type="button" data-shortcut="<?=mf_h(['brands'=>'','unknown'=>'unknown','duplicates'=>'duplicates','missing'=>'missing'][$k])?>"><span><?=mf_h($label)?></span><strong><?=number_format($stats[$k])?></strong></button><?php endforeach;?>
</div>
<section class="staff-panel mf-panel" data-mf-list>
<div class="mf-controls"><div class="mf-search"><label for="mf-search">Search manufacturers</label><input class="form-control" type="search" id="mf-search" placeholder="e.g. M, Maxxis, Road-X" maxlength="150" value="<?=mf_h($filters['q'])?>" autocomplete="off"><small>One letter starts with; longer words match anywhere, including aliases.</small></div><div><label for="mf-filter">Show</label><select class="form-select" id="mf-filter"><?php foreach([''=>'All manufacturers','Budget'=>'Budget','Mid-range'=>'Mid-Range','Premium'=>'Premium','unknown'=>'Unknown or conflicting tier','duplicates'=>'Duplicate / related names','missing'=>'Missing mappings','conflict'=>'Conflicting tiers','placeholder'=>'Placeholders / invalid names','unused'=>'No catalogue products'] as $v=>$label):?><option value="<?=mf_h($v)?>" <?=$filters['filter']===$v?'selected':''?>><?=mf_h($label)?></option><?php endforeach;?></select></div><button class="btn btn-outline-secondary" type="button" id="mf-reset">Reset filters</button></div>
<div class="mf-alphabet" aria-label="Filter by first letter" data-letter="<?=mf_h($filters['letter'])?>"><?php foreach(array_merge([''],range('A','Z'),['#']) as $letter):?><button class="btn btn-sm btn-outline-secondary" type="button" data-letter="<?=mf_h($letter)?>" aria-pressed="<?=$filters['letter']===$letter?'true':'false'?>"><?=mf_h($letter===''?'All':$letter)?></button><?php endforeach;?></div>
<p id="mf-count" aria-live="polite"><?=count($groups)?> manufacturer groups</p>
<p>Product counts are supplier catalogue records, not individual tyres or unique EANs. Known aliases are grouped; other similar names are suggestions only. Saving affects the displayed group and the shared manufacturer tier table, including legacy lookups. No stock records are renamed or deleted.</p>
<noscript><p>Enable JavaScript for instant search and paging. The complete list remains available below.</p></noscript>
<div class="staff-table-scroll"><table class="mf-table"><thead><tr><th scope="col">Manufacturer / aliases</th><th scope="col">Products<br><small>In stock / all</small></th><th scope="col">Current tier / status</th><th scope="col">Change tier</th></tr></thead><tbody>
<?php foreach($groups as $g):$key=$g['key'];$label=$g['label']!==''?$g['label']:'(Blank manufacturer)';$names=$g['names'];$displayNames=array_map(static function($v){return $v===''?'(blank)':$v;},$names);$related=array_map(static function($k)use($groups){return $groups[$k]['label']??$k;},$g['related']);$status=($g['tier']??'Unknown');$flags=[];if($g['tier']===null)$flags[]='unknown';if($g['duplicate'])$flags[]='duplicates';if($g['missing'])$flags[]='missing';if($g['conflict'])$flags[]='conflict';if($g['placeholder'])$flags[]='placeholder';if($g['products']===0)$flags[]='unused';?>
<tr data-mf-row data-names="<?=mf_h(json_encode(array_merge([$label],$displayNames),JSON_INVALID_UTF8_SUBSTITUTE))?>" data-tier="<?=mf_h($status)?>" data-flags="<?=mf_h(implode(' ',$flags))?>">
<th scope="row"><strong><?=mf_h($label)?></strong><?php if(count($names)>1||$names[0]!==$g['label']):?><div class="mf-aliases"><?=mf_h(implode(' · ',$displayNames))?></div><?php endif;?><?php if($related):?><div class="mf-related">Possible related: <?php foreach($related as $i=>$name):?><?=$i?', ':''?><a href="staff-manufacturers.php?q=<?=rawurlencode($name)?>"><?=mf_h($name)?></a><?php endforeach;?></div><?php endif;?>
<?php if($g['duplicate']||$g['conflict']||$g['missing']):?><details><summary>Mapping details</summary><?php foreach($g['mappings'] as $m):?><div class="mf-aliases"><?=mf_h($m['name']??'(NULL)')?> → <?=mf_h($m['banding']??'(NULL)')?></div><?php endforeach;?><?php foreach($g['missing'] as $name):?><div class="mf-aliases"><?=mf_h($name===''?'(blank)':$name)?> → not mapped</div><?php endforeach;?></details><?php endif;?></th>
<td data-label="Products"><strong><?=number_format($g['available'])?></strong> / <?=number_format($g['products'])?></td>
<td data-label="Current tier"><span class="mf-tier" data-band="<?=mf_h($status)?>"><?=mf_h($g['conflict']?'Conflicting':($status==='Mid-range'?'Mid-Range':$status))?></span><?php if($g['missing']):?><small class="mf-status"><?=count($g['missing'])?> unmapped name(s)</small><?php endif;?><?php if($g['placeholder']):?><small class="mf-status">Placeholder – review source feed</small><?php endif;?></td>
<td data-label="Change tier"><?php if($g['placeholder']):?><span class="text-secondary">Not editable</span><?php else:?><form class="mf-row-form" method="post" action="<?=mf_h($return)?>"><input type="hidden" name="csrf" value="<?=mf_h(portal_login_csrf())?>"><input type="hidden" name="brand_key" value="<?=mf_h($key)?>"><input type="hidden" name="revision" value="<?=mf_h($g['revision'])?>"><select class="form-select form-select-sm" name="tier" aria-label="Tier for <?=mf_h($label)?>" required <?=$ready?'':'disabled'?>><?php if($g['tier']===null):?><option value="" selected disabled>Select tier</option><?php endif;?><?php foreach(MM::TIERS as $tier):?><option value="<?=mf_h($tier)?>" <?=$g['tier']===$tier?'selected':''?>><?=mf_h($tier==='Mid-range'?'Mid-Range':$tier)?></option><?php endforeach;?></select><button class="btn btn-primary btn-sm" type="submit" <?=$ready?'':'disabled'?>><?=$g['duplicate']&&count($names)>1?'Save group':'Save'?></button></form><?php endif;?></td>
</tr><?php endforeach;?>
</tbody></table></div><p id="mf-empty" class="mf-empty" hidden>No manufacturers match your search.</p>
<div class="mf-pagination" id="mf-pagination" hidden><button class="btn btn-sm btn-outline-secondary" type="button" id="mf-prev">Previous</button><span id="mf-page"></span><button class="btn btn-sm btn-outline-secondary" type="button" id="mf-next">Next</button></div>
</section><?php endif;?>
<section class="staff-panel mf-history"><h2>Recent changes</h2><p>Last 30 verified saves through this screen. Earlier manual database changes are not included.</p><?php if(!$history):?><p>No audit entries available.</p><?php else:foreach($history as $h):?><details><summary><?=mf_h($h['created_at'])?> · <?=mf_h($h['brand_key'])?> · <?=mf_h($h['actor_name'])?></summary><div class="mf-history-values"><div><strong>Previous</strong><pre><?=mf_h(json_encode(json_decode($h['previous_values'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre></div><div><strong>Saved</strong><pre><?=mf_h(json_encode(json_decode($h['new_values'],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre></div></div></details><?php endforeach;endif;?></section>
</main><script src="js/staff-manufacturers.js?v=20261209-1" defer></script></body></html>
