<?php
/**
 * Supplier delivery calculations for the Trade site.
 * Supplier identity is operational data and must not be exposed to customers.
 */

require_once __DIR__.'/deliverycalendar.php';
function trade_delivery_estimate(PDO $pdo, string $supplier, ?DateTimeImmutable $now = null, bool $tradeOnly = true): ?array
{
    $tz = new DateTimeZone('Europe/London');
    $now = $now ? $now->setTimezone($tz) : new DateTimeImmutable('now', $tz);
    $q=$pdo->prepare('SELECT COALESCE(ProcessingBufferMinutes,0) FROM tbltyredataupdates WHERE Supplier=? AND Active=1'.($tradeOnly?' AND TradeEnabled=1':''));
    $q->execute([$supplier]);$buffer=$q->fetchColumn();if($buffer===false)return null;
    $q=$pdo->prepare('SELECT OrderDay,CutoffTime,BeforeCutoffDeliveryDays,AfterCutoffDeliveryDays FROM tblsupplierdeliveryrules WHERE Supplier=?');
    $q->execute([$supplier]);$rules=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$rules[(int)$r['OrderDay']]=$r;
    // Missing calendar migration is an error, not an excuse to silently ignore closures.
    $calendar=delivery_calendar_load($pdo,$supplier,$now);
    return delivery_calendar_estimate($rules,$calendar,$supplier,(int)$buffer,$now);
}

/** Calculate against the existing calendar-day rules, using London local time. */
function trade_delivery_from_rule(array $rule, DateTimeImmutable $now): ?array
{
    $tz = new DateTimeZone('Europe/London');
    $now = $now->setTimezone($tz);
    $cutoff = $rule['CutoffTime'];
    if ($cutoff !== null && $cutoff !== '' && !preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/D', (string)$cutoff)) return null;
    $before = true;
    $effectiveCutoff = null;

    if ($cutoff !== null && $cutoff !== '') {
        $effectiveCutoff = new DateTimeImmutable($now->format('Y-m-d') . ' ' . $cutoff, $tz);
        $buffer = max(0, (int)$rule['ProcessingBufferMinutes']);
        if ($buffer > 0) {
            $effectiveCutoff = $effectiveCutoff->modify('-' . $buffer . ' minutes');
        }
        $before = $now < $effectiveCutoff;
    }

    $days = $before
        ? (int)$rule['BeforeCutoffDeliveryDays']
        : (($rule['AfterCutoffDeliveryDays'] === null) ? null : (int)$rule['AfterCutoffDeliveryDays']);

    if ($days === null) return null;

    $deliveryDate = $now->setTime(0, 0)->modify('+' . $days . ' days');
    $today = $now->setTime(0, 0);
    $tomorrow = $today->modify('+1 day');

    if ($deliveryDate == $today) {
        $label = 'Today';
    } elseif ($deliveryDate == $tomorrow) {
        $label = 'Tomorrow';
    } else {
        $label = $deliveryDate->format('D j M');
    }

    return [
        'date' => $deliveryDate->format('Y-m-d'),
        'label' => $label,
        'effective_cutoff' => $effectiveCutoff ? $effectiveCutoff->format('H:i') : null,
    ];
}

/** Next working day excludes globally closed delivery dates. */
function trade_delivery_matches(?array $delivery, string $availability, DateTimeImmutable $now): bool
{
    if ($availability === '' || $availability === 'all') return true;
    if (!$delivery) return false;
    $day = $now->setTimezone(new DateTimeZone('Europe/London'))->setTime(0, 0);
    if ($availability === 'tomorrow') $day = $day->modify('+1 day');
    elseif ($availability === 'next') {
        if(array_key_exists('next_working_day',$delivery))return $delivery['next_working_day']!==null && $delivery['date'] <= $delivery['next_working_day'];
        do { $day = $day->modify('+1 day'); } while ((int)$day->format('N') > 5);
    } elseif ($availability !== 'today') return false;
    return $delivery['date'] <= $day->format('Y-m-d');
}
function trade_delivery_label(?array $delivery): string {
    if (!$delivery) return 'Confirm delivery';
    return in_array($delivery['label'], ['Today','Tomorrow'], true)
        ? $delivery['label'].' · '.(new DateTimeImmutable($delivery['date']))->format('D j M')
        : $delivery['label'];
}
/** Session-only key: never send the supplier or the key to a customer. */
function trade_delivery_line_key(string $ean, string $source): string {
    return hash('sha256', json_encode([$ean,$source]));
}
function trade_checkout_line(array $row, array $delivery): array {
    return ['quantity'=>(int)$row['Quantity'], 'price'=>number_format((float)$row['UnitSellPrice'],2,'.',''), 'date'=>$delivery['date']];
}
function trade_checkout_matches(array $expected, array $actual): bool {
    ksort($expected); ksort($actual); return $expected === $actual;
}
