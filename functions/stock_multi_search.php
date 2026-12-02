<?php
require_once __DIR__ . '/trade_guard.php';
trade_require();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../app/Services/PricingService.php';
require_once __DIR__ . '/../app/Services/TyreSearchService.php';
require_once __DIR__ . '/deliveryfunctions.php';
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/../app/Services/CustomerPricing.php';
$view=$_POST['view']??'trade';
if(!in_array($view,['trade','customer'],true))trade_json(['error'=>'Invalid search view.'],400);
$customerView=$view==='customer';

// Search the private database directly. Never forward the public API response.
$values = [];
foreach (['w','p','r','s','f','wg','availability'] as $key) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > 20) trade_json(['error'=>'Invalid search.'], 400);
    $values[$key] = trim($value);
}
try {
    [$conditions,$args] = \App\Services\TyreSearchService::fitmentConditions($values);
} catch (InvalidArgumentException $e) {
    trade_json(['error'=>'Select a complete tyre size.'],400);
}
try { $minqty = \App\Services\TyreSearchService::minimumQuantity($_POST['minqty']??'1'); }
catch (InvalidArgumentException $e) { trade_json(['error'=>'Invalid minimum quantity.'],400); }
$conditions = array_merge($conditions, ['t.Stock >= ?', 't.UnitBuyPrice > 0', 'u.TradeEnabled = 1', 'u.Active = 1', "t.EAN IS NOT NULL AND t.EAN <> ''"]);
$args[]=$minqty;
foreach (['f','wg'] as $key) {
    if ($values[$key] !== '' && $values[$key] !== 'ALL' && !preg_match('/\A[A-G]{1,7}\z/D', $values[$key])) trade_json(['error'=>'Invalid label filter.'],400);
}
try {
    $userId=(int)portal_current()['id'];
    $retailRule=$customerView?\App\Services\CustomerPricing::load($pdo,$userId):null;
    if($customerView && $retailRule===null)trade_json(['error'=>'Set your retail markup in My Account before using Customer View.'],409);
    $snapshot=\App\Services\PricingService::snapshot($pdo,$userId);
    $sql = 'SELECT t.EAN,t.Supplier,t.Manufacturer,t.TyreDesc,t.LTCClass,t.Speed,t.RollingRes,t.WetGrip,t.NoisePerf,
                   '.\App\Services\PricingService::selectPrice($snapshot).'
            FROM tbltyredata t'.\App\Services\PricingService::rimJoin($snapshot).'
            JOIN tbltyredataupdates u ON u.Supplier = t.Supplier
            WHERE '.implode(' AND ',$conditions).'
            ORDER BY t.EAN, '.($snapshot===null?'UnitTrade':'t.UnitBuyPrice').' ASC, t.Supplier ASC LIMIT 10001';
    $stmt = $pdo->prepare($sql); $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>10000) trade_json(['error'=>'Too many matches. Narrow your search.'],400);
    $rows=\App\Services\PricingService::priceRows($snapshot,$rows);
    $out=[]; $seen=[]; $deliveries=[];
    $now = new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
    if(!$customerView)trade_prune_tokens('offer', 2000);
    foreach ($rows as $row) {
        $ean=(string)$row['EAN']; $source=(string)$row['Supplier'];
        if (isset($seen[$ean]) || (float)$row['UnitTrade'] <= 0) continue;
        if (!array_key_exists($source,$deliveries)) $deliveries[$source]=trade_delivery_estimate($pdo,$source,$now);
        $delivery=$deliveries[$source];
        if (!$delivery) continue;
        $seen[$ean]=true; // Choose once, before applying optional filters; never reveal alternate prices.
        if ($values['availability']==='today' && $delivery['date']!==$now->format('Y-m-d')) continue;
        if ($values['s']!=='' && $values['s']!=='*' && strcasecmp(trim((string)$row['Speed']),$values['s'])!==0) continue;
        foreach (['f'=>'RollingRes','wg'=>'WetGrip'] as $key=>$column) {
            $grades=$values[$key]; $grade=strtoupper(trim((string)$row[$column]));
            if ($grades!=='' && $grades!=='ALL' && $grades!=='ABCDEFG' && (strlen($grade)!==1 || strpos($grades,$grade)===false)) continue 2;
        }
        if (count($out)>=2000) trade_json(['error'=>'Too many matches. Narrow your search.'],400);
        $price=number_format((float)$row['UnitTrade'],2,'.','');
        $public=['EAN'=>$ean,'Manufacturer'=>(string)$row['Manufacturer'],
            'TyreDesc'=>(string)$row['TyreDesc'],'LTCClass'=>(string)$row['LTCClass'],'Speed'=>(string)$row['Speed'],
            'RollingRes'=>(string)$row['RollingRes'],'WetGrip'=>(string)$row['WetGrip'],'NoisePerf'=>(string)$row['NoisePerf'],
            'DeliveryDate'=>$delivery['date'],'DeliveryLabel'=>$delivery['label']];
        if($customerView){
            $public['UnitRetail']=\App\Services\CustomerPricing::garageQuote($price,$retailRule);
        }else{
            $public['OfferId']=trade_issue_token('offer',['ean'=>$ean,'source'=>$source,'price'=>$price,'date'=>$delivery['date']],1800);
            $public['UnitTrade']=$price;
        }
        $out[]=$public;
    }
    trade_json($out);
} catch (Throwable $e) {
    error_log('LTC Trade search failed: '.get_class($e));
    trade_json(['error'=>'Unable to load tyres. Please try again.'],500);
}
