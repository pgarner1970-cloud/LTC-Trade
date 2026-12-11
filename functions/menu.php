<?php
// Shared portal navigation; staff routes are authorised independently.
if (session_status() === PHP_SESSION_NONE) {
  session_start();
}

$ltcStaff = in_array($_SESSION['usertype'] ?? '', ['A','U'], true);
$ltcCanListUsers = $ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'users_trade');
$ltcOrderAlerts = $ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'orders_manage');
$basketQty = 0;
$basketSub = 0.0;
$basketTotal = 0.0;

if (!$ltcStaff) try {
  require_once __DIR__ . '/db.php';
  require_once __DIR__ . '/accountbasket.php';
  $basketQty = basket_count($pdo);
} catch (Throwable $e) {
  // keep defaults
}

$basketTotalText = number_format($basketTotal, 2);
?>
<style>
.ltc-nav{position:sticky;top:0;z-index:1030;background:#0965d9;color:#fff;box-shadow:0 2px 8px rgba(16,42,91,.12);font:400 16px/1.5 system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}
.ltc-nav *{box-sizing:border-box}
.ltc-nav-inner{min-height:58px;display:flex;align-items:center;gap:17.6px;padding:0 16px;max-width:1600px;margin:auto}
.ltc-brand{font-size:21.6px;font-weight:700;letter-spacing:.01em;white-space:nowrap;color:#fff!important;text-decoration:none}
.ltc-nav-links{display:flex;align-items:center;gap:4px;margin-left:auto}
.ltc-nav a{color:#fff;text-decoration:none}
.ltc-nav-links a{padding:8.8px 12.8px;border-radius:7.2px;white-space:nowrap}
.ltc-nav-links a:hover,.ltc-nav-links a[aria-current="page"]{background:rgba(255,255,255,.17)}
.ltc-basket{display:inline-flex;align-items:center;gap:6.4px;border:1px solid rgba(255,255,255,.65);border-radius:8.8px;padding:7.2px 10.4px;white-space:nowrap;font-weight:600}
.ltc-basket:hover{background:rgba(255,255,255,.13)}
.ltc-basket svg,.ltc-menu-icon svg{width:22px;height:22px;display:block}
.ltc-count{background:#fff;color:#0759bc;border-radius:999px;min-width:23.2px;height:23.2px;padding:0 4.8px;display:inline-flex;align-items:center;justify-content:center;font-size:12.8px;font-weight:700}
.ltc-mobile-menu{display:none;position:relative}
.ltc-mobile-menu summary{list-style:none;cursor:pointer;display:flex;align-items:center;justify-content:center;border:1px solid rgba(255,255,255,.65);border-radius:8px;width:43px;height:40px}
.ltc-mobile-menu summary::-webkit-details-marker{display:none}
.ltc-mobile-menu summary:focus-visible,.ltc-nav a:focus-visible{outline:3px solid #fff;outline-offset:2px}
.ltc-mobile-links{position:absolute;right:0;top:calc(100% + 9px);min-width:195px;background:#fff;border:1px solid #dbe2ec;border-radius:9.6px;box-shadow:0 8px 22px rgba(0,0,0,.16);padding:6.4px;display:flex;flex-direction:column}
.ltc-mobile-links a{color:#142b47;padding:11.2px 12.8px;border-radius:5.6px}
.ltc-mobile-links a:hover,.ltc-mobile-links a[aria-current="page"]{background:#eaf2ff}
@media(max-width:1650px){
 .ltc-nav-staff .ltc-brand{margin-right:auto}
 .ltc-nav-staff .ltc-nav-links{display:none}
 .ltc-nav-staff .ltc-mobile-menu{display:block;order:-1}
 .ltc-nav-staff .ltc-mobile-links{position:fixed;left:0;right:auto;top:58px;bottom:0;width:min(300px,85vw);overflow:auto;border-radius:0;box-shadow:6px 0 24px #14283d44}
}
@media(max-width:1200px){
 .ltc-nav-inner{min-height:56px;gap:10.4px;padding:0 12px}
 .ltc-brand{font-size:19.52px;margin-right:auto}
 .ltc-nav-links{display:none}
 .ltc-mobile-menu{display:block;order:-1}
 .ltc-mobile-links{position:fixed;left:0;right:auto;top:56px;bottom:0;width:min(300px,85vw);overflow:auto;border-radius:0;box-shadow:6px 0 24px #14283d44}
 .ltc-mobile-links a{padding:13px}
 .ltc-basket{padding:6.72px 8.8px}
}
@media(max-width:355px){.ltc-brand{font-size:16.8px}.ltc-nav-inner{gap:6.4px;padding:0 8px}}
</style>
<?php
$ltcPage = basename(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
$ltcNavCurrent = static function ($pages) use ($ltcPage) {
    return in_array($ltcPage, $pages, true) ? ' aria-current="page"' : '';
};
$ltcLinks = $ltcStaff ? [
    ['staff-dashboard.php', 'Dashboard', ['staff-dashboard.php']],
    ['smart-search.php', 'Smart Search', ['smart-search.php','staff-stock.php']],
    ['my-account.php', 'My Account', ['my-account.php','two-factor.php']],
    ['logout.php', 'Logout', []],
] : [
    ['smart-search.php', 'Smart Search', ['smart-search.php','stock-multi.php','stock.php']],
    ['index.php', 'Orders', ['index.php']],
    ['my-account.php', 'My Account', ['my-account.php','two-factor.php']],
    ['logout.php', 'Logout', []],
];
if ($ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'pricing_view')) array_splice($ltcLinks, 2, 0, [['staff-pricing.php','Pricing',['staff-pricing.php','staff-pricing-preview.php','staff-pricing-edit.php','staff-pricing-legacy.php','staff-trade-pricing-rule.php','staff-trade-pricing-level.php','staff-trade-pricing-test.php']]]);
if ($ltcCanListUsers) array_splice($ltcLinks, 2, 0, [['staff-users.php','User Administration',['staff-users.php','staff-user-edit.php']]]);
if ($ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'suppliers_manage')) array_splice($ltcLinks, 4, 0, [['staff-suppliers.php','Suppliers',['staff-suppliers.php']]]);
if ($ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'manufacturers_manage')) array_splice($ltcLinks, 5, 0, [['staff-manufacturers.php','Manufacturers',['staff-manufacturers.php']]]);
if ($ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'suppliers_manage')) array_splice($ltcLinks, 5, 0, [['staff-delivery-calendar.php','Delivery Calendar',['staff-delivery-calendar.php']]]);
if ($ltcStaff && portal_can($_SESSION['portal_role_code'] ?? '', 'orders_manage')) array_splice($ltcLinks, 2, 0, [['staff-orders.php','Orders',['staff-orders.php']]]);
?>
<nav class="ltc-nav<?php echo $ltcStaff ? ' ltc-nav-staff' : ''; ?>" aria-label="Portal navigation">
  <div class="ltc-nav-inner">
    <a class="ltc-brand" href="<?php echo $ltcStaff ? 'staff-dashboard.php' : 'index.php'; ?>"><?php echo $ltcStaff ? 'LTC Staff Portal' : 'LTC Tyres'; ?></a>
    <div class="ltc-nav-links">
      <?php foreach ($ltcLinks as [$href, $label, $pages]): ?>
        <a href="<?php echo $href; ?>"<?php echo $ltcNavCurrent($pages); ?>><?php echo $label; ?></a>
      <?php endforeach; ?>
    </div>
    <?php if ($ltcOrderAlerts): ?>
    <a class="ltc-basket ltc-order-counter" href="staff-orders.php?stage=Open" title="Open Trade orders" aria-label="Open Trade orders">Orders <span class="ltc-count" id="ltc-open-order-count">—</span></a>
    <?php endif; ?>
    <?php if (!$ltcStaff): ?>
    <a class="ltc-basket" href="basket.php" aria-label="Basket, <?php echo (int)$basketQty; ?> tyres"<?php echo $ltcNavCurrent(['basket.php','checkout.php'], $ltcPage); ?>>
      <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/></svg>
      <span class="d-none d-md-inline">Basket</span>
      <span class="ltc-count"><?php echo (int)$basketQty; ?></span>
    </a>
    <?php endif; ?>
    <details class="ltc-mobile-menu">
      <summary aria-label="Open navigation menu" title="Menu">
        <span class="ltc-menu-icon"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h16"/></svg></span>
      </summary>
      <div class="ltc-mobile-links">
        <?php foreach ($ltcLinks as [$href, $label, $pages]): ?>
        <a href="<?php echo $href; ?>"<?php echo $ltcNavCurrent($pages); ?>><?php echo $label; ?></a>
      <?php endforeach; ?>
      </div>
    </details>
  </div>
</nav>

<?php if ($ltcOrderAlerts): ?>
<link rel="stylesheet" href="css/staff-order-alerts.css?v=20261209-t14">
<div id="ltc-order-alerts" class="ltc-order-alerts" data-user="<?= (int)($_SESSION['portal_user_id'] ?? 0) ?>" data-monitor-session="<?= hash('sha256', 'ltc-order-alerts:'.session_id()) ?>" data-page="<?= $ltcPage==='staff-dashboard.php'?'dashboard':($ltcPage==='staff-orders.php'?'orders':'other') ?>">
  <div class="ltc-alert-tools"><span id="ltc-order-monitor" role="status">Checking orders…</span><button type="button" id="ltc-order-sound" aria-pressed="false">Sound off</button><button type="button" id="ltc-order-desktop" hidden>Desktop alerts off</button></div>
  <div id="ltc-order-banner" class="ltc-order-banner" hidden><strong id="ltc-order-message" role="status"></strong> <a href="staff-orders.php?stage=Open">View open orders</a> <button type="button" id="ltc-order-dismiss">Dismiss</button></div>
</div>
<script src="js/staff-order-alerts.js?v=20261211-t14b" defer></script>
<?php endif; ?>
