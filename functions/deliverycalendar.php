<?php
/** Portal-only dated overrides. No supplier details are sent to Trade clients. */
function delivery_calendar_load(PDO $pdo,string $supplier,DateTimeImmutable $now): array {
    $q=$pdo->prepare("SELECT * FROM tblportaldeliverycalendar WHERE scope IN ('ALL',?) AND exception_date BETWEEN ? AND ? ORDER BY exception_date,scope");
    $q->execute([$supplier,$now->format('Y-m-d'),$now->modify('+366 days')->format('Y-m-d')]);
    $map=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$map[$r['exception_date']][$r['scope']]=$r;return $map;
}
function delivery_calendar_mode(array $calendar,string $date,string $supplier): ?array {
    return $calendar[$date][$supplier]??$calendar[$date]['ALL']??null;
}
function delivery_calendar_blocked(?array $exception,string $kind): bool {
    return in_array($exception['mode']??'', ['closed',$kind==='orders'?'no_orders':'no_delivery'],true);
}
function delivery_calendar_next_weekday(array $calendar,DateTimeImmutable $now): ?string {
    $day=$now->setTime(0,0);
    for($i=0;$i<366;$i++){
        $day=$day->modify('+1 day');$date=$day->format('Y-m-d');
        if((int)$day->format('N')<=5&&!delivery_calendar_blocked($calendar[$date]['ALL']??null,'delivery'))return $date;
    }return null;
}
/** Only calendar exceptions cause a search forward; unchanged rules retain their old meaning. */
function delivery_calendar_estimate(array $rules,array $calendar,string $supplier,int $buffer,DateTimeImmutable $now): ?array {
    $now=$now->setTimezone(new DateTimeZone('Europe/London'));
    $base=$now->setTime(0,0);$deferred=false;$floor=null;
    for($i=0;$i<=60;$i++){
        $candidate=$i===0?$now:$base->modify('+'.$i.' days');$date=$candidate->format('Y-m-d');
        $exception=delivery_calendar_mode($calendar,$date,$supplier);
        if(delivery_calendar_blocked($exception,'orders')){$deferred=true;continue;}
        $rule=$rules[(int)$candidate->format('N')]??null;
        if(($exception['mode']??'')==='schedule'){
            $rule=['CutoffTime'=>$exception['cutoff_time'],'BeforeCutoffDeliveryDays'=>$exception['before_days'],'AfterCutoffDeliveryDays'=>$exception['after_days']];
            if($rule['CutoffTime']!==null){$c=$rule['CutoffTime'];$seconds=(int)substr($c,0,2)*3600+(int)substr($c,3,2)*60+(int)substr($c,6,2);if($seconds<=$buffer*60)return null;}
        }
        if($rule===null){if($deferred)continue;return null;}
        $rule['ProcessingBufferMinutes']=$buffer;
        $estimate=trade_delivery_from_rule($rule,$candidate);
        if(!$estimate){if($deferred)continue;return null;}
        if($floor!==null && $estimate['date']<$floor)continue;
        if(delivery_calendar_blocked(delivery_calendar_mode($calendar,$estimate['date'],$supplier),'delivery')){$floor=$estimate['date'];$deferred=true;continue;}
        // Label relative to the actual current date, never the deferred processing date.
        $estimate['label']=$estimate['date']===$base->format('Y-m-d')?'Today':($estimate['date']===$base->modify('+1 day')->format('Y-m-d')?'Tomorrow':(new DateTimeImmutable($estimate['date'],$base->getTimezone()))->format('D j M'));
        if($i>0)$estimate['effective_cutoff']=null;
        $estimate['next_working_day']=delivery_calendar_next_weekday($calendar,$now);
        return $estimate;
    }return null;
}
