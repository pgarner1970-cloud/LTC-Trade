<?php
require_once __DIR__ . '/trade_guard.php';
trade_require();
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../app/Services/PricingService.php';
require_once __DIR__ . '/deliveryfunctions.php';
use App\Services\PricingService as Pricing;
try {
    $snapshot=Pricing::snapshot($pdo,(int)portal_current()['id']);
    $stmt=$pdo->prepare('SELECT EAN,Supplier,TyreDesc,UnitSellPrice,Quantity FROM tblbasket WHERE basket_id=? ORDER BY EAN');
    $stmt->execute([session_id()]);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    trade_prune_tokens('basket',2000);$data=[];$delivery=[];$now=new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
    foreach($rows as $row){
        $ean=(string)$row['EAN'];$source=(string)$row['Supplier'];$qty=(int)$row['Quantity'];$old=number_format((float)$row['UnitSellPrice'],2,'.','');
        $current=Pricing::offer($pdo,$snapshot,$ean,$source);
        if(!array_key_exists($source,$delivery))$delivery[$source]=trade_delivery_estimate($pdo,$source,$now);
        $available=$current&&$qty>=1&&$qty<=(int)$current['Stock']&&$delivery[$source];
        $state=!$available?'unavailable':($current['UnitTrade']!==$old?'price_changed':'current');
        $id=trade_issue_token('basket',['ean'=>$ean,'source'=>$source],7200);
        $data[]=['LineId'=>$id,'EAN'=>$ean,'TyreDesc'=>(string)$row['TyreDesc'],'UnitSellPrice'=>$old,'Quantity'=>$qty,'Manufacturer'=>(string)($current['Manufacturer']??''),'PriceStatus'=>$state,'CurrentUnitSellPrice'=>$available?$current['UnitTrade']:null];
    }
    trade_json($data);
} catch(Throwable $e){error_log('LTC basket validation failed: '.get_class($e));trade_json(['error'=>'Unable to verify current basket prices.'],503);}
