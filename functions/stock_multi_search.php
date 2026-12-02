<?php
require_once __DIR__ . '/trade_guard.php';
trade_require();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../app/Services/PricingService.php';
require_once __DIR__ . '/deliveryfunctions.php';
require_once __DIR__ . '/trade_tokens.php';

// Search the private database directly. Never forward the public API response.
$values = [];
foreach (['w','p','r','s','f','wg','availability'] as $key) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > 20) trade_json(['error'=>'Invalid search.'], 400);
    $values[$key] = trim($value);
}
foreach (['w','p','r'] as $key) {
    if (!preg_match('/\A\d{1,4}(?:\.\d{1,2})?\z/D', $values[$key])) trade_json(['error'=>'Select a complete tyre size.'], 400);
}
$conditions = ['t.Width = ?', 't.Ratio = ?', 't.Diameter = ?', 't.Stock > 0', 't.UnitBuyPrice > 0', 'u.TradeEnabled = 1', 'u.Active = 1', "t.EAN IS NOT NULL AND t.EAN <> ''"];
$args = [$values['w'], $values['p'], $values['r']];
foreach (['f','wg'] as $key) {
    if ($values[$key] !== '' && $values[$key] !== 'ALL' && !preg_match('/\A[A-G]{1,7}\z/D', $values[$key])) trade_json(['error'=>'Invalid label filter.'],400);
}
try {
    $snapshot=\App\Services\PricingService::snapshot($pdo,(int)portal_current()['id']);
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
    trade_prune_tokens('offer', 2000);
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
        $id=trade_issue_token('offer',['ean'=>$ean,'source'=>$source,'price'=>$price,'date'=>$delivery['date']],1800);
        $out[]=['OfferId'=>$id,'EAN'=>$ean,'Manufacturer'=>(string)$row['Manufacturer'],
            'TyreDesc'=>(string)$row['TyreDesc'],'LTCClass'=>(string)$row['LTCClass'],
            'RollingRes'=>(string)$row['RollingRes'],'WetGrip'=>(string)$row['WetGrip'],'NoisePerf'=>(string)$row['NoisePerf'],
            'UnitTrade'=>$price,'DeliveryDate'=>$delivery['date'],'DeliveryLabel'=>$delivery['label']];
    }
    trade_json($out);
} catch (Throwable $e) {
    error_log('LTC Trade search failed: '.get_class($e));
    trade_json(['error'=>'Unable to load tyres. Please try again.'],500);
}
