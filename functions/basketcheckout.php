<?php
require_once __DIR__.'/trade_guard.php';trade_mutation();require_once __DIR__.'/db.php';require_once __DIR__.'/accountbasket.php';require_once __DIR__.'/trade_tokens.php';require_once __DIR__.'/../app/Services/PricingService.php';
require_once __DIR__.'/../app/Services/CheckoutRules.php';
use App\Services\CheckoutRules;
$token=$_POST['checkout_token']??null;
if(!is_string($token)||!preg_match('/\A[a-f0-9]{32}\z/D',$token))trade_error('Invalid checkout. Reload checkout.',409);
$hash=hash('sha256',$token);$uid=basket_user_id();$username=portal_current()['username'];
try{
    basket_require_innodb($pdo,['tblOrderHdr','tblOrderLines','tblportalcheckoutreceipt','tblportalorderdelivery']);
    $rev=basket_begin($pdo,$uid);
    // Check durable receipt before token expiry or revision checks. Retrying a committed request never creates another order.
    $q=$pdo->prepare('SELECT order_id FROM tblportalcheckoutreceipt WHERE token_hash=? AND user_id=?');$q->execute([$hash,$uid]);$prior=$q->fetchColumn();
    if($prior){$pdo->commit();trade_json(['order_id'=>(int)$prior]);}
    // A committed order can still be recovered above even if the terms URL changes.
    $termsUrl=CheckoutRules::termsUrl();
    if($termsUrl===null)throw new BasketConflict('Trade Terms of Sale are not available. Please contact LTC before placing an order.',503);
    if(!CheckoutRules::termsAccepted($termsUrl,$_POST['agree']??null,$_POST['terms_token']??null))throw new BasketConflict('Reload checkout and accept the current Trade Terms of Sale.',409);
    $review=trade_resolve_token('checkout_review',$token);
    if(!$review||($_POST['delivery_agree']??'')!=='1'||($_POST['agree']??'')!=='on')throw new BasketConflict('Checkout expired or not accepted. Reload checkout and review your order.');
    basket_assert_revision($review,$rev);
    $fields=[];foreach(['order_name'=>150,'order_ref'=>150] as $name=>$limit){$v=$_POST[$name]??'';if(!is_string($v)||strlen(trim($v))>$limit||preg_match('/\x00/',$v))throw new BasketConflict('Order details are invalid or too long.',400);$fields[$name]=trim($v);}
    try{$fields['notes']=CheckoutRules::notes($_POST['notes']??'');}catch(InvalidArgumentException $e){throw new BasketConflict($e->getMessage(),400);}
    if($fields['order_name']===''||$fields['order_ref']==='')throw new BasketConflict('Enter your name and order reference or PO number.',400);
    $q=$pdo->prepare("SELECT email FROM tblusers WHERE id=? AND username=? AND usertype='T'");$q->execute([$uid,$username]);$email=(string)$q->fetchColumn();if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new BasketConflict('Registered email unavailable.');
    $lines=basket_rows($pdo,$uid);if(!$lines)throw new BasketConflict('Basket is empty.');
    $snapshot=\App\Services\PricingService::snapshot($pdo,$uid);$actual=[];$now=new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
    foreach($lines as &$ln){$delivery=trade_delivery_estimate($pdo,$ln['Supplier'],$now);$current=\App\Services\PricingService::offer($pdo,$snapshot,$ln['EAN'],$ln['Supplier']);
        if(!$current||!$delivery||(int)$ln['Quantity']<1||(int)$ln['Quantity']>99||(int)$ln['Quantity']>(int)$current['Stock']||basket_pence($current['UnitTrade'])!==basket_pence($ln['UnitSellPrice']))throw new BasketConflict('Basket price or availability changed. Return to your basket and search again.');
        $ln['UnitBuyPrice']=$current['UnitBuyPrice'];$ln['SelectedDate']=$delivery['date'];$actual[trade_delivery_line_key($ln['EAN'],$ln['Supplier'])]=trade_checkout_line($ln,$delivery);
    }unset($ln);
    if(!trade_checkout_matches($review['lines'],$actual))throw new BasketConflict('Basket or delivery dates changed. Reload checkout and review the current dates.');
    $totals=basket_totals($lines);if($totals['subtotal']<=0)throw new BasketConflict('Invalid basket total.');
    // Existing legacy order format remains unchanged. Delivery snapshots and receipt are separate.
    $q=$pdo->prepare("INSERT INTO tblOrderHdr (order_user,order_processed,order_name,order_ref,order_notes,order_quantity,order_value) VALUES (?,'Open',?,?,?,?,?)");
    $q->execute([$username,$fields['order_name'],$fields['order_ref'],$fields['notes'],$totals['quantity'],basket_decimal($totals['subtotal'])]);$oid=(int)$pdo->lastInsertId();if($oid<1)throw new RuntimeException('Missing order ID');
    $q=$pdo->prepare('INSERT INTO tblOrderLines (order_id,Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity) VALUES (?,?,?,?,?,?,?)');
    $d=$pdo->prepare('INSERT INTO tblportalorderdelivery (order_id,Supplier,EAN,delivery_date) VALUES (?,?,?,?)');
    foreach($lines as $ln){$q->execute([$oid,$ln['Supplier'],$ln['EAN'],$ln['TyreDesc'],$ln['UnitBuyPrice'],$ln['UnitSellPrice'],$ln['Quantity']]);$d->execute([$oid,$ln['Supplier'],$ln['EAN'],$ln['SelectedDate']]);}
    $q=$pdo->prepare('INSERT INTO tblportalcheckoutreceipt (token_hash,user_id,order_id,subtotal_pence,vat_pence) VALUES (?,?,?,?,?)');$q->execute([$hash,$uid,$oid,$totals['subtotal'],$totals['vat']]);
    // Read back header, lines, delivery snapshots and receipt before clearing the basket.
    $q=$pdo->prepare('SELECT order_user,order_processed,order_name,order_ref,order_notes,order_quantity,order_value FROM tblOrderHdr WHERE order_id=?');$q->execute([$oid]);$h=$q->fetch(PDO::FETCH_ASSOC);
    if(!$h||$h['order_user']!==$username||$h['order_processed']!=='Open'||$h['order_name']!==$fields['order_name']||$h['order_ref']!==$fields['order_ref']||(string)$h['order_notes']!==$fields['notes']||(int)$h['order_quantity']!==$totals['quantity']||basket_pence($h['order_value'])!==$totals['subtotal'])throw new RuntimeException('Order header verification failed');
    $q=$pdo->prepare('SELECT l.Supplier,l.EAN,l.TyreDesc,l.UnitBuyPrice,l.UnitSellPrice,l.Quantity,d.delivery_date AS SelectedDate FROM tblOrderLines l LEFT JOIN tblportalorderdelivery d ON d.order_id=l.order_id AND BINARY d.Supplier=BINARY l.Supplier AND BINARY d.EAN=BINARY l.EAN WHERE l.order_id=?');$q->execute([$oid]);
    if(basket_signature($lines)!==basket_signature($q->fetchAll(PDO::FETCH_ASSOC)))throw new RuntimeException('Order line verification failed');
    $q=$pdo->prepare('SELECT order_id,subtotal_pence,vat_pence FROM tblportalcheckoutreceipt WHERE token_hash=? AND user_id=?');$q->execute([$hash,$uid]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r||(int)$r['order_id']!==$oid||(int)$r['subtotal_pence']!==$totals['subtotal']||(int)$r['vat_pence']!==$totals['vat'])throw new RuntimeException('Receipt verification failed');
    $q=$pdo->prepare('DELETE FROM tblportalbasketline WHERE user_id=?');$q->execute([$uid]);if($q->rowCount()!==count($lines)||basket_rows($pdo,$uid))throw new RuntimeException('Basket clear verification failed');basket_bump($pdo,$uid);
    $pdo->commit();
}catch(Throwable $e){basket_fail($pdo,$e,'Could not confirm order. Check order history before retrying.');}
// Mail is deliberately outside the transaction. Never re-send on a duplicate submission.
unset($_SESSION['trade_tokens']['basket'],$_SESSION['trade_tokens']['checkout_review'],$_SESSION['trade_tokens']['basket_clear'],$_SESSION['trade_selected_dates']);
try{require_once __DIR__.'/orderemail.php';$sent=orderemail($oid,$email);$q=$pdo->prepare('UPDATE tblportalcheckoutreceipt SET email_status=? WHERE token_hash=? AND user_id=?');$q->execute([$sent?'sent':'failed',$hash,$uid]);}catch(Throwable $e){error_log('LTC order confirmation email not confirmed');}
// Separate optional staff notification, never part of checkout success or receipt retries.
try {require_once __DIR__.'/../app/Services/OrderNotifications.php';\App\Services\OrderNotifications::newOrder($pdo,$oid);}catch(Throwable $e){error_log('LTC staff alert not confirmed for order #'.$oid);}
trade_json(['order_id'=>$oid]);
