<?php
/** Order confirmation layout only. PHP 7.4 compatible. No database or mail side effects. */
require_once __DIR__ . '/email_template.php';

function ltc_order_email_h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function ltc_order_email_money($value): string {
    return '£' . number_format((float)$value, 2, '.', ',');
}
function ltc_order_email_date($value): string {
    $raw = trim((string)$value);
    if ($raw === '') return 'Not recorded';
    $date = substr($raw, 0, 10);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date ? $d->format('D j M Y') : 'Not recorded';
}
function ltc_order_email_html(array $hdr, array $lines, ?array $totals): string {
    // Explicitly select only customer-facing fields. Never render an entire database row.
    $id = (int)$hdr['order_id'];
    $logo = ltc_order_email_h(email_logo_url());
    $portal = ltc_order_email_h(email_base_url() . '/index.php');
    $fields = [
        ['Order date', ltc_order_email_date($hdr['order_date'] ?? '')],
        ['Reference / PO', $hdr['order_ref'] ?? ''],
        ['Trade account', $hdr['order_user'] ?? ''],
        ['Placed by', $hdr['order_name'] ?? ''],
        ['Quantity', (int)($hdr['order_quantity'] ?? 0) . ' tyres'],
        ['Status', $hdr['order_processed'] ?? 'Open'],
    ];
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>LTC order confirmation</title></head>';
    $html .= '<body style="margin:0;padding:0;background:#edf2f8;color:#172b45;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;">';
    $html .= '<div style="display:none;max-height:0;max-width:0;overflow:hidden;opacity:0;mso-hide:all;">Thank you for your order with LTC Tyres. Order #' . $id . ' has been received.</div>';
    $html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#edf2f8"><tr><td align="center" style="padding:18px 8px;">';
    $html .= '<!--[if mso]><table role="presentation" width="660" cellspacing="0" cellpadding="0" border="0"><tr><td><![endif]-->';
    $html .= '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#ffffff" style="max-width:660px;background:#ffffff;border:1px solid #d3deeb;border-radius:12px;border-collapse:separate;">';
    $html .= '<tr><td bgcolor="#ffffff" style="padding:22px 24px 18px;border-radius:12px 12px 0 0;"><img src="'.$logo.'" alt="LTC Tyres – Your Local Tyre Centre" width="240" style="display:block;width:240px;max-width:100%;height:auto;border:0;color:#124b94;font-size:16px;font-weight:bold;"></td></tr>';
    $html .= '<tr><td bgcolor="#0b438a" style="padding:23px 24px;color:#ffffff;border-bottom:5px solid #ffd200;"><div style="font-size:11px;letter-spacing:1.5px;font-weight:bold;color:#ffe25c;">TRADE ORDER &nbsp; / &nbsp; #' . $id . '</div><h1 style="margin:5px 0 6px;font-size:27px;line-height:1.2;color:#ffffff;">Order confirmation</h1><p style="margin:0;color:#ffffff;font-size:14px;">Thank you for your order with LTC Tyres.</p></td></tr>';
    $html .= '<tr><td style="padding:22px 20px 0;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#f1f6fc" style="border:1px solid #d1dfed;border-radius:8px;">';
    $html .= '<tr><td colspan="2" bgcolor="#dceafb" style="padding:11px 14px;font-size:18px;font-weight:bold;color:#0b438a;border-radius:8px 8px 0 0;">Order #' . $id . '</td></tr>';
    for ($i=0;$i<count($fields);$i+=2) {
        $html .= '<tr>';
        foreach (array_slice($fields,$i,2) as $field) {
            $value = ltc_order_email_h($field[1]);
            if ($value === '') $value = '—';
            $html .= '<td width="50%" valign="top" style="padding:10px 14px;border-top:1px solid #dbe5f0;word-wrap:break-word;overflow-wrap:anywhere;">';
            $html .= '<div style="font-size:12px;color:#49617b;">'.ltc_order_email_h($field[0]).'</div><div style="font-size:15px;font-weight:bold;color:#172b45;">'.$value.'</div></td>';
        }
        $html .= '</tr>';
    }
    $html .= '</table></td></tr>';
    if (trim((string)($hdr['order_notes'] ?? '')) !== '') {
        $html .= '<tr><td style="padding:16px 20px 0;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#fff6d8"><tr><td style="border-left:4px solid #e8ba00;padding:12px 14px;word-wrap:break-word;overflow-wrap:anywhere;"><strong style="color:#29364c;">Delivery notes</strong><div style="margin-top:3px;">'.nl2br(ltc_order_email_h($hdr['order_notes'])).'</div></td></tr></table></td></tr>';
    }
    $html .= '<tr><td style="padding:22px 20px 0;"><h2 style="margin:0 0 10px;font-size:19px;color:#0b438a;">Your tyres</h2>';
    // Product blocks use a full-width description and a narrow monetary table, avoiding horizontal scrolling on phones.
    $html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #d3deeb;border-radius:8px;">';
    foreach ($lines as $i => $ln) {
        $qty = (int)$ln['Quantity'];
        $unit = ltc_order_email_money($ln['UnitSellPrice']);
        $line = ltc_order_email_money($ln['line_total']);
        $html .= '<tr><td style="padding:14px 13px;'.($i ? 'border-top:1px solid #d3deeb;' : '').'">';
        $html .= '<div style="font-weight:bold;font-size:15px;color:#172b45;word-wrap:break-word;overflow-wrap:anywhere;">'.ltc_order_email_h($ln['TyreDesc']).'</div>';
        $html .= '<div style="color:#536981;font-size:12px;word-break:break-all;">EAN: '.ltc_order_email_h($ln['EAN']).'</div>';
        $html .= '<div style="font-size:13px;color:#194a78;margin:6px 0 9px;"><strong>Estimated delivery:</strong> '.ltc_order_email_h(ltc_order_email_date($ln['delivery_date'] ?? '')).'</div>';
        $html .= '<table width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#edf3fa;border-collapse:collapse;font-size:13px;"><tr><th scope="col" align="left" style="font-size:11px;color:#49617b;padding:7px 8px 2px;font-weight:normal;">Qty</th><th scope="col" align="right" style="font-size:11px;color:#49617b;padding:7px 8px 2px;font-weight:normal;">Unit ex VAT</th><th scope="col" align="right" style="font-size:11px;color:#49617b;padding:7px 8px 2px;font-weight:normal;">Line ex VAT</th></tr><tr><td style="padding:0 8px 7px;">'.$qty.'</td><td align="right" style="padding:0 8px 7px;">'.$unit.'</td><td align="right" style="padding:0 8px 7px;font-weight:bold;color:#0b438a;">'.$line.'</td></tr></table></td></tr>';
    }
    $html .= '</table></td></tr>';
    $html .= '<tr><td align="right" style="padding:20px 20px 0;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="#edf3fa" style="max-width:370px;border:1px solid #d3deeb;border-radius:8px;">';
    if ($totals !== null) {
        $sub=(int)$totals['subtotal_pence']; $vat=(int)$totals['vat_pence'];
        $html .= '<tr><td style="padding:10px 12px 4px;">Subtotal (ex VAT)</td><td align="right" style="padding:10px 12px 4px;">'.ltc_order_email_money($sub/100).'</td></tr>';
        $html .= '<tr><td style="padding:4px 12px 10px;">VAT (20%)</td><td align="right" style="padding:4px 12px 10px;">'.ltc_order_email_money($vat/100).'</td></tr>';
        $html .= '<tr><td bgcolor="#0b438a" style="padding:12px;color:#ffffff;font-weight:bold;font-size:16px;">Total (inc VAT)</td><td bgcolor="#0b438a" align="right" style="padding:12px;color:#ffffff;font-size:22px;font-weight:bold;">'.ltc_order_email_money(($sub+$vat)/100).'</td></tr>';
    } else {
        // Older orders may have no saved checkout receipt. Do not invent a VAT total.
        $html .= '<tr><td style="padding:12px;">Order total (ex VAT)</td><td align="right" style="padding:12px;font-weight:bold;">'.ltc_order_email_money($hdr['order_value']).'</td></tr>';
    }
    $html .= '</table></td></tr>';
    $html .= '<tr><td style="padding:18px 20px 24px;"><p style="margin:0 0 14px;color:#536981;font-size:13px;">Delivery dates are estimates at the time of ordering. Please keep your order number for reference.</p><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#0b438a" style="border-radius:5px;"><a href="'.$portal.'" style="display:inline-block;color:#ffffff;font-size:14px;font-weight:bold;text-decoration:none;padding:12px 20px;border:1px solid #0b438a;">View your orders</a></td></tr></table></td></tr>';
    $html .= '<tr><td align="center" bgcolor="#0b438a" style="border-top:4px solid #ffd200;border-radius:0 0 12px 12px;padding:15px 12px;color:#ffffff;font-size:13px;"><strong>LTC Tyres</strong> &nbsp; | &nbsp; Your Local Tyre Centre<br><span style="font-size:11px;color:#e1eafa;">Automated order confirmation · Please do not reply</span></td></tr>';
    return $html . '</table><!--[if mso]></td></tr></table><![endif]--></td></tr></table></body></html>';
}
