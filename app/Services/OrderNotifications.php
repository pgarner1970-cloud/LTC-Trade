<?php
namespace App\Services;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** Post-commit notifications only. Never changes an order or sends historical batches. */
final class OrderNotifications {
    public static function recipients(string $raw): array {
        if (trim($raw)==='') return [];
        $out=[];
        foreach (explode(',', $raw) as $item) {
            $email=trim($item);
            if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254 || preg_match('/[\r\n]/',$email)) throw new RuntimeException('Invalid staff alert recipient.');
            $out[strtolower($email)]=$email;
        }
        if(count($out)>10) throw new RuntimeException('Too many staff alert recipients.');
        return array_values($out);
    }
    public static function customerEnabled(): bool {return getenv('PORTAL_CUSTOMER_STATUS_EMAILS')==='1';}
    public static function forward(string $from,string $to): bool {
        return ($from==='Open' && $to==='In-Progress') || ($from==='In-Progress' && $to==='Complete');
    }
    public static function h($value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    public static function message(int $id,string $kind,string $status='',int $quantity=0): array {
        require_once __DIR__.'/../../functions/email_template.php';
        if($kind==='staff_new') {
            $title='New Trade order #'.$id;
            $intro='A new Trade order has been received. Please review it in the Staff Portal.';
            $detail='<p><strong>Order number:</strong> #'.$id.'<br><strong>Tyres:</strong> '.$quantity.'</p>';
            $url='https://tradeconnect.tyres4sale.com/staff-orders.php?stage=Open&amp;q='.$id;
            $label='View staff orders';
        } else {
            if(!in_array($status,['In-Progress','Complete'],true))throw new RuntimeException('Invalid customer notification status.');
            $title='Order #'.$id.' update';
            $intro=$status==='Complete'?'Your order has been marked complete by LTC.':'LTC is now processing your order.';
            $detail='<p><strong>Order number:</strong> #'.$id.'<br><strong>Status:</strong> '.self::h($status==='Complete'?'Complete':'In progress').'</p>';
            $url='https://trade.tyres4sale.com/index.php';$label='View your orders';
        }
        $html='<div style="text-align:left;background:#0b438a;color:#fff;padding:18px 20px;border-bottom:4px solid #ffd200;"><h1 style="font-size:22px;margin:0;">'.self::h($title).'</h1></div>'
            .'<div style="padding:16px 20px;text-align:left;"><p>'.self::h($intro).'</p>'.$detail.'<p><a href="'.$url.'" style="background:#0b438a;color:#fff;text-decoration:none;padding:11px 16px;display:inline-block;border-radius:5px;">'.$label.'</a></p><p style="font-size:12px;color:#536981;">Automated notification. Please do not reply.</p></div>';
        return [$title,\email_wrap_html($html)];
    }
    /** Durable claim before transport. An ambiguous/crashed attempt is not silently retried. */
    public static function sendOnce(PDO $pdo,int $id,string $kind,string $event,string $recipient,array $message,?callable $transport=null): string {
        if($pdo->inTransaction())throw new RuntimeException('Notifications require a committed order.');
        if(!filter_var($recipient,FILTER_VALIDATE_EMAIL))throw new RuntimeException('Invalid email recipient.');
        $key=hash('sha256',strtolower($recipient));
        try {
            $q=$pdo->prepare("INSERT INTO tblportalordernotification (order_id,event_key,kind,recipient_hash,state) VALUES (?,?,?,?,'sending')");
            $q->execute([$id,$event,$kind,$key]);
        } catch(PDOException $e) {
            if((int)($e->errorInfo[1]??0)===1062) return 'already recorded';
            throw $e;
        }
        $audit=$pdo->lastInsertId();
        $ok=false;
        try {
            $headers=\email_headers('no-reply@tyres4sale.com');
            $ok=$transport!==null ? (bool)$transport($recipient,$message[0],$message[1],$headers) : @mail($recipient,$message[0],$message[1],$headers);
        } catch(Throwable $e) {error_log('LTC notification transport failed for order #'.$id);}
        $state=$ok?'accepted':'failed';
        $q=$pdo->prepare("UPDATE tblportalordernotification SET state=?,finished_at=CURRENT_TIMESTAMP WHERE id=? AND state='sending'");$q->execute([$state,$audit]);
        $q=$pdo->prepare('SELECT state FROM tblportalordernotification WHERE id=?');$q->execute([$audit]);
        if($q->fetchColumn()!==$state)throw new RuntimeException('Notification outcome not verified.');
        return $state;
    }
    /** Called only for a newly committed checkout, never on a duplicate receipt response. */
    public static function newOrder(PDO $pdo,int $id): void {
        $recipients=self::recipients((string)getenv('PORTAL_STAFF_ORDER_ALERT_EMAILS'));
        if(!$recipients)return;
        $q=$pdo->prepare('SELECT h.order_quantity FROM tblOrderHdr h INNER JOIN tblportalcheckoutreceipt r ON r.order_id=h.order_id WHERE h.order_id=?');$q->execute([$id]);
        $qty=$q->fetchColumn();if($qty===false)throw new RuntimeException('Committed order not found.');
        $msg=self::message($id,'staff_new','',(int)$qty);
        foreach($recipients as $recipient) {
            try {self::sendOnce($pdo,$id,'staff_new','new',$recipient,$msg);}catch(Throwable $e){error_log('LTC staff notification not confirmed for order #'.$id);}
        }
    }
    /** Only portal-originated orders with a verified matching account ID can receive status mail. */
    public static function status(PDO $pdo,int $id,string $auditId,string $from,string $to): string {
        if(!self::customerEnabled() || !self::forward($from,$to))return 'disabled';
        $q=$pdo->prepare("SELECT u.email FROM tblportalorderstatusaudit a INNER JOIN tblOrderHdr h ON h.order_id=a.order_id INNER JOIN tblportalcheckoutreceipt r ON r.order_id=h.order_id INNER JOIN tblusers u ON u.id=r.user_id AND BINARY u.username=BINARY h.order_user INNER JOIN tblportaluseraccess p ON p.user_id=u.id WHERE a.id=? AND a.order_id=? AND a.previous_status=? AND a.new_status=? AND h.order_processed=? AND a.id=(SELECT MAX(a2.id) FROM tblportalorderstatusaudit a2 WHERE a2.order_id=h.order_id) AND u.usertype='T' AND p.role_code='trade_customer' AND p.account_status='active' AND (u.otp_code IS NULL OR u.otp_code='') AND (u.verification_token_hash IS NULL OR u.verification_token_hash='')");
        $q->execute([$auditId,$id,$from,$to,$to]);$email=$q->fetchColumn();
        if(!$email || !filter_var($email,FILTER_VALIDATE_EMAIL))return 'not eligible';
        return self::sendOnce($pdo,$id,'customer_status','status:'.$auditId,$email,self::message($id,'customer_status',$to));
    }
    public static function health(PDO $pdo): array {
        try {
            $config=self::recipients((string)getenv('PORTAL_STAFF_ORDER_ALERT_EMAILS'));
            $staff=count($config)>0?'Enabled ('.count($config).' recipient'.(count($config)===1?'':'s').')':'Disabled';
        }catch(Throwable $e){$staff='Invalid recipient configuration';}
        $q=$pdo->query("SELECT order_id,kind,state,created_at FROM tblportalordernotification WHERE state='failed' OR (state='sending' AND created_at<CURRENT_TIMESTAMP - INTERVAL 5 MINUTE) ORDER BY id DESC LIMIT 20");
        return ['staff'=>$staff,'customer'=>self::customerEnabled()?'Enabled':'Disabled','issues'=>$q->fetchAll(PDO::FETCH_ASSOC)];
    }
}
