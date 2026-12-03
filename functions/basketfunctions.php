<?php
require_once __DIR__.'/trade_guard.php';trade_mutation();require_once __DIR__.'/trade_tokens.php';require_once __DIR__.'/db.php';require_once __DIR__.'/accountbasket.php';require_once __DIR__.'/../app/Services/PricingService.php';
$line=trade_resolve_token('basket',$_POST['line_id']??null);$qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
if(!$line)trade_error('Selection expired or invalid. Reload your basket.',409);
if(($_POST['operation']??'')!=='Edit'||$qty===false||$qty<1||$qty>99)trade_error('Invalid quantity.');
try{$uid=basket_user_id();$rev=basket_begin($pdo,$uid);basket_assert_revision($line,$rev);$args=[$uid,$line['ean'],$line['source']];
$q=$pdo->prepare('SELECT Quantity,UnitSellPrice FROM tblportalbasketline WHERE user_id=? AND EAN=? AND Supplier=?');$q->execute($args);$old=$q->fetch(PDO::FETCH_ASSOC);if(!$old)throw new BasketConflict('Basket line missing.',404);
$snapshot=\App\Services\PricingService::snapshot($pdo,$uid);$current=\App\Services\PricingService::offer($pdo,$snapshot,$line['ean'],$line['source']);
if(!$current||(int)$current['Stock']<$qty||!trade_delivery_estimate($pdo,$line['source']))throw new BasketConflict('Insufficient stock or availability changed. Remove the line and search again.');
if(basket_pence($current['UnitTrade'])!==basket_pence($old['UnitSellPrice']))throw new BasketConflict('Price changed. Remove the line and search again.');
$q=$pdo->prepare('UPDATE tblportalbasketline SET Quantity=? WHERE user_id=? AND EAN=? AND Supplier=?');$q->execute(array_merge([$qty],$args));basket_bump($pdo,$uid);$pdo->commit();echo 'Quantity updated';
}catch(Throwable $e){basket_fail($pdo,$e,'Update failed.');}
