<?php
require_once __DIR__.'/trade_guard.php';trade_mutation();require_once __DIR__.'/trade_tokens.php';require_once __DIR__.'/db.php';require_once __DIR__.'/accountbasket.php';
$token=trade_resolve_token('basket_clear',$_POST['clear_token']??null);if(!$token)trade_error('Basket review expired. Reload the basket.',409);
try{$uid=basket_user_id();$rev=basket_begin($pdo,$uid);basket_assert_revision($token,$rev);$q=$pdo->prepare('DELETE FROM tblportalbasketline WHERE user_id=?');$q->execute([$uid]);basket_bump($pdo,$uid);$pdo->commit();echo 'Basket cleared';}catch(Throwable $e){basket_fail($pdo,$e,'Unable to clear basket.');}
