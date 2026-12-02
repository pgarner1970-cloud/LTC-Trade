<?php
require_once __DIR__ . '/trade_guard.php';
trade_mutation();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../app/Services/PricingService.php';
require_once __DIR__ . '/deliveryfunctions.php';
header('Content-Type: text/plain; charset=utf-8');
$username = (string)$_SESSION['username'];
$stmt=$pdo->prepare("SELECT email FROM tblusers WHERE username=? AND usertype='T' LIMIT 1");
$stmt->execute([$username]);
$email=(string)$stmt->fetchColumn();
if (!filter_var($email,FILTER_VALIDATE_EMAIL)) trade_error('Registered email unavailable.',409);
$orderName = trim((string)($_POST['order_name'] ?? ''));
$orderRef = trim((string)($_POST['order_ref'] ?? ''));
$notes = trim((string)($_POST['notes'] ?? ''));

if ($orderName === '' || $orderRef === '' || strlen($orderName)>150 || strlen($orderRef)>150 || empty($_POST['agree'])) {
  http_response_code(400);
  echo "Missing order details.";
  exit;
}


try {
  $pdo->beginTransaction();

  $basketId = session_id();

  // Pull basket lines
  $stmt = $pdo->prepare("SELECT Supplier, EAN, TyreDesc, UnitBuyPrice, UnitSellPrice, Quantity
                         FROM tblbasket WHERE basket_id = :bid FOR UPDATE");
  $stmt->execute([':bid' => $basketId]);
  $lines = $stmt->fetchAll();

  if (!$lines || count($lines) === 0) {
    $pdo->rollBack();
    http_response_code(400);
    echo "Basket is empty.";
    exit;
  }

  // Verify selected stock and the displayed price; never silently increase a price.
  $check=$pdo->prepare('SELECT t.Stock,t.UnitBuyPrice,'.\App\Services\PricingService::TRADE_UNIT_SQL.' AS UnitTrade FROM tbltyredata t JOIN tblrim r ON t.Diameter=r.rimDesc JOIN tbltyredataupdates u ON u.Supplier=t.Supplier WHERE t.EAN=? AND t.Supplier=? AND u.Active=1 AND u.TradeEnabled=1 AND t.UnitBuyPrice>0 LIMIT 1');
  foreach ($lines as &$ln) {
    $check->execute([$ln['EAN'],$ln['Supplier']]); $current=$check->fetch(PDO::FETCH_ASSOC);
    if (!$current || (int)$ln['Quantity']<1 || (int)$ln['Quantity']>(int)$current['Stock'] || !trade_delivery_estimate($pdo,(string)$ln['Supplier']) || number_format((float)$current['UnitTrade'],2,'.','')!==number_format((float)$ln['UnitSellPrice'],2,'.','')) {
      $pdo->rollBack(); trade_error('Basket price or availability changed. Return to your basket and search again.',409);
    }
    $ln['UnitBuyPrice']=$current['UnitBuyPrice'];
  }
  unset($ln);

  // Compute totals (and enforce no zero value orders)
  $totalQty = 0;
  $totalVal = 0.0;
  foreach ($lines as $ln) {
    $q = (int)($ln['Quantity'] ?? 0);
    $p = (float)($ln['UnitSellPrice'] ?? 0);
    $totalQty += $q;
    $totalVal += $q * $p;
  }
  if ($totalQty <= 0 || $totalVal <= 0) {
    $pdo->rollBack();
    http_response_code(400);
    echo "Invalid basket total.";
    exit;
  }

  // Create order header
  $insHdr = $pdo->prepare("
    INSERT INTO tblOrderHdr (order_user, order_processed, order_name, order_ref, order_notes, order_quantity, order_value)
    VALUES (:user, 'Open', :name, :ref, :notes, :qty, :val)
  ");
  $insHdr->execute([
    ':user' => $username,
    ':name' => $orderName,
    ':ref' => $orderRef,
    ':notes' => $notes,
    ':qty' => $totalQty,
    ':val' => $totalVal,
  ]);

  $orderId = (int)$pdo->lastInsertId();

  // Insert order lines
  $insLine = $pdo->prepare("
    INSERT INTO tblOrderLines (order_id, Supplier, EAN, TyreDesc, UnitBuyPrice, UnitSellPrice, Quantity)
    VALUES (:oid, :supplier, :ean, :desc, :buy, :sell, :qty)
  ");

  foreach ($lines as $ln) {
    $insLine->execute([
      ':oid' => $orderId,
      ':supplier' => (string)$ln['Supplier'],
      ':ean' => (string)$ln['EAN'],
      ':desc' => $ln['TyreDesc'],
      ':buy' => $ln['UnitBuyPrice'],
      ':sell' => $ln['UnitSellPrice'],
      ':qty' => (int)($ln['Quantity'] ?? 0),
    ]);
  }

  // Clear basket
  $del = $pdo->prepare("DELETE FROM tblbasket WHERE basket_id = :bid");
  $del->execute([':bid' => $basketId]);

  $pdo->commit();

  // Store last order id in session so index.php can show a confirmation message
  // (displayOrderThanks() reads and clears $_SESSION['lastid']).
  $_SESSION['lastid'] = $orderId;

  unset($_SESSION['trade_tokens']['basket']);
  // A mail failure must not make a committed order appear to have failed.
  $_SESSION['order_email_sent']=false;
  try {
    require_once __DIR__ . '/orderemail.php';
    $_SESSION['order_email_sent']=orderemail($orderId,$email);
  } catch (Throwable $mailError) { error_log('LTC Trade order email failed'); }

  echo "Order placed.";
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  http_response_code(500);
  echo "Error: could not place order.";
}
