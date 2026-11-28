<?php
require_once __DIR__ . '/trade_guard.php';
trade_mutation();
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/deliveryfunctions.php';
$line=trade_resolve_token('basket',$_POST['line_id']??null);
$qty=filter_var($_POST['quantity']??null,FILTER_VALIDATE_INT);
if (!$line) trade_error('Selection expired or invalid. Reload your basket.',409);
if (($_POST['operation']??'')!=='Edit' || $qty===false || $qty<1 || $qty>99) trade_error('Invalid quantity.');
try {
    $args=[session_id(),$line['ean'],$line['source']];
    $s=$pdo->prepare('SELECT Quantity FROM tblbasket WHERE basket_id=? AND EAN=? AND Supplier=?'); $s->execute($args); $old=$s->fetchColumn();
    if ($old===false) trade_error('Basket line missing.',404);
    if ($qty>(int)$old) {
        $s=$pdo->prepare('SELECT t.Stock FROM tbltyredata t JOIN tbltyredataupdates u ON u.Supplier=t.Supplier WHERE t.EAN=? AND t.Supplier=? AND t.UnitBuyPrice>0 AND u.Active=1 AND u.TradeEnabled=1 LIMIT 1');
        $s->execute([$line['ean'],$line['source']]); $stock=$s->fetchColumn();
        if ($stock===false || (int)$stock<$qty || !trade_delivery_estimate($pdo,$line['source'])) trade_error('Insufficient stock.',409);
    }
    $s=$pdo->prepare('UPDATE tblbasket SET Quantity=? WHERE basket_id=? AND EAN=? AND Supplier=?'); $s->execute(array_merge([$qty],$args)); echo 'Quantity updated';
} catch(Throwable $e) { trade_error('Update failed.',500); }
