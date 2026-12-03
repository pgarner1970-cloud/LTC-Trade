<?php
require_once __DIR__ . '/../app/bootstrap.php';

use App\Db\Db;

require_once __DIR__ . '/email_template.php';

/**
 * Build and send an order email.
 * Kept compatible with legacy usage: orderemail($orderId).
 * Optionally accepts a recipient email (trade user email) as second param.
 */
function orderemail($orderId, $toEmail = null) {
  $pdo = Db::pdo();

  $stmt = $pdo->prepare("SELECT * FROM tblOrderHdr WHERE order_id = :id LIMIT 1");
  $stmt->execute([':id' => (int)$orderId]);
  $hdr = $stmt->fetch();
  if (!$hdr) return false;

  $stmt2 = $pdo->prepare("SELECT l.EAN, l.TyreDesc, l.Quantity, l.UnitSellPrice, d.delivery_date,
                                 (COALESCE(l.Quantity,0) * COALESCE(l.UnitSellPrice,0)) AS line_total
                          FROM tblOrderLines l LEFT JOIN tblportalorderdelivery d ON d.order_id=l.order_id AND BINARY d.Supplier=BINARY l.Supplier AND BINARY d.EAN=BINARY l.EAN
                          WHERE l.order_id = :id
                          ORDER BY l.EAN");
  $stmt2->execute([':id' => (int)$orderId]);
  $lines = $stmt2->fetchAll();
  $receipt=$pdo->prepare("SELECT subtotal_pence,vat_pence FROM tblportalcheckoutreceipt WHERE order_id=?");
  $receipt->execute([(int)$orderId]); $totals=$receipt->fetch(PDO::FETCH_ASSOC);

  $subject = "Order " . (int)$hdr['order_id'] . " - " . preg_replace('/[\r\n]+/', ' ', (string)$hdr['order_ref']);
  $orderUser = (string)$hdr['order_user'];
  foreach ($hdr as $key=>$value) $hdr[$key]=htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
  $html = "<h3>New Order</h3>";
  $html .= "<table cellspacing='2' cellpadding='6' border='0' style='border-collapse:collapse; width:100%'>";
  $html .= "<thead><tr style='background:#ddd;font-weight:bold;'>
              <td>Order</td><td>Date</td><td>Ordered by</td><td>Name</td><td>Reference</td>
              <td>Quantity</td><td>Total Price (excl.VAT)</td><td>Status</td>
            </tr></thead>";
  $html .= "<tbody>";
  $html .= "<tr style='border-top:2px solid #ddd;'>
              <td>{$hdr['order_id']}</td>
              <td>{$hdr['order_date']}</td>
              <td>{$hdr['order_user']}</td>
              <td>{$hdr['order_name']}</td>
              <td>{$hdr['order_ref']}</td>
              <td>{$hdr['order_quantity']}</td>
              <td>{$hdr['order_value']}</td>
              <td>{$hdr['order_processed']}</td>
            </tr>";
  if (!empty($hdr['order_notes'])) {
    $notes = nl2br($hdr['order_notes']);
    $html .= "<tr><td colspan='8'><b>Notes:</b><br>{$notes}</td></tr>";
  }
  $html .= "</tbody></table>";

  $html .= "<br><table cellspacing='2' cellpadding='6' border='0' style='border-collapse:collapse; width:100%'>";
  $html .= "<thead><tr style='background:#f2f2f2;font-weight:bold;'>
              <td>EAN</td><td>Description</td><td>Unit Price ex VAT</td><td>Qty</td><td>Line Value ex VAT</td><td>Estimated delivery</td>
            </tr></thead><tbody>";

  foreach ($lines as $ln) {
    foreach ($ln as $key=>$value) $ln[$key]=htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');
    $desc = $ln['TyreDesc'];
    $html .= "<tr style='border-top:1px solid #eee;'>
                <td>{$ln['EAN']}</td>
                <td>{$desc}</td>
                <td>{$ln['UnitSellPrice']}</td>
                <td>{$ln['Quantity']}</td>
                <td>{$ln['line_total']}</td>
                <td>{$ln['delivery_date']}</td>
              </tr>";
  }
  $html .= "</tbody></table>";

  if ($totals) {
    $sub=(int)$totals['subtotal_pence'];$vat=(int)$totals['vat_pence'];
    $html .= '<p>Subtotal (ex VAT): £'.number_format($sub/100,2).'<br>VAT (20%): £'.number_format($vat/100,2).'<br><strong>Total (inc VAT): £'.number_format(($sub+$vat)/100,2).'</strong></p>';
  }
  $html .= '<p>Delivery dates are estimates at the time of ordering.</p>';
  $to = $toEmail ?: ''; 
  if (!$to) {
    // fallback: try to email the trade user from tblusers.email
    $u = $pdo->prepare("SELECT email FROM tblusers WHERE username = :u AND usertype = 'T' LIMIT 1");
    $u->execute([':u' => $orderUser]);
    $to = (string)($u->fetchColumn() ?: '');
  }
  if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

  // Wrap with standard header (logo) if available
  if (function_exists('email_wrap_html')) {
    $html = email_wrap_html($html, 'Order confirmation');
  }

  $headers = function_exists('email_headers') ? email_headers('no-reply@tyres4sale.com') : ("MIME-Version: 1.0\r\nContent-type:text/html;charset=UTF-8\r\nFrom: no-reply@tyres4sale.com\r\n");

  return @mail($to, $subject, $html, $headers);
}
