<?php
require_once __DIR__.'/portal_auth.php';
require_once __DIR__.'/../app/Services/SmartSearch.php';
use App\Services\SmartSearch;
use App\Services\TyreSearchService;
$user=portal_current();
if(!$user)trade_json(['error'=>'Sign in again.'],401);
$staff=portal_can($user['role_code'],'staff_search');$trade=portal_can($user['role_code'],'trade');
if(!$staff&&!$trade)trade_json(['error'=>'Access denied.'],403);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')trade_json(['error'=>'Method not allowed.'],405);
$csrf=$_SERVER['HTTP_X_SMART_CSRF']??'';
if(!is_string($csrf)||!hash_equals(portal_login_csrf(),$csrf))trade_json(['error'=>'Refresh the page and try again.'],403);
$view=$_POST['view']??'';
if(!in_array($view,['normal','customer'],true))trade_json(['error'=>'Invalid view.'],400);
$customer=$view==='customer';$action=$_POST['action']??'';
try {
    if($action==='search'&&$trade){
        // Smart Search uses anonymous price/date choices; legacy endpoint keeps its single-offer behaviour.
        $smartSearchRequest=true;
        $_POST['view']=$customer?'customer':'trade';
        require __DIR__.'/stock_multi_search.php';exit;
    }
    $pdo=\App\Db\Db::pdo();
    if($action==='fitments'){
        $prefix=$_POST['prefix']??'';if(!is_string($prefix)||strlen($prefix)>7)trade_json(['error'=>'Invalid size prefix.'],400);
        trade_json(SmartSearch::fitments($pdo,$prefix,$staff));
    }
    if($action==='metadata'){
        $tiers=SmartSearch::tierMap($pdo->query('SELECT Manufacturer,banding FROM tblmanufacturers')->fetchAll(PDO::FETCH_ASSOC));
        $out=['tiers'=>(object)$tiers];
        if($staff&&!$customer)$out['suppliers']=$pdo->query('SELECT DISTINCT Supplier FROM tbltyredataupdates WHERE Active=1 ORDER BY Supplier')->fetchAll(PDO::FETCH_COLUMN);
        trade_json($out);
    }
    if($action==='search'&&$staff){
        $size=[];foreach(['w','p','r'] as $k){$v=$_POST[$k]??'';if(!is_string($v)||!TyreSearchService::validDimension($v)||(float)$v<=0)throw new InvalidArgumentException('Select a complete tyre size.');$size[$k]=$v;}
        $supplier=$customer?'':($_POST['supplier']??'');if(!is_string($supplier)||strlen($supplier)>120)throw new InvalidArgumentException('Invalid supplier filter.');
        $minqty=$_POST['minqty']??'1';TyreSearchService::minimumQuantity($minqty);
        $availability=$_POST['availability']??'all';
        if(!in_array($availability,['all','today','tomorrow','next'],true))throw new InvalidArgumentException('Invalid delivery filter.');
        trade_json(SmartSearch::staffResults($pdo,$size,$supplier,$customer,$minqty,$availability));
    }
    trade_json(['error'=>'Invalid search action.'],400);
} catch(InvalidArgumentException $e){trade_json(['error'=>$e->getMessage()],400);}
catch(Throwable $e){error_log('LTC Smart Search: '.get_class($e));trade_json(['error'=>'Unable to load search data. Please try again.'],503);}
