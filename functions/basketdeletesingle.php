<?php
require_once __DIR__ . '/trade_guard.php';
trade_mutation();
require_once __DIR__ . '/trade_tokens.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/deliveryfunctions.php';
$line=trade_resolve_token('basket',$_POST['line_id']??null);
if (!$line) trade_error('Selection expired or invalid. Reload your basket.',409);
try {
    $s=$pdo->prepare('DELETE FROM tblbasket WHERE basket_id=? AND EAN=? AND Supplier=?');
    $s->execute([session_id(),$line['ean'],$line['source']]);
    if (!$s->rowCount()) trade_error('Line not found.',404);
    // Invalidate all identifiers for this line to prevent reuse after re-adding it.
    foreach ($_SESSION['trade_tokens']['basket']??[] as $id=>$item) if ($item['data']===$line) unset($_SESSION['trade_tokens']['basket'][$id]);
    unset($_SESSION['trade_selected_dates'][trade_delivery_line_key($line['ean'],$line['source'])]);
    echo 'Tyre removed';
} catch(Throwable $e) { trade_error('Remove failed.',500); }
