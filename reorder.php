<?php
require_once __DIR__.'/functions/trade_guard.php';trade_require(true);
require_once __DIR__.'/functions/db.php';require_once __DIR__.'/functions/trade_tokens.php';require_once __DIR__.'/app/Services/TradeOrders.php';require_once __DIR__.'/functions/trade_order_view.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Location: index.php',true,303);exit;}
$csrf=$_POST['csrf']??null;if(!is_string($csrf)||!hash_equals(trade_csrf_token(),$csrf)){http_response_code(403);exit('Refresh the page and try again.');}
$user=portal_current();$uid=(int)$user['id'];$id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);$confirm=isset($_POST['confirm']);$token=$_POST['token']??null;
try{
    if(!$id||$id<1||!TradeOrders::header($pdo,$user,$id))throw new BasketConflict('Order not found.',404);
    $prior=$confirm?trade_resolve_token('reorder',$token):null;
    if($confirm&&(!$prior||$prior['id']!==$id||$prior['uid']!==$uid))throw new BasketConflict('Reorder review expired or already used. Open the order and try again.');
    $rev=basket_begin($pdo,$uid);$basket=basket_rows($pdo,$uid);
    if($confirm&&$prior['revision']!==$rev)throw new BasketConflict('Your basket has changed. Review the reorder again.');
    $plan=TradeOrders::plan($pdo,$user,$id,$basket);$available=TradeOrders::available($plan);
    if($confirm){
        if($prior['plan']!==$plan||!$available)throw new BasketConflict('Price, availability or delivery has changed. Review the reorder again.');
        $n=TradeOrders::apply($pdo,$uid,$basket,$plan);$pdo->commit();unset($_SESSION['trade_tokens']['reorder'][$token]);
        $_SESSION['trade_reorder_flash']=$n.' tyre'.($n===1?'':'s').' added to your basket at current prices.';header('Location: index.php',true,303);exit;
    }
    $pdo->commit();trade_prune_tokens('reorder',5);$review=$available?trade_issue_token('reorder',['uid'=>$uid,'id'=>$id,'revision'=>$rev,'plan'=>$plan],600):null;
}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($e instanceof BasketConflict&&$e->status===404){http_response_code(404);exit('Order not found.');}http_response_code($e instanceof BasketConflict?$e->status:500);if(!($e instanceof BasketConflict))error_log('LTC reorder failure: '.get_class($e));order_page_start('Reorder');echo '<section class="orders-panel"><h1>Reorder not completed</h1><p>'.oh($e instanceof BasketConflict?$e->getMessage():'Unable to verify the reorder. No tyres were added.').'</p><a class="btn btn-primary" href="'.oh(order_url(['id'=>$id])).'">Return to order</a></section>';order_page_end();exit;}
order_page_start('Review reorder');$sum=0;
?>
<section class="orders-heading"><div><div class="orders-kicker">LTC TRADE PORTAL</div><h1>Review reorder #<?=oh($id)?></h1><p>Current price and delivery estimate for each previously ordered tyre.</p></div><a class="btn btn-outline-primary" href="<?=oh(order_url(['id'=>$id]))?>">Cancel</a></section>
<section class="orders-panel"><p>No new order will be placed. Only available lines shown below will be added to your existing basket. Quantities are not reduced automatically, and no different tyre is substituted.</p>
<?php foreach($plan as $p):$offer=$p['offer'];$new=$offer?$p['qty']*basket_pence($offer['UnitSellPrice']):0;$sum+=$new;?><div class="order-line"><div><strong><?=oh($offer?$offer['TyreDesc']:$p['desc'])?></strong><small><?=oh($p['qty'])?> tyres · Previously <?=om($p['oldTotal'])?> ex VAT</small><?php if($offer):?><small>Estimated delivery: <?=oh(od($offer['SelectedDate']))?></small><?php else:?><small class="text-danger"><?=oh($p['reason'])?></small><?php endif;?></div><div><?php if($offer):?><?=om(basket_pence($offer['UnitSellPrice']))?><small>current unit ex VAT</small><?php else:?>Not added<?php endif;?></div><div><?php if($offer):?><strong><?=om($new)?></strong><small>current line ex VAT</small><?php endif;?></div></div><?php endforeach;?>
<?php if($available):?><div class="order-totals"><div>New items subtotal ex VAT <strong><?=om($sum)?></strong></div><div>VAT (20%) <strong><?=om(intdiv($sum+2,5))?></strong></div><div>New items inc VAT <strong><?=om($sum+intdiv($sum+2,5))?></strong></div></div><p class="order-muted">Final basket VAT may differ by a penny when combined with existing items. Prices and delivery will be checked again on confirmation and at checkout.</p><form method="post" action="reorder.php"><?php order_csrf();?><input type="hidden" name="id" value="<?=oh($id)?>"><input type="hidden" name="token" value="<?=oh($review)?>"><input type="hidden" name="confirm" value="1"><button class="btn btn-primary">Add available tyres to basket</button></form><?php else:?><p class="alert alert-warning">No tyres are currently available to reorder. Your basket is unchanged.</p><?php endif;?></section><?php order_page_end();
