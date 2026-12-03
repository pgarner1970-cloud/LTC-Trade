<?php
require_once __DIR__ . '/functions/portal_auth.php';
portal_staff_require();
$pdo = \App\Db\Db::pdo();
$feeds = $orders = [];
$feedError = $orderError = false;
try {
    $feeds = $pdo->query('SELECT Supplier, LastUpdate FROM tbltyredataupdates ORDER BY LastUpdate ASC, Supplier ASC')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $feedError = true; error_log('LTC staff feed dashboard unavailable: ' . get_class($e));
}
try {
    // Do not collapse different historical unit costs into a single arbitrary price.
    $orders = $pdo->query("SELECT ln.Supplier, ln.EAN, ln.TyreDesc, ln.UnitBuyPrice, SUM(ln.Quantity) AS Qty
        FROM tblOrderLines ln INNER JOIN tblOrderHdr hd ON ln.order_id = hd.order_id
        WHERE hd.order_processed = 'Open'
        GROUP BY ln.Supplier, ln.EAN, ln.TyreDesc, ln.UnitBuyPrice
        ORDER BY ln.Supplier, ln.TyreDesc, ln.EAN, ln.UnitBuyPrice")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $orderError = true; error_log('LTC staff order dashboard unavailable: ' . get_class($e));
}
function staff_h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$qty = array_sum(array_map(static function ($row) { return (int)$row['Qty']; }, $orders));
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>LTC Portal – Staff dashboard</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"></head>
<body class="staff-body">
<?php include __DIR__ . '/functions/menu.php'; ?>
<main class="staff-main">
  <header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Dashboard</h1><p>Signed in as <?= staff_h($_SESSION['username']) ?> · <?= staff_h(portal_role_label($_SESSION['portal_role_code'] ?? '')) ?></p></div><div class="d-flex gap-2 flex-wrap"><a href="smart-search.php" class="btn btn-primary">Smart Search</a><a href="staff-orders.php" class="btn btn-outline-primary">Orders</a><a href="staff-dashboard.php" class="btn btn-outline-primary">Refresh dashboard</a></div></header>
  <section class="staff-metrics" aria-label="Dashboard summary">
    <div><span>Supplier feeds</span><strong><?= $feedError ? '—' : count($feeds) ?></strong></div>
    <div><span>Open purchasing lines</span><strong><?= $orderError ? '—' : count($orders) ?></strong></div>
    <div><span>Tyres on open orders</span><strong><?= $orderError ? '—' : staff_h($qty) ?></strong></div>
  </section>
  <div class="staff-grid">
    <section class="staff-panel"><h2>Stock data status</h2><p>Last successful update recorded for each supplier.</p>
      <?php if ($feedError): ?><p class="staff-error" role="alert">Stock data status could not be loaded.</p>
      <?php elseif (!$feeds): ?><p>No supplier feeds are recorded.</p>
      <?php else: ?><div class="staff-table-scroll"><table><thead><tr><th scope="col">Supplier</th><th scope="col">Last updated</th></tr></thead><tbody>
      <?php foreach ($feeds as $feed): ?><tr><th scope="row"><?= staff_h($feed['Supplier']) ?></th><td><?= empty($feed['LastUpdate']) ? '<span class="staff-muted">Not yet recorded</span>' : staff_h($feed['LastUpdate']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>
    <section class="staff-panel"><h2>Open orders by supplier</h2><p>Internal purchasing information. Orders with status Open only.</p>
      <?php if ($orderError): ?><p class="staff-error" role="alert">Open orders could not be loaded.</p>
      <?php elseif (!$orders): ?><p>No open purchasing lines.</p>
      <?php else: ?><div class="staff-table-scroll" tabindex="0" aria-label="Open orders table"><table class="staff-orders"><thead><tr><th scope="col">Supplier</th><th scope="col">EAN / reference</th><th scope="col">Tyre description</th><th scope="col" class="num">Unit buy ex VAT</th><th scope="col" class="num">Qty</th></tr></thead><tbody>
      <?php foreach ($orders as $order): ?><tr><th scope="row"><?= staff_h($order['Supplier']) ?></th><td><?= staff_h($order['EAN']) ?></td><td><?= staff_h($order['TyreDesc']) ?></td><td class="num"><?= $order['UnitBuyPrice'] === null ? '—' : '£' . number_format((float)$order['UnitBuyPrice'], 2) ?></td><td class="num"><?= staff_h($order['Qty']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div><?php endif; ?>
    </section>
  </div>
  <section class="staff-panel staff-transition"><h2>Existing staff tools</h2><p>Staff tyre search and Trade order processing are now available in this portal. The existing Admin application remains available during the transition.</p><a class="btn btn-outline-primary" href="https://admin.tyres4sale.com/">Open existing Admin site</a></section>
</main></body></html>
