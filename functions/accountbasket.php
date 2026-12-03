<?php
// Portal-owned basket, serialised per authenticated account. Never expose its keys to Trade clients.
require_once __DIR__.'/deliveryfunctions.php';
final class BasketConflict extends RuntimeException {
    public $status;
    public function __construct(string $message,int $status=409) {parent::__construct($message);$this->status=$status;}
}
function basket_user_id(): int {
    $u=portal_current();
    if(!$u || !portal_can($u['role_code'],'trade'))throw new BasketConflict('Trade access required.',403);
    return (int)$u['id'];
}
function basket_require_innodb(PDO $pdo,array $tables): void {
    $q=$pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach($tables as $table){$q->execute([$table]);if(strcasecmp((string)$q->fetchColumn(),'InnoDB')!==0)throw new RuntimeException('Nontransactional or missing table: '.$table);}
}
function basket_rows(PDO $pdo,int $uid): array {
    $q=$pdo->prepare('SELECT Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity,SelectedDate FROM tblportalbasketline WHERE user_id=? ORDER BY EAN,Supplier');$q->execute([$uid]);return $q->fetchAll(PDO::FETCH_ASSOC);
}
function basket_revision(PDO $pdo,int $uid): string {
    $q=$pdo->prepare('SELECT revision FROM tblportalbasketstate WHERE user_id=? FOR UPDATE');$q->execute([$uid]);return (string)$q->fetchColumn();
}
function basket_bump(PDO $pdo,int $uid): void {
    $q=$pdo->prepare('UPDATE tblportalbasketstate SET revision=revision+1 WHERE user_id=?');$q->execute([$uid]);if($q->rowCount()!==1)throw new RuntimeException('Basket revision not updated');
}
function basket_signature(array $rows): array {
    $out=[];foreach($rows as $r){$k=trade_delivery_line_key((string)$r['EAN'],(string)$r['Supplier']);if(isset($out[$k]))throw new RuntimeException('Duplicate line');$out[$k]=[(string)$r['TyreDesc'],basket_buy_value($r['UnitBuyPrice']),basket_pence($r['UnitSellPrice']),(int)$r['Quantity'],$r['SelectedDate']??null];}ksort($out);return $out;
}
// Transfer only a currently accessible legacy session basket. Other old sessions cannot be safely attributed.
function basket_begin(PDO $pdo,int $uid): string {
    basket_require_innodb($pdo,['tblportalbasketstate','tblportalbasketline']);
    $pdo->beginTransaction();
    $q=$pdo->prepare('INSERT INTO tblportalbasketstate (user_id) VALUES (?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)');$q->execute([$uid]);
    $rev=basket_revision($pdo,$uid);
    $q=$pdo->prepare('SELECT Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity FROM tblbasket WHERE basket_id=? FOR UPDATE');$q->execute([session_id()]);$old=$q->fetchAll(PDO::FETCH_ASSOC);
    if($old){
        basket_require_innodb($pdo,['tblbasket']);
        if(basket_rows($pdo,$uid))throw new BasketConflict('An older session basket and a saved account basket both exist. Contact LTC to reconcile them; neither has been deleted.');
        $ins=$pdo->prepare('INSERT INTO tblportalbasketline (user_id,Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity,SelectedDate) VALUES (?,?,?,?,?,?,?,?)');
        foreach($old as &$r){$r['SelectedDate']=$_SESSION['trade_selected_dates'][trade_delivery_line_key($r['EAN'],$r['Supplier'])]??null;if((int)$r['Quantity']<1||(int)$r['Quantity']>99)throw new BasketConflict('Old basket contains an invalid quantity. Contact LTC.');$ins->execute([$uid,$r['Supplier'],$r['EAN'],$r['TyreDesc'],$r['UnitBuyPrice'],$r['UnitSellPrice'],$r['Quantity'],$r['SelectedDate']]);}unset($r);
        if(basket_signature($old)!==basket_signature(basket_rows($pdo,$uid)))throw new RuntimeException('Legacy basket transfer verification failed');
        $q=$pdo->prepare('DELETE FROM tblbasket WHERE basket_id=?');$q->execute([session_id()]);if($q->rowCount()!==count($old))throw new RuntimeException('Legacy basket transfer count mismatch');
        basket_bump($pdo,$uid);$rev=basket_revision($pdo,$uid);
    }
    return $rev;
}
function basket_assert_revision(array $line,string $revision): void {
    if(($line['revision']??null)!==$revision)throw new BasketConflict('Basket changed in another tab or device. Reload the basket.');
}
function basket_fail(PDO $pdo,Throwable $e,string $fallback): void {
    if($pdo->inTransaction())$pdo->rollBack();
    if($e instanceof BasketConflict)trade_error($e->getMessage(),$e->status);
    error_log('LTC basket failure: '.get_class($e));trade_error($fallback,500);
}
function basket_count(PDO $pdo): int {
    $uid=basket_user_id();
    try{basket_begin($pdo,$uid);$q=$pdo->prepare('SELECT COALESCE(SUM(Quantity),0) FROM tblportalbasketline WHERE user_id=?');$q->execute([$uid]);$n=(int)$q->fetchColumn();$pdo->commit();return $n;}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function basket_pence($v): int {
    $s=(string)$v;if(strpos($s,'.')!==false)$s=rtrim(rtrim($s,'0'),'.');if(!preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/D',$s))throw new RuntimeException('Invalid monetary value');
    $p=explode('.',$s);return (int)$p[0]*100+(int)str_pad($p[1]??'',2,'0');
}
function basket_buy_value($v): string {
    $s=(string)$v;if(strpos($s,'.')!==false)$s=rtrim(rtrim($s,'0'),'.');if(!preg_match('/\A\d{1,12}(?:\.\d{1,4})?\z/D',$s))throw new RuntimeException('Invalid buy price precision');
    $p=explode('.',$s);return ltrim($p[0],'0').'.'.str_pad($p[1]??'',4,'0');
}
function basket_decimal(int $p): string {return intdiv($p,100).'.'.str_pad((string)($p%100),2,'0',STR_PAD_LEFT);}
function basket_totals(array $lines): array {
    $sub=0;$qty=0;foreach($lines as $r){$q=(int)$r['Quantity'];$p=basket_pence($r['UnitSellPrice']);if($q<1||$q>99||$p<=0)throw new RuntimeException('Invalid order line');$qty+=$q;$sub+=$q*$p;}
    $vat=intdiv($sub+2,5);return ['quantity'=>$qty,'subtotal'=>$sub,'vat'=>$vat,'total'=>$sub+$vat];
}
