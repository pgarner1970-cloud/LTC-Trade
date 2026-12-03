<?php
require_once __DIR__ . '/trade_guard.php';
trade_mutation();
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../app/Services/PricingService.php';
require_once __DIR__ . '/deliveryfunctions.php';
$offer=trade_resolve_token('offer',$_POST['id']??null);
$qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
if (!$offer) trade_error('Selection expired or invalid. Search again.',409);
if ($qty===false || $qty<1 || $qty>99) trade_error('Invalid quantity.');
$ean=$offer['ean']; $source=$offer['source']; $basket=session_id();
try {
    $snapshot=\App\Services\PricingService::snapshot($pdo,(int)portal_current()['id']);
    $row=\App\Services\PricingService::offer($pdo,$snapshot,$ean,$source);
    $delivery=trade_delivery_estimate($pdo,$source);
    if (!$row || !$delivery || $delivery['date']!==$offer['date'] || number_format((float)$row['UnitTrade'],2,'.','')!==$offer['price']) trade_error('Price or availability changed. Search again.',409);
    $stmt=$pdo->prepare('SELECT Quantity,UnitSellPrice FROM tblbasket WHERE basket_id=? AND Supplier=? AND EAN=?');
    $stmt->execute([$basket,$source,$ean]); $existing=$stmt->fetch(PDO::FETCH_ASSOC);
    $newQty=(int)($existing['Quantity']??0)+$qty;
    if ($newQty>99 || $newQty>(int)$row['Stock']) trade_error('Requested quantity exceeds available stock or the basket limit.',409);
    if ($existing && number_format((float)$existing['UnitSellPrice'],2,'.','')!==$offer['price']) trade_error('Existing basket price has changed. Remove that line and search again.',409);
    $key=trade_delivery_line_key($ean,$source);
    if($existing && isset($_SESSION['trade_selected_dates'][$key]) && $_SESSION['trade_selected_dates'][$key]!==$offer['date'])trade_error('Existing basket delivery changed. Review or remove that line before adding again.',409);
    $ins=$pdo->prepare('INSERT INTO tblbasket (basket_id,Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE Quantity=Quantity+VALUES(Quantity)');
    $ins->execute([$basket,$source,$ean,$row['TyreDesc'],$row['UnitBuyPrice'],$row['UnitTrade'],$qty]);
    $_SESSION['trade_selected_dates'][$key]=$offer['date'];
    echo 'Tyre added to basket.';
} catch (Throwable $e) { trade_error('Could not add tyre.',500); }
