<?php
require_once __DIR__.'/portal_auth.php';
require_once __DIR__.'/../app/Services/PricingService.php';
require_once __DIR__.'/../app/Services/RimTradePricingAdmin.php';
function tp_h($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function tp_field(string $name): string {if(!is_string($_POST[$name]??null)||strlen($_POST[$name])>64)throw new InvalidArgumentException('Invalid form input.');return $_POST[$name];}
function tp_guard(): array {
    $actor=portal_require_permission('pricing_view');
    header('Cache-Control: no-store, private');header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
    $method=$_SERVER['REQUEST_METHOD']??'GET';if(!in_array($method,['GET','POST'],true)){http_response_code(405);exit('Method not allowed.');}
    if($method==='POST'&&(!is_string($_POST['csrf']??null)||!hash_equals(portal_login_csrf(),$_POST['csrf']))){http_response_code(403);exit('Refresh the page and try again.');}
    return $actor;
}
function tp_csrf(): void {echo '<input type="hidden" name="csrf" value="'.tp_h(portal_login_csrf()).'">';}
function tp_head(string $title,string $sub): void { ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC – <?=tp_h($title)?></title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"><style>.tp-panel{margin-bottom:16px}.tp-actions{display:flex;gap:.5rem;flex-wrap:wrap}.tp-markup-input{min-width:95px}.tp-method{min-width:130px}</style></head><body class="staff-body"><?php include __DIR__.'/menu.php';?><main class="staff-main"><header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1><?=tp_h($title)?></h1><p><?=tp_h($sub)?></p></div><a class="btn btn-outline-primary" href="staff-pricing.php">Refresh</a></header>
<?php }
function tp_end(): void {echo '</main></body></html>';}
function tp_messages(string $error,string $success=''): void {if($error)echo '<div class="alert alert-danger" role="alert">'.tp_h($error).'</div>';if($success)echo '<div class="alert alert-success" role="status">'.tp_h($success).'</div>';}
