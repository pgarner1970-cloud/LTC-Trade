<?php
require_once __DIR__ . '/trade_guard.php'; trade_require();
require_once __DIR__ . '/db.php';
$stmt=$pdo->prepare('SELECT order_id,order_date,order_name,order_ref,order_quantity,order_value,order_processed FROM tblOrderHdr WHERE order_user=? ORDER BY order_id DESC LIMIT 20');
$stmt->execute([$_SESSION['username']]); trade_json($stmt->fetchAll(PDO::FETCH_ASSOC));
