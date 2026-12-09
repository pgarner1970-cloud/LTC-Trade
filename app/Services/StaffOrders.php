<?php
namespace App\Services;

use PDO;
use RuntimeException;
use InvalidArgumentException;
use Throwable;

/** Staff-only order workflow; legacy order statuses and financial data are retained. */
final class StaffOrders {
    public const STAGES = ['Open', 'In-Progress', 'Complete'];
    public static function canCorrect(string $role): bool {
        return in_array($role, ['system_admin','ltc_manager'], true);
    }
    public static function next(string $stage): ?string {
        $i = array_search($stage, self::STAGES, true);
        return $i === false ? null : (self::STAGES[$i + 1] ?? null);
    }
    public static function previous(string $stage): ?string {
        $i = array_search($stage, self::STAGES, true);
        return $i === false || $i === 0 ? null : self::STAGES[$i - 1];
    }
    public static function allowed(string $role, string $from, string $to): bool {
        if (!in_array($role, ['system_admin','ltc_manager','ltc_staff'], true)) return false;
        return self::next($from) === $to || (self::canCorrect($role) && self::previous($from) === $to);
    }
    public static function counts(PDO $pdo): array {
        $counts = array_fill_keys(self::STAGES, 0);
        foreach ($pdo->query('SELECT order_processed, COUNT(*) AS n FROM tblOrderHdr GROUP BY order_processed')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($counts[$r['order_processed']])) $counts[$r['order_processed']] = (int)$r['n'];
        }
        return $counts;
    }
    public static function auditReady(PDO $pdo): bool {
        try {
            $q = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('tblOrderHdr','tblportalorderstatusaudit')");
            $engines = $q->fetchAll(PDO::FETCH_KEY_PAIR);
            return strcasecmp($engines['tblOrderHdr'] ?? '', 'InnoDB') === 0 && strcasecmp($engines['tblportalorderstatusaudit'] ?? '', 'InnoDB') === 0;
        } catch (Throwable $e) { return false; }
    }
    public static function listing(PDO $pdo, string $stage, string $search, int $page, bool $auditReady): array {
        if (!in_array($stage, self::STAGES, true)) throw new InvalidArgumentException('Invalid order stage.');
        $where = 'h.order_processed=?'; $params = [$stage];
        if ($search !== '') {
            $where .= ' AND (LOCATE(?, CAST(h.order_id AS CHAR))>0 OR LOCATE(?, h.order_user)>0 OR LOCATE(?, h.order_name)>0 OR LOCATE(?, h.order_ref)>0)';
            $params = array_merge($params, array_fill(0, 4, $search));
        }
        $q = $pdo->prepare('SELECT COUNT(*) FROM tblOrderHdr h WHERE '.$where); $q->execute($params);
        $total = (int)$q->fetchColumn(); $pages = max(1, (int)ceil($total/25)); $page = max(1,min($page,$pages)); $offset = ($page-1)*25;
        $revision = $auditReady ? '(SELECT COALESCE(MAX(a.id),0) FROM tblportalorderstatusaudit a WHERE a.order_id=h.order_id)' : '0';
        $q = $pdo->prepare('SELECT h.order_id,h.order_date,h.order_user,h.order_processed,h.order_name,h.order_ref,h.order_notes,h.order_quantity,h.order_value,'.$revision.' AS revision FROM tblOrderHdr h WHERE '.$where.' ORDER BY h.order_id DESC LIMIT 25 OFFSET '.$offset);
        $q->execute($params); $orders = $q->fetchAll(PDO::FETCH_ASSOC); $lines = [];
        if ($orders) {
            $ids = array_column($orders,'order_id');
            $q = $pdo->prepare('SELECT l.order_id,l.Supplier,l.EAN,l.TyreDesc,l.UnitBuyPrice,l.UnitSellPrice,l.Quantity,d.delivery_date FROM tblOrderLines l LEFT JOIN tblportalorderdelivery d ON d.order_id=l.order_id AND BINARY d.Supplier=BINARY l.Supplier AND BINARY d.EAN=BINARY l.EAN WHERE l.order_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY l.order_id,l.Supplier,l.EAN');
            $q->execute($ids);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $lines[$r['order_id']][]=$r;
        }
        return ['orders'=>$orders,'lines'=>$lines,'total'=>$total,'page'=>$page,'pages'=>$pages];
    }
    public static function history(PDO $pdo, int $id): array {
        $q=$pdo->prepare('SELECT actor_name,previous_status,new_status,created_at FROM tblportalorderstatusaudit WHERE order_id=? ORDER BY id DESC LIMIT 20');
        $q->execute([$id]); return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function change(PDO $pdo, array $actor, int $id, string $from, string $to, string $revision): string {
        if ($id<1 || !preg_match('/\A[0-9]{1,20}\z/D',$revision) || !self::allowed($actor['role_code'] ?? '',$from,$to)) throw new InvalidArgumentException('This status change is not permitted.');
        if (!self::auditReady($pdo)) throw new RuntimeException('Order updates are unavailable.');
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare('SELECT order_processed FROM tblOrderHdr WHERE order_id=? FOR UPDATE'); $q->execute([$id]);
            if ($q->fetchColumn() !== $from) throw new InvalidArgumentException('The order has changed. Refresh and review it before updating.');
            // Locking read avoids a stale snapshot after waiting on the header lock.
            $q=$pdo->prepare('SELECT id FROM tblportalorderstatusaudit WHERE order_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE'); $q->execute([$id]);
            if ((string)($q->fetchColumn() ?: '0') !== $revision) throw new InvalidArgumentException('The order has changed. Refresh and review it before updating.');
            $q=$pdo->prepare('UPDATE tblOrderHdr SET order_processed=? WHERE order_id=? AND order_processed=?'); $q->execute([$to,$id,$from]);
            if ($q->rowCount() !== 1) throw new RuntimeException('Status update not confirmed.');
            $q=$pdo->prepare('INSERT INTO tblportalorderstatusaudit (order_id,actor_user_id,actor_name,previous_status,new_status) VALUES (?,?,?,?,?)');
            $q->execute([$id,(int)$actor['id'],$actor['username'],$from,$to]); $auditId=$pdo->lastInsertId();
            $q=$pdo->prepare('SELECT order_processed FROM tblOrderHdr WHERE order_id=?'); $q->execute([$id]);
            if ($q->fetchColumn() !== $to) throw new RuntimeException('Status verification failed.');
            $q=$pdo->prepare('SELECT order_id,actor_user_id,actor_name,previous_status,new_status FROM tblportalorderstatusaudit WHERE id=?'); $q->execute([$auditId]); $r=$q->fetch(PDO::FETCH_ASSOC);
            if (!$r || (int)$r['order_id']!==$id || (int)$r['actor_user_id']!==(int)$actor['id'] || $r['actor_name']!==$actor['username'] || $r['previous_status']!==$from || $r['new_status']!==$to) throw new RuntimeException('Audit verification failed.');
            $pdo->commit();
            return (string)$auditId;
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
}
