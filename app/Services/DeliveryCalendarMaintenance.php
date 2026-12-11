<?php
namespace App\Services;
use PDO;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
final class DeliveryCalendarMaintenance {
    public static function date($v): string {
        if(!is_string($v)||!preg_match('/\A(20[0-9]{2})-(\d{2})-(\d{2})\z/D',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))throw new InvalidArgumentException('Select a valid date.');return $v;
    }
    public static function text($v): string {
        if(!is_string($v)||strlen($v)>200||!preg_match('//u',$v)||preg_match('/[\x00-\x1F\x7F]/',$v))throw new InvalidArgumentException('Enter a reason of up to 200 bytes.');return trim($v);
    }
    private static function days($v): int {
        if(!is_string($v)||!preg_match('/\A\d{1,3}\z/D',$v)||(int)$v>255)throw new InvalidArgumentException('Lead time must be 0–255 calendar days.');return (int)$v;
    }
    public static function validate(array $p,array $suppliers): array {
        $date=self::date($p['date']??null);$scope=$p['scope']??null;$mode=$p['mode']??null;
        if(!is_string($scope)||($scope!=='ALL'&&!array_key_exists($scope,$suppliers)))throw new InvalidArgumentException('Select a supplier.');
        if(!in_array($mode,['closed','no_orders','no_delivery','open','schedule'],true))throw new InvalidArgumentException('Select an exception type.');
        $cut=null;$before=null;$after=null;
        if($mode==='schedule'){
            if($scope==='ALL')throw new InvalidArgumentException('Use a supplier-specific schedule override.');
            $before=self::days($p['before']??null);$raw=$p['cutoff']??'';
            if($raw!==''){
                if(!is_string($raw)||!preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?\z/D',$raw))throw new InvalidArgumentException('Invalid cutoff.');
                $cut=strlen($raw)===5?$raw.':00':$raw;
                $seconds=(int)substr($cut,0,2)*3600+(int)substr($cut,3,2)*60+(int)substr($cut,6,2);
                if($seconds<=(int)$suppliers[$scope]*60)throw new InvalidArgumentException('Cutoff must exceed the processing buffer.');
                if(($p['after']??'')!==''){$after=self::days($p['after']);if($after<$before)throw new InvalidArgumentException('After-cutoff lead time cannot be shorter than before-cutoff.');}
            }elseif(($p['after']??'')!=='')throw new InvalidArgumentException('Leave after-cutoff days blank when there is no cutoff.');
        }
        return ['exception_date'=>$date,'scope'=>$scope,'mode'=>$mode,'cutoff_time'=>$cut,'before_days'=>$before,'after_days'=>$after,'reason'=>self::text($p['reason']??'')];
    }
    public static function suppliers(PDO $pdo): array {
        $out=[];foreach($pdo->query('SELECT Supplier,ProcessingBufferMinutes FROM tbltyredataupdates ORDER BY Supplier')->fetchAll(PDO::FETCH_ASSOC) as $r){$s=(string)$r['Supplier'];if($s!=='ALL'&&preg_match('/\A[A-Za-z0-9_-]{1,10}\z/D',$s))$out[$s]=(int)$r['ProcessingBufferMinutes'];}return $out;
    }
    public static function ready(PDO $pdo): bool {
        $q=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('tblportaldeliverycalendar','tblportaldeliverycalendaraudit') AND ENGINE='InnoDB'");return (int)$q->fetchColumn()===2;
    }
    public static function load(PDO $pdo,string $date,string $scope,bool $lock=false): ?array {
        $q=$pdo->prepare('SELECT exception_date,scope,mode,cutoff_time,before_days,after_days,reason,revision FROM tblportaldeliverycalendar WHERE exception_date=? AND scope=?'.($lock?' FOR UPDATE':''));$q->execute([$date,$scope]);$r=$q->fetch(PDO::FETCH_ASSOC);if(!$r)return null;
        foreach(['before_days','after_days'] as $k)if($r[$k]!==null)$r[$k]=(int)$r[$k];return $r;
    }
    private static function encode(?array $r): string {return json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    private static function auth(PDO $pdo,array $actor): void {
        if(!in_array($actor['role_code']??'',['system_admin','ltc_manager'],true))throw new RuntimeException('Not authorised.');
        if(!self::ready($pdo))throw new RuntimeException('Calendar migration missing or nontransactional.');
    }
    private static function write(PDO $pdo,array $actor,string $date,string $scope,?array $old,?array $next): void {
        if($next===null){$q=$pdo->prepare('DELETE FROM tblportaldeliverycalendar WHERE exception_date=? AND scope=?');$q->execute([$date,$scope]);}
        else{
            $next['revision']=bin2hex(random_bytes(16));
            if($old===null){$q=$pdo->prepare('INSERT INTO tblportaldeliverycalendar (exception_date,scope,mode,cutoff_time,before_days,after_days,reason,revision) VALUES (?,?,?,?,?,?,?,?)');$q->execute(array_values($next));}
            else{$q=$pdo->prepare('UPDATE tblportaldeliverycalendar SET mode=?,cutoff_time=?,before_days=?,after_days=?,reason=?,revision=? WHERE exception_date=? AND scope=?');$q->execute([$next['mode'],$next['cutoff_time'],$next['before_days'],$next['after_days'],$next['reason'],$next['revision'],$date,$scope]);}
        }
        if(self::load($pdo,$date,$scope,true)!==$next)throw new RuntimeException('Calendar readback mismatch.');
        $a=self::encode($old);$b=self::encode($next);
        $q=$pdo->prepare('INSERT INTO tblportaldeliverycalendaraudit (exception_date,scope,actor_user_id,actor_name,previous_values,new_values) VALUES (?,?,?,?,?,?)');$q->execute([$date,$scope,$actor['id'],$actor['username'],$a,$b]);$id=$pdo->lastInsertId();
        $q=$pdo->prepare('SELECT exception_date,scope,actor_user_id,actor_name,previous_values,new_values FROM tblportaldeliverycalendaraudit WHERE id=?');$q->execute([$id]);$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r||$r['exception_date']!==$date||$r['scope']!==$scope||(int)$r['actor_user_id']!==(int)$actor['id']||$r['actor_name']!==$actor['username']||$r['previous_values']!==$a||$r['new_values']!==$b)throw new RuntimeException('Audit readback mismatch.');
    }
    public static function save(PDO $pdo,array $actor,string $date,string $scope,string $revision,?array $next): bool {
        self::auth($pdo,$actor);$pdo->beginTransaction();try{
            $old=self::load($pdo,$date,$scope,true);
            if(!hash_equals($old['revision']??'new',$revision))throw new InvalidArgumentException('This exception changed. Reload and review before saving.');
            if($old===null&&$next===null){$pdo->rollBack();return false;}
            $compare=$old;if($compare!==null)unset($compare['revision']);if($compare===$next){$pdo->rollBack();return false;}
            self::write($pdo,$actor,$date,$scope,$old,$next);$pdo->commit();return true;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public static function holidays($json,$year): array {
        if(!is_string($json)||strlen($json)>200000||!is_string($year)||!preg_match('/\A20\d{2}\z/D',$year))throw new InvalidArgumentException('Provide GOV.UK JSON and a valid year.');
        $data=json_decode($json,true);$events=$data['england-and-wales']['events']??null;
        if(!is_array($events)||count($events)>500)throw new InvalidArgumentException('England and Wales events not found in GOV.UK JSON.');
        $rows=[];foreach($events as $event){if(!is_array($event))throw new InvalidArgumentException('Invalid event.');$d=self::date($event['date']??null);if(substr($d,0,4)!==$year)continue;$title=self::text($event['title']??null);if($title===''||isset($rows[$d]))throw new InvalidArgumentException('Missing or duplicate holiday.');$rows[$d]=['exception_date'=>$d,'scope'=>'ALL','mode'=>'closed','cutoff_time'=>null,'before_days'=>null,'after_days'=>null,'reason'=>self::text('Bank holiday: '.$title)];}
        if(!$rows||count($rows)>30)throw new InvalidArgumentException('No valid holiday set for that year.');ksort($rows);return array_values($rows);
    }
    public static function import(PDO $pdo,array $actor,array $rows): array {
        self::auth($pdo,$actor);$pdo->beginTransaction();try{$added=0;$skipped=0;foreach($rows as $r){$d=$r['exception_date'];$old=self::load($pdo,$d,'ALL',true);if($old!==null){$skipped++;continue;}self::write($pdo,$actor,$d,'ALL',null,$r);$added++;}$pdo->commit();return [$added,$skipped];}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
}
