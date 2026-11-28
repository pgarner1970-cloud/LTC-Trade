<?php
require_once __DIR__ . '/trade_guard.php';
trade_mutation();
require_once __DIR__ . '/db.php';
$stmt=$pdo->prepare('DELETE FROM tblbasket WHERE basket_id=?'); $stmt->execute([session_id()]);
unset($_SESSION['trade_tokens']['basket']); echo 'Basket cleared';
