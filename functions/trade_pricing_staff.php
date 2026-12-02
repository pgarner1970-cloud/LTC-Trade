<?php
require_once __DIR__.'/portal_auth.php';
require_once __DIR__.'/account_security.php';
require_once __DIR__.'/../app/Services/PricingService.php';
require_once __DIR__.'/../app/Services/TradePricingAdmin.php';
use App\Services\TradePricingRules as Rules;
use App\Services\TradePricingAdmin as Admin;
use App\Services\PricingPreview as Preview;
function tp_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function tp_field(string $name): string {if(!is_string($_POST[$name]??null)||strlen($_POST[$name])>1024)throw new InvalidArgumentException('Invalid form input.');return $_POST[$name];}
function tp_guard(): array {
    $actor=portal_require_permission('pricing_view');
    header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
    $method=$_SERVER['REQUEST_METHOD']??'GET';if(!in_array($method,['GET','POST'],true)){http_response_code(405);exit('Method not allowed.');}
    if($method==='POST'&&(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf']))){http_response_code(403);exit('Refresh the page and try again.');}
    return $actor;
}
function tp_id(string $field='id',bool $allowZero=false): int {return Rules::integer($_GET[$field]??($allowZero?'0':null),$allowZero?0:1,2147483647,'record reference');}
function tp_csrf(): void {echo '<input type="hidden" name="csrf" value="'.tp_h(portal_login_csrf()).'">';}
function tp_conditions(array $r): string {
    $parts=[];foreach(['rim_size'=>'Rim','brand_key'=>'Brand','tier_key'=>'Tier','account_level'=>'Level','account_id'=>'Account ID','stock_source'=>'Source'] as $k=>$label)if(isset($r[$k])&&$r[$k]!=='')$parts[]=$label.': '.$r[$k];
    return $parts?implode(' · ',$parts):'All tyres / fallback';
}
function tp_summary(array $r): string {
    $parts=[];if($r['method']!=='percentage')$parts[]=Preview::money((int)$r['fixed_pence']);if($r['method']!=='fixed')$parts[]=Preview::decimal((int)$r['percent_bps']).'%';
    return implode(' + ',$parts).((int)$r['minimum_pence']?' · min '.Preview::money((int)$r['minimum_pence']):'');
}
function tp_head(string $title,string $sub): void { ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – <?=tp_h($title)?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><style>.tp-actions{display:flex;gap:.5rem;flex-wrap:wrap}.tp-rule-json{white-space:pre-wrap;word-break:break-word;font-size:.75rem;max-width:320px;max-height:220px;overflow:auto}.tp-help{font-size:.83rem;color:#536579}.tp-panel{margin-bottom:16px}</style></head><body class="staff-body"><?php include __DIR__.'/menu.php';?><main class="staff-main"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1><?=tp_h($title)?></h1><p><?=tp_h($sub)?></p></div><a class="btn btn-outline-primary" href="staff-pricing.php">Pricing home</a></header>
<?php }
function tp_end(): void {echo '</main></body></html>';}
function tp_messages(string $error,string $success=''): void {if($error)echo '<div class="alert alert-danger" role="alert">'.tp_h($error).'</div>';if($success)echo '<div class="alert alert-success" role="status">'.tp_h($success).'</div>';}
function tp_proposal(string $kind,int $id,array $actor,int $rev,array $data,string $reason): array {
    $p=['kind'=>$kind,'id'=>$id,'actor'=>$actor['id'],'rev'=>$rev,'data'=>$data,'reason'=>$reason,'expires'=>time()+600,'nonce'=>bin2hex(random_bytes(16))];$_SESSION['trade_pricing_proposal']=$p;return $p;
}
function tp_consume(string $kind,int $id,array $actor): array {
    $p=$_SESSION['trade_pricing_proposal']??null;unset($_SESSION['trade_pricing_proposal']);
    if(!Admin::mayEdit($actor))throw new InvalidArgumentException('Trade pricing editing is disabled or not authorised.');
    if(!is_array($p)||$p['kind']!==$kind||$p['id']!==$id||$p['actor']!==$actor['id']||$p['expires']<time()||!hash_equals($p['nonce'],tp_field('nonce')))throw new InvalidArgumentException('Preview expired. Preview again.');
    if(tp_field('confirm')!=='1')throw new InvalidArgumentException('Confirm the proposed Trade-only pricing change.');
    if(!security_rate('trade_pricing_edit',$actor['username'],25,8))throw new InvalidArgumentException('Too many attempts. Try again later.');
    return $p;
}
function tp_confirm(array $p,array $actor): void {if(!Admin::mayEdit($actor)){echo '<p class="staff-muted">Saving is disabled.</p>';return;}?>
<form method="post"><?php tp_csrf();?><input type="hidden" name="action" value="save"><input type="hidden" name="nonce" value="<?=tp_h($p['nonce'])?>"><div class="mb-3"><label for="password" class="form-label">Confirm your current administrator password</label><input class="form-control" type="password" name="password" id="password" autocomplete="current-password" required></div><div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="confirm" value="1" id="confirm" required><label class="form-check-label" for="confirm">I confirm this change affects Trade pricing only. If the rules engine is enabled, new quotations use the saved rule immediately.</label></div><button type="submit" class="btn btn-primary">Save verified Trade change</button></form>
<?php }
function tp_history(PDO $pdo,string $kind,int $id): void {if(!$id)return;?><section class="staff-panel tp-panel"><h2>Audit history</h2><?php try{$history=Admin::history($pdo,$kind,$id);}catch(Throwable $e){echo '<p class="staff-error">Audit history unavailable.</p></section>';return;}if(!$history){echo '<p>No edits recorded through the Trade pricing editor.</p></section>';return;}?><div class="staff-table-scroll"><table><thead><tr><th>Date</th><th>By</th><th>Reason</th><th>Previous</th><th>Saved</th></tr></thead><tbody><?php foreach($history as $a):?><tr><td><?=tp_h($a['created_at'])?></td><td><?=tp_h($a['actor_name']??$a['actor_user_id'])?></td><td><?=tp_h($a['reason'])?></td><?php foreach(['previous_values','new_values'] as $k):?><td><details><summary>View record</summary><pre class="tp-rule-json"><?=tp_h(json_encode(json_decode($a[$k],true),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre></details></td><?php endforeach;?></tr><?php endforeach;?></tbody></table></div></section><?php }
