<?php
require_once __DIR__ . '/trade_guard.php';
trade_require();
require_once __DIR__ . '/db.php';
$id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
if (!$id || $id<1) trade_json([],404);
$stmt=$pdo->prepare('SELECT 1 FROM tblOrderHdr WHERE order_id=? AND order_user=?');
$stmt->execute([$id,$_SESSION['username']]); if (!$stmt->fetchColumn()) trade_json([],404);
$stmt=$pdo->prepare('SELECT l.EAN,l.TyreDesc,l.UnitSellPrice,l.Quantity,d.delivery_date AS DeliveryDate,(COALESCE(l.Quantity,0)*COALESCE(l.UnitSellPrice,0)) AS line_total FROM tblOrderLines l JOIN tblOrderHdr h ON h.order_id=l.order_id LEFT JOIN tblportalorderdelivery d ON d.order_id=l.order_id AND BINARY d.Supplier=BINARY l.Supplier AND BINARY d.EAN=BINARY l.EAN WHERE h.order_id=? AND h.order_user=? ORDER BY l.EAN');
$stmt->execute([$id,$_SESSION['username']]); trade_json($stmt->fetchAll(PDO::FETCH_ASSOC));
