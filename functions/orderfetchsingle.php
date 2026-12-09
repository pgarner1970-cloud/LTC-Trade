<?php
require_once __DIR__.'/trade_guard.php';trade_require();require_once __DIR__.'/db.php';require_once __DIR__.'/../app/Services/TradeOrders.php';
$id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);$user=portal_current();
if(!$id||$id<1||!TradeOrders::header($pdo,$user,$id))trade_json([],404);
$out=[];foreach(TradeOrders::lines($pdo,$user,$id) as $l){$out[]=['TyreDesc'=>$l['TyreDesc'],'UnitSellPrice'=>$l['UnitSellPrice'],'Quantity'=>$l['Quantity'],'DeliveryDate'=>$l['delivery_date'],'line_total'=>basket_decimal((int)$l['Quantity']*basket_pence($l['UnitSellPrice']))];}trade_json($out);
