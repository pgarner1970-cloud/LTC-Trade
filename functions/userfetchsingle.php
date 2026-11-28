<?php
require_once __DIR__ . '/trade_guard.php'; trade_require();
require_once __DIR__ . '/db.php';
$stmt=$pdo->prepare("SELECT username,email FROM tblusers WHERE username=? AND usertype='T' LIMIT 1");
$stmt->execute([$_SESSION['username']]);
$row=$stmt->fetch(PDO::FETCH_ASSOC); if (!$row) trade_json(['error'=>'Account unavailable'],401);
trade_json($row);
