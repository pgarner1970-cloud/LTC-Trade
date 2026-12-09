<?php
namespace App\Services;
use PDO;
/** Read-only staff dashboard and order alert queries. */
final class OrderAlerts {
    public static function purchasing(PDO $pdo): array {
        return $pdo->query("SELECT ln.Supplier, ln.EAN, ln.TyreDesc, ln.UnitBuyPrice, SUM(ln.Quantity) AS Qty
        FROM tblOrderLines ln INNER JOIN tblOrderHdr hd ON ln.order_id = hd.order_id
        WHERE hd.order_processed = 'Open'
        GROUP BY ln.Supplier, ln.EAN, ln.TyreDesc, ln.UnitBuyPrice
        ORDER BY ln.Supplier, ln.TyreDesc, ln.EAN, ln.UnitBuyPrice")->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function snapshot(PDO $pdo,bool $dashboard): array {
        $counts=StaffOrders::counts($pdo);
        // A recent window detects concurrent commits arriving out of ID order; no history replay.
        $ids=array_map('intval',$pdo->query('SELECT order_id FROM tblOrderHdr ORDER BY order_id DESC LIMIT 100')->fetchAll(PDO::FETCH_COLUMN));
        $out=['counts'=>$counts,'recent'=>$ids];
        if($dashboard) {
            $lines=self::purchasing($pdo);
            $out['purchasing']=$lines;
            $out['qty']=array_sum(array_map(static function($r){return (int)$r['Qty'];},$lines));
            try {$out['mail']=OrderNotifications::health($pdo);}catch(\Throwable $e){$out['mail']=null;}
        }
        return $out;
    }
}
