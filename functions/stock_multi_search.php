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
$multiple=!empty($smartSearchRequest);

// Search the private database directly. Never forward the public API response.
$values = [];
foreach (['w','p','r','s','f','wg','availability'] as $key) {
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || strlen($value) > 20) trade_json(['error'=>'Invalid search.'], 400);
    $values[$key] = trim($value);
}
if($multiple&&!in_array($values['availability'],['','all','today','tomorrow','next'],true))trade_json(['error'=>'Invalid delivery filter.'],400);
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
    $retailRule=null;
    if($customerView){
        $retailRule=\App\Services\CustomerPricing::load($pdo,$userId);
    }elseif($multiple){
        // Normal Smart Search may quote the garage's own retail price without changing the Trade offer.
        // An unavailable retail configuration must not prevent normal Trade searching or ordering.
        try{$retailRule=\App\Services\CustomerPricing::load($pdo,$userId);}
        catch(Throwable $e){error_log('LTC Trade retail quote configuration unavailable: '.get_class($e));}
    }
    if($customerView && $retailRule===null)trade_json(['error'=>'Set your retail markup in My Account before using Customer View.'],409);
    $snapshot=\App\Services\PricingService::snapshot($pdo,$userId);
    $sql = 'SELECT t.EAN,t.Supplier,t.Manufacturer,t.TyreDesc,t.LTCClass,t.Speed,t.RollingRes,t.WetGrip,t.NoisePerf,t.Stock,
                   '.\App\Services\PricingService::selectPrice($snapshot).'
            FROM tbltyredata t'.\App\Services\PricingService::rimJoin($snapshot).'
            JOIN tbltyredataupdates u ON u.Supplier = t.Supplier
            WHERE '.implode(' AND ',$conditions).'
            ORDER BY t.EAN, '.($snapshot===null?'UnitTrade':'t.UnitBuyPrice').' ASC, t.Supplier ASC LIMIT 10001';
    $stmt = $pdo->prepare($sql); $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>10000) trade_json(['error'=>'Too many matches. Narrow your search.'],400);
    $rows=\App\Services\PricingService::priceRows($snapshot,$rows);
    // If identical price/date offers are available, retain the one with more stock.
    if($multiple)usort($rows,static function(array $a,array $b): int {
        return strcmp((string)$a['EAN'],(string)$b['EAN']) ?: ((float)$a['UnitTrade']<=>(float)$b['UnitTrade']) ?: ((int)$b['Stock']<=>(int)$a['Stock']) ?: strcmp((string)$a['Supplier'],(string)$b['Supplier']);
    });
    $out=[]; $seen=[]; $deliveries=[]; $seenSource=[]; $seenChoice=[];
    $now = new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
    if(!$customerView)trade_prune_tokens('offer', 2000);
    foreach ($rows as $row) {
        $ean=(string)$row['EAN']; $source=(string)$row['Supplier'];
        if ((!$multiple && isset($seen[$ean])) || (float)$row['UnitTrade'] <= 0) continue;
        if (!array_key_exists($source,$deliveries)) $deliveries[$source]=trade_delivery_estimate($pdo,$source,$now);
        $delivery=$deliveries[$source];
        if (!$delivery) continue;
        if (!$multiple) $seen[$ean]=true; // Preserve legacy single-offer behaviour.
        if ($multiple && !trade_delivery_matches($delivery,$values['availability'],$now)) continue;
        if (!$multiple && $values['availability']==='today' && !trade_delivery_matches($delivery,'today',$now)) continue;
        if ($values['s']!=='' && $values['s']!=='*' && strcasecmp(trim((string)$row['Speed']),$values['s'])!==0) continue;
        foreach (['f'=>'RollingRes','wg'=>'WetGrip'] as $key=>$column) {
            $grades=$values[$key]; $grade=strtoupper(trim((string)$row[$column]));
            if ($grades!=='' && $grades!=='ALL' && $grades!=='ABCDEFG' && (strlen($grade)!==1 || strpos($grades,$grade)===false)) continue 2;
        }
        if($multiple){
            // A single supplier cannot create duplicate choices for one EAN. Identical public choices are collapsed.
            $sourceKey=trade_delivery_line_key($ean,$source);
            $choiceKey=json_encode([$ean,number_format((float)$row['UnitTrade'],2,'.',''),$delivery['date']]);
            if(isset($seenSource[$sourceKey])||isset($seenChoice[$choiceKey]))continue;
            $seenSource[$sourceKey]=true;$seenChoice[$choiceKey]=true;
        }
        if (count($out)>=2000) trade_json(['error'=>'Too many matches. Narrow your search.'],400);
        $price=number_format((float)$row['UnitTrade'],2,'.','');
        $public=['EAN'=>$ean,'Manufacturer'=>(string)$row['Manufacturer'],
            'TyreDesc'=>(string)$row['TyreDesc'],'LTCClass'=>(string)$row['LTCClass'],'Speed'=>(string)$row['Speed'],
            'RollingRes'=>(string)$row['RollingRes'],'WetGrip'=>(string)$row['WetGrip'],'NoisePerf'=>(string)$row['NoisePerf'],
            'DeliveryDate'=>$delivery['date'],'DeliveryLabel'=>$multiple?trade_delivery_label($delivery):$delivery['label']];
        if($customerView){
            $public['UnitRetail']=\App\Services\CustomerPricing::garageQuote($price,$retailRule);
        }else{
            $public['OfferId']=trade_issue_token('offer',['ean'=>$ean,'source'=>$source,'price'=>$price,'date'=>$delivery['date']],1800);
            $public['UnitTrade']=$price;
            if($multiple){
                $public['UnitRetail']=null;
                if($retailRule!==null){
                    try{$public['UnitRetail']=\App\Services\CustomerPricing::garageQuote($price,$retailRule);}
                    catch(Throwable $e){error_log('LTC Trade retail quote unavailable: '.get_class($e));}
                }
            }
        }
        $out[]=$public;
    }
    trade_json($out);
} catch (Throwable $e) {
    error_log('LTC Trade search failed: '.get_class($e));
    trade_json(['error'=>'Unable to load tyres. Please try again.'],500);
}
