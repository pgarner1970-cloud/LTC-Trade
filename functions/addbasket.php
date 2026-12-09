<?php
require_once __DIR__.'/trade_guard.php';trade_mutation();
require_once __DIR__.'/trade_tokens.php';require_once __DIR__.'/db.php';require_once __DIR__.'/accountbasket.php';
require_once __DIR__.'/../app/Services/PricingService.php';
$offer=trade_resolve_token('offer',$_POST['id']??null);$qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
if(!$offer||($offer['policy']??'')!=='single-v1')trade_error('Selection expired or invalid. Search again.',409);
if($qty===false||$qty<1||$qty>99)trade_error('Invalid quantity.');
try{
    $uid=basket_user_id();basket_begin($pdo,$uid);$ean=$offer['ean'];$source=$offer['source'];
    $snapshot=\App\Services\PricingService::snapshot($pdo,$uid);$row=\App\Services\PricingService::offer($pdo,$snapshot,$ean,$source);$delivery=trade_delivery_estimate($pdo,$source);
    if(!$row||!$delivery||$delivery['date']!==$offer['date']||$row['UnitTrade']!==$offer['price'])throw new BasketConflict('Price or availability changed. Search again.');
    $q=$pdo->prepare('SELECT Quantity,UnitSellPrice,SelectedDate FROM tblportalbasketline WHERE user_id=? AND Supplier=? AND EAN=?');$q->execute([$uid,$source,$ean]);$old=$q->fetch(PDO::FETCH_ASSOC);
    $new=(int)($old['Quantity']??0)+$qty;if($new>99||$new>(int)$row['Stock'])throw new BasketConflict('Requested quantity exceeds available stock or the basket limit.');
    if($old&&(basket_pence($old['UnitSellPrice'])!==basket_pence($offer['price'])||($old['SelectedDate']!==null&&$old['SelectedDate']!==$offer['date'])))throw new BasketConflict('Existing basket offer changed. Review or remove the line first.');
    basket_buy_value($row['UnitBuyPrice']);
    $q=$pdo->prepare('INSERT INTO tblportalbasketline (user_id,Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity,SelectedDate) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE Quantity=VALUES(Quantity),SelectedDate=VALUES(SelectedDate)');
    $q->execute([$uid,$source,$ean,$row['TyreDesc'],$row['UnitBuyPrice'],$row['UnitTrade'],$new,$offer['date']]);
    $q=$pdo->prepare('SELECT Quantity,UnitSellPrice,SelectedDate FROM tblportalbasketline WHERE user_id=? AND Supplier=? AND EAN=?');$q->execute([$uid,$source,$ean]);$saved=$q->fetch(PDO::FETCH_ASSOC);if(!$saved||(int)$saved['Quantity']!==$new||basket_pence($saved['UnitSellPrice'])!==basket_pence($offer['price'])||$saved['SelectedDate']!==$offer['date'])throw new RuntimeException('Basket add verification failed');basket_bump($pdo,$uid);$pdo->commit();echo 'Tyre added to basket.';
}catch(Throwable $e){basket_fail($pdo,$e,'Could not add tyre.');}
