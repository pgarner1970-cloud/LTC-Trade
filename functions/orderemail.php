<?php
require_once __DIR__ . '/../app/bootstrap.php';

use App\Db\Db;

require_once __DIR__ . '/order_email_layout.php';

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
  $html = ltc_order_email_html($hdr, $lines, $totals ?: null);
  $to = $toEmail ?: ''; 
  if (!$to) {
    // fallback: try to email the trade user from tblusers.email
    $u = $pdo->prepare("SELECT email FROM tblusers WHERE username = :u AND usertype = 'T' LIMIT 1");
    $u->execute([':u' => $orderUser]);
    $to = (string)($u->fetchColumn() ?: '');
  }
  if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

  $headers = function_exists('email_headers') ? email_headers('no-reply@tyres4sale.com') : ("MIME-Version: 1.0\r\nContent-type:text/html;charset=UTF-8\r\nFrom: no-reply@tyres4sale.com\r\n");

  return @mail($to, $subject, $html, $headers);
}
