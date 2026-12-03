<?php
require_once __DIR__.'/trade_guard.php';trade_require();require_once __DIR__.'/trade_tokens.php';require_once __DIR__.'/db.php';require_once __DIR__.'/accountbasket.php';require_once __DIR__.'/../app/Services/PricingService.php';
use App\Services\PricingService as Pricing;
try{
    $uid=basket_user_id();$rev=basket_begin($pdo,$uid);$rows=basket_rows($pdo,$uid);$snapshot=Pricing::snapshot($pdo,$uid);
    trade_prune_tokens('basket',2000);trade_prune_tokens('basket_clear',20);$clear=trade_issue_token('basket_clear',['revision'=>$rev],7200);
    $data=[];$delivery=[];$review=[];$now=new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
    foreach($rows as $row){
        $ean=(string)$row['EAN'];$source=(string)$row['Supplier'];$qty=(int)$row['Quantity'];$old=basket_decimal(basket_pence($row['UnitSellPrice']));
        $current=Pricing::offer($pdo,$snapshot,$ean,$source);if(!array_key_exists($source,$delivery))$delivery[$source]=trade_delivery_estimate($pdo,$source,$now);
        $available=$current&&$qty>=1&&$qty<=(int)$current['Stock']&&$delivery[$source];$state=!$available?'unavailable':(basket_pence($current['UnitTrade'])!==basket_pence($old)?'price_changed':'current');
        $id=trade_issue_token('basket',['ean'=>$ean,'source'=>$source,'revision'=>$rev],7200);$key=trade_delivery_line_key($ean,$source);$selected=$row['SelectedDate'];
        if($state==='current')$review[$key]=trade_checkout_line($row,$delivery[$source]);
        $data[]=['DeliveryDate'=>$available?$delivery[$source]['date']:null,'DeliveryLabel'=>$available?trade_delivery_label($delivery[$source]):'Unavailable','DeliveryChanged'=>$available&&$selected!==null&&$selected!==$delivery[$source]['date'],'LineId'=>$id,'EAN'=>$ean,'TyreDesc'=>(string)$row['TyreDesc'],'UnitSellPrice'=>$old,'Quantity'=>$qty,'Manufacturer'=>(string)($current['Manufacturer']??''),'PriceStatus'=>$state,'CurrentUnitSellPrice'=>$available?$current['UnitTrade']:null,'ClearToken'=>$clear];
    }
    if($data&&count($review)===count($data)){trade_prune_tokens('checkout_review',10);$token=trade_issue_token('checkout_review',['lines'=>$review,'revision'=>$rev],900);foreach($data as &$r)$r['CheckoutToken']=$token;unset($r);}
    $pdo->commit();trade_json($data);
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log('LTC basket validation failed: '.get_class($e));trade_json(['error'=>$e instanceof BasketConflict?$e->getMessage():'Unable to verify current basket prices.'],503);}
