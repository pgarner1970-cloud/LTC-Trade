<?php
require_once __DIR__ . '/trade_guard.php';
trade_require();
require_once __DIR__ . '/db.php';
header('Content-type: application/json');

$stmt = $pdo->query("SELECT speedDesc FROM tblspeed ORDER BY speedDesc ASC");
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
