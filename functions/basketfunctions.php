<?php
require_once __DIR__ . '/trade_guard.php';
trade_mutation();
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/deliveryfunctions.php';
require_once __DIR__ . '/../app/Services/PricingService.php';
$line=trade_resolve_token('basket',$_POST['line_id']??null);
$qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
if (!$line) trade_error('Selection expired or invalid. Reload your basket.',409);
if (($_POST['operation']??'')!=='Edit' || $qty===false || $qty<1 || $qty>99) trade_error('Invalid quantity.');
try {
    $args=[session_id(),$line['ean'],$line['source']];
    $s=$pdo->prepare('SELECT Quantity,UnitSellPrice FROM tblbasket WHERE basket_id=? AND EAN=? AND Supplier=?'); $s->execute($args); $old=$s->fetch(PDO::FETCH_ASSOC);
    if (!$old) trade_error('Basket line missing.',404);
    $snapshot=\App\Services\PricingService::snapshot($pdo,(int)portal_current()['id']);
    $current=\App\Services\PricingService::offer($pdo,$snapshot,$line['ean'],$line['source']);
    if (!$current || (int)$current['Stock']<$qty || !trade_delivery_estimate($pdo,$line['source'])) trade_error('Insufficient stock or availability changed. Remove the line and search again.',409);
    if ($current['UnitTrade']!==number_format((float)$old['UnitSellPrice'],2,'.','')) trade_error('Price changed. Remove the line and search again.',409);
    $s=$pdo->prepare('UPDATE tblbasket SET Quantity=? WHERE basket_id=? AND EAN=? AND Supplier=?'); $s->execute(array_merge([$qty],$args)); echo 'Quantity updated';
} catch(Throwable $e) { trade_error('Update failed.',500); }
