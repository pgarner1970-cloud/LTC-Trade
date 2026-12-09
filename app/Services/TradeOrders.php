<?php
// Customer order history and reorder planning. Internal plans must never be sent to the browser.
require_once __DIR__.'/PricingService.php';
require_once __DIR__.'/TradeOfferSelection.php';
require_once __DIR__.'/../../functions/accountbasket.php';

final class TradeOrders {
    const STAGES = ['Open'=>'Received','In-Progress'=>'In progress','Complete'=>'Complete'];
    const OWN = 'h.order_user=? AND (r.order_id IS NULL OR r.user_id=?)';
    const JOIN_RECEIPT = ' LEFT JOIN tblportalcheckoutreceipt r ON r.order_id=h.order_id ';
    public static function listing(PDO $pdo,array $user,string $search,string $stage,int $page): array {
        $where=self::OWN; $args=[$user['username'],(int)$user['id']];
        if(isset(self::STAGES[$stage])){$where.=' AND h.order_processed=?';$args[]=$stage;}
        if($search!==''){
            $where.=' AND (LOCATE(?,CAST(h.order_id AS CHAR))>0 OR LOCATE(?,h.order_ref)>0 OR LOCATE(?,REPLACE(h.order_ref,\' \',\'\'))>0)';
            $orderSearch=ltrim($search,'#');array_push($args,$orderSearch!==''?$orderSearch:$search,$search,str_replace(' ','',$search));
        }
        $q=$pdo->prepare('SELECT COUNT(*) FROM tblOrderHdr h'.self::JOIN_RECEIPT.' WHERE '.$where);$q->execute($args);$total=(int)$q->fetchColumn();
        $pages=max(1,(int)ceil($total/20));$page=max(1,min($pages,$page));$offset=($page-1)*20;
        $q=$pdo->prepare('SELECT h.order_id,h.order_date,h.order_ref,h.order_name,h.order_quantity,h.order_value,h.order_processed,r.subtotal_pence,r.vat_pence FROM tblOrderHdr h'.self::JOIN_RECEIPT.' WHERE '.$where.' ORDER BY h.order_id DESC LIMIT 20 OFFSET '.$offset);$q->execute($args);
        return ['orders'=>$q->fetchAll(PDO::FETCH_ASSOC),'total'=>$total,'page'=>$page,'pages'=>$pages];
    }
    public static function header(PDO $pdo,array $user,int $id): ?array {
        $q=$pdo->prepare('SELECT h.order_id,h.order_date,h.order_name,h.order_ref,h.order_notes,h.order_quantity,h.order_value,h.order_processed,r.subtotal_pence,r.vat_pence FROM tblOrderHdr h'.self::JOIN_RECEIPT.' WHERE h.order_id=? AND '.self::OWN);$q->execute([$id,$user['username'],(int)$user['id']]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    public static function lines(PDO $pdo,array $user,int $id): array {
        $q=$pdo->prepare('SELECT l.EAN,l.TyreDesc,l.UnitSellPrice,l.Quantity,d.delivery_date FROM tblOrderLines l JOIN tblOrderHdr h ON h.order_id=l.order_id'.self::JOIN_RECEIPT.' LEFT JOIN tblportalorderdelivery d ON d.order_id=l.order_id AND BINARY d.Supplier=BINARY l.Supplier AND BINARY d.EAN=BINARY l.EAN WHERE h.order_id=? AND '.self::OWN.' ORDER BY l.EAN,l.TyreDesc,l.UnitSellPrice,l.Quantity');
        $q->execute([$id,$user['username'],(int)$user['id']]);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function grouped(array $lines): array {
        $groups=[];
        foreach($lines as $l){
            $ean=trim((string)$l['EAN']);$key='ean:'.strtoupper($ean);
            if(!isset($groups[$key]))$groups[$key]=['ean'=>$ean,'desc'=>(string)$l['TyreDesc'],'qty'=>0,'oldTotal'=>0,'valid'=>$ean!==''];
            $qty=(int)$l['Quantity'];$groups[$key]['qty']+=$qty;
            if($qty<1||$qty>99)$groups[$key]['valid']=false;
            $groups[$key]['oldTotal']+=max(0,$qty)*basket_pence($l['UnitSellPrice']);
        } ksort($groups);return $groups;
    }
    // Match Smart Search policy: eligible quantity and delivery first, LTC first, then cheapest.
    public static function choose(array $eligible,array $existing,int $qty): ?array {
        if($qty<1||$qty>99||count($existing)>1)return null;
        $old=$existing[0]??null;
        $new=$qty+(int)($old['Quantity']??0);
        $eligible=array_values(array_filter($eligible,static fn($row)=>$new<=99 && $new<=(int)$row['Stock']));
        $best=\App\Services\TradeOfferSelection::select($eligible)[0]??null;
        if($old && $best && ((string)$old['Supplier']!==(string)$best['Supplier'] || (string)$old['EAN']!==(string)$best['EAN'] || basket_pence($old['UnitSellPrice'])!==basket_pence($best['UnitTrade']) || ($old['SelectedDate']!==null && $old['SelectedDate']!==$best['delivery']['date'])))return null;
        return $best;
    }
    public static function plan(PDO $pdo,array $user,int $id,array $basket): array {
        if(!self::header($pdo,$user,$id))throw new BasketConflict('Order not found.',404);
        $groups=self::grouped(self::lines($pdo,$user,$id));$snapshot=\App\Services\PricingService::snapshot($pdo,(int)$user['id']);$now=new DateTimeImmutable('now',new DateTimeZone('Europe/London'));
        $byEan=[];foreach($basket as $b)$byEan['ean:'.strtoupper(trim((string)$b['EAN']))][]=$b;
        $q=$pdo->prepare('SELECT t.EAN,t.Supplier,t.TyreDesc,t.Stock,t.UnitBuyPrice,'.\App\Services\PricingService::selectPrice($snapshot).' FROM tbltyredata t'.\App\Services\PricingService::rimJoin($snapshot).' JOIN tbltyredataupdates u ON u.Supplier=t.Supplier WHERE t.EAN=? AND t.Stock>0 AND t.UnitBuyPrice>0 AND u.Active=1 AND u.TradeEnabled=1 ORDER BY t.Supplier LIMIT 101');
        $delivery=[];$plan=[];
        foreach($groups as $key=>$g){
            $old=$byEan[$key]??[];$entry=['desc'=>$g['desc'],'qty'=>$g['qty'],'oldTotal'=>$g['oldTotal'],'offer'=>null,'reason'=>'Not available for the requested quantity and delivery.'];
            if(!$g['valid']||$g['qty']>99){$entry['reason']='Invalid or unsupported historical quantity. Search for this tyre instead.';}
            else {
                $q->execute([$g['ean']]);$raw=$q->fetchAll(PDO::FETCH_ASSOC);
                if(count($raw)>100)throw new RuntimeException('Ambiguous current stock.');
                $eligible=[];
                foreach(\App\Services\PricingService::priceRows($snapshot,$raw) as $row){
                    // Never substitute a different EAN or expose an alternative source.
                    if(strtoupper(trim((string)$row['EAN']))!==strtoupper($g['ean']))continue;
                    $src=(string)$row['Supplier'];if(!array_key_exists($src,$delivery))$delivery[$src]=trade_delivery_estimate($pdo,$src,$now);
                    if(!$delivery[$src])continue;$row['delivery']=$delivery[$src];$eligible[]=$row;
                }
                $selected=self::choose($eligible,$old,$g['qty']);
                if($selected){
                    $entry['offer']=['Supplier'=>(string)$selected['Supplier'],'EAN'=>(string)$selected['EAN'],'TyreDesc'=>(string)$selected['TyreDesc'],'UnitBuyPrice'=>basket_buy_value($selected['UnitBuyPrice']),'UnitSellPrice'=>basket_decimal(basket_pence($selected['UnitTrade'])),'Quantity'=>$g['qty']+(int)($old[0]['Quantity']??0),'SelectedDate'=>$selected['delivery']['date']];
                    // Keep canonical numeric buy value valid for the existing basket helpers.
                    if($entry['offer']['UnitBuyPrice'][0]==='.')$entry['offer']['UnitBuyPrice']='0'.$entry['offer']['UnitBuyPrice'];
                    $entry['reason']='';
                }elseif($old){$entry['reason']='Existing basket line conflicts with this reorder. Review your basket first.';}
            }$plan[$key]=$entry;
        }return $plan;
    }
    public static function available(array $plan): array {return array_filter($plan,static fn($p)=>$p['offer']!==null);}
    public static function apply(PDO $pdo,int $uid,array $before,array $plan): int {
        $expected=[];foreach($before as $r)$expected[trade_delivery_line_key($r['EAN'],$r['Supplier'])]=$r;
        $q=$pdo->prepare('INSERT INTO tblportalbasketline (user_id,Supplier,EAN,TyreDesc,UnitBuyPrice,UnitSellPrice,Quantity,SelectedDate) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE TyreDesc=VALUES(TyreDesc),UnitBuyPrice=VALUES(UnitBuyPrice),UnitSellPrice=VALUES(UnitSellPrice),Quantity=VALUES(Quantity),SelectedDate=VALUES(SelectedDate)');$n=0;
        foreach(self::available($plan) as $p){$r=$p['offer'];$q->execute([$uid,$r['Supplier'],$r['EAN'],$r['TyreDesc'],$r['UnitBuyPrice'],$r['UnitSellPrice'],$r['Quantity'],$r['SelectedDate']]);$expected[trade_delivery_line_key($r['EAN'],$r['Supplier'])]=$r;$n+=$p['qty'];}
        if(!$n||basket_signature(array_values($expected))!==basket_signature(basket_rows($pdo,$uid)))throw new RuntimeException('Reorder write verification failed.');
        basket_bump($pdo,$uid);return $n;
    }
}
