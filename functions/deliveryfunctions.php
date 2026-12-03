<?php
/**
 * Supplier delivery calculations for the Trade site.
 * Supplier identity is operational data and must not be exposed to customers.
 */

function trade_delivery_estimate(PDO $pdo, string $supplier, ?DateTimeImmutable $now = null, bool $tradeOnly = true): ?array
{
    $tz = new DateTimeZone('Europe/London');
    $now = $now ? $now->setTimezone($tz) : new DateTimeImmutable('now', $tz);
    $orderDay = (int)$now->format('N');

    $stmt = $pdo->prepare(
        'SELECT r.CutoffTime, r.BeforeCutoffDeliveryDays, r.AfterCutoffDeliveryDays,
                COALESCE(u.ProcessingBufferMinutes, 0) AS ProcessingBufferMinutes
           FROM tblsupplierdeliveryrules r
           JOIN tbltyredataupdates u ON u.Supplier = r.Supplier
          WHERE r.Supplier = ? AND r.OrderDay = ? AND u.Active = 1' . ($tradeOnly ? ' AND u.TradeEnabled = 1' : '') . '
          LIMIT 1'
    );
    $stmt->execute([$supplier, $orderDay]);
    $rule = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$rule) return null;

    return trade_delivery_from_rule($rule, $now);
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

/** Calendar horizon; next working day means next Mon–Fri, not a holiday calendar. */
function trade_delivery_matches(?array $delivery, string $availability, DateTimeImmutable $now): bool
{
    if ($availability === '' || $availability === 'all') return true;
    if (!$delivery) return false;
    $day = $now->setTimezone(new DateTimeZone('Europe/London'))->setTime(0, 0);
    if ($availability === 'tomorrow') $day = $day->modify('+1 day');
    elseif ($availability === 'next') {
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
