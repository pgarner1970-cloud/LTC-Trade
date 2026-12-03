<?php
require_once __DIR__.'/trade_guard.php';trade_mutation();require_once __DIR__.'/trade_tokens.php';require_once __DIR__.'/db.php';require_once __DIR__.'/accountbasket.php';
$line=trade_resolve_token('basket',$_POST['line_id']??null);if(!$line)trade_error('Selection expired or invalid. Reload your basket.',409);
try{$uid=basket_user_id();$rev=basket_begin($pdo,$uid);basket_assert_revision($line,$rev);$q=$pdo->prepare('DELETE FROM tblportalbasketline WHERE user_id=? AND EAN=? AND Supplier=?');$q->execute([$uid,$line['ean'],$line['source']]);if($q->rowCount()!==1)throw new BasketConflict('Line not found.',404);basket_bump($pdo,$uid);$pdo->commit();echo 'Tyre removed';}catch(Throwable $e){basket_fail($pdo,$e,'Remove failed.');}
