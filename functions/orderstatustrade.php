<?php
require_once __DIR__.'/trade_guard.php';trade_require();require_once __DIR__.'/db.php';require_once __DIR__.'/../app/Services/TradeOrders.php';
$rows=TradeOrders::listing($pdo,portal_current(),'','',1)['orders'];$out=[];foreach($rows as $r){$out[]=array_intersect_key($r,array_flip(['order_id','order_date','order_name','order_ref','order_quantity','order_value','order_processed']));}trade_json($out);
