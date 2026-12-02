<?php
declare(strict_types=1);
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
require_once __DIR__.'/PricingPreview.php';
/** Customer display pricing, independent of LTC Trade and legacy retail configuration. */
final class CustomerPricing {
    public static function fromForm(string $method,string $value): array {
        if(!in_array($method,['fixed','percentage'],true)) throw new InvalidArgumentException('Choose a fixed amount or percentage.');
        return ['method'=>$method,'markup_value'=>PricingPreview::amount(trim($value),100000)];
    }
    public static function load(PDO $pdo,int $userId): ?array {
        $q=$pdo->prepare('SELECT method,markup_value FROM tblportalgarageretail WHERE user_id=?');$q->execute([$userId]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)return null;
        if(!in_array($r['method'],['fixed','percentage'],true)||!preg_match('/\A[0-9]{1,6}\z/D',(string)$r['markup_value'])||(int)$r['markup_value']>100000)throw new RuntimeException('Invalid retail markup.');
        return ['method'=>$r['method'],'markup_value'=>(int)$r['markup_value']];
    }
    public static function garageQuote(string $trade,array $rule): string {
        $cost=PricingPreview::amount($trade);
        $method=$rule['method'];$n=$rule['markup_value'];
        if(!in_array($method,['fixed','percentage'],true)||!is_int($n)||$n<0||$n>100000)throw new InvalidArgumentException('Invalid retail markup.');
        // Fixed uplift is VAT-inclusive; percentage is applied to the VAT-inclusive Trade price.
        $total=$method==='fixed'?intdiv($cost*120+50,100)+$n:intdiv($cost*120*(10000+$n)+500000,1000000);
        return PricingPreview::decimal($total);
    }
    public static function save(PDO $pdo,int $userId,array $rule): void {
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare("SELECT u.id FROM tblusers u JOIN tblportaluseraccess a ON a.user_id=u.id WHERE u.id=? AND u.usertype='T' AND a.role_code='trade_customer' AND a.account_status='active' AND (u.otp_code IS NULL OR u.otp_code='') AND (u.verification_token_hash IS NULL OR u.verification_token_hash='') FOR UPDATE");$q->execute([$userId]);
            if(!$q->fetchColumn())throw new RuntimeException('Account is no longer eligible.');
            $q=$pdo->prepare('INSERT INTO tblportalgarageretail (user_id,method,markup_value) VALUES (?,?,?) ON DUPLICATE KEY UPDATE method=VALUES(method),markup_value=VALUES(markup_value)');$q->execute([$userId,$rule['method'],$rule['markup_value']]);
            if(self::load($pdo,$userId)!==$rule)throw new RuntimeException('Retail markup verification failed.');
            $pdo->commit();
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function staffMarkup(PDO $pdo,string $rim): ?string {
        $q=$pdo->prepare('SELECT rimMarkupMailOrder FROM tblrim WHERE rimDesc=? LIMIT 2');$q->execute([$rim]);$rows=$q->fetchAll(PDO::FETCH_COLUMN);
        if(count($rows)!==1||!is_numeric($rows[0])||(float)$rows[0]<0)return null;
        return number_format((float)$rows[0],2,'.','');
    }
    public static function staffQuote($buy,?string $markup): ?string {
        if($markup===null||!is_numeric($buy)||(float)$buy<=0)return null;
        return PricingPreview::decimal(intdiv((PricingPreview::amount(number_format((float)$buy,2,'.',''))+PricingPreview::amount($markup))*120+50,100));
    }
}
