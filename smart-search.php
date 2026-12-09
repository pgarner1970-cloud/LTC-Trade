<?php
require_once __DIR__.'/functions/portal_auth.php';
$user=portal_current();if(!$user){header('Location: login.php');exit;}
$staff=portal_can($user['role_code'],'staff_search');$trade=portal_can($user['role_code'],'trade');if(!$staff&&!$trade){http_response_code(403);exit('Access denied.');}
$customer=($_GET['view']??'')==='customer';
$customerReady=true;
if($trade){
    require_once __DIR__.'/functions/trade_customer_view.php';
    $customerReady=trade_customer_view_ready((int)$user['id']);
    if($customer&&!$customerReady){header('Location: '.trade_customer_view_settings_url(),true,303);exit;}
}
header('X-Robots-Tag: noindex, nofollow');header('Referrer-Policy: no-referrer');
function smart_h($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="smart-csrf" content="<?=smart_h(portal_login_csrf())?>"><?php if($trade&&!$customer)trade_csrf_meta();?><title>LTC – Smart Search</title><link rel="stylesheet" href="css/smart-search.css?v=20261209-visual1"></head>
<body data-role="<?=$staff?'staff':'trade'?>" data-view="<?=$customer?'customer':'normal'?>" data-account="<?=(int)$user['id']?>">
<?php if(!$customer){include __DIR__.'/functions/menu.php';}else{?><header class="ss-customer-header"><strong>Tyre selection</strong><span>Customer View · Prices include VAT</span></header><?php }?>
<main id="smart-main" class="ss-main">
<section class="ss-panel ss-search" aria-label="Smart Search">
<div class="ss-heading"><div><p class="ss-eyebrow">LTC PORTAL</p><h1>Smart Search</h1></div><div class="ss-top-actions"><?php if($customerReady):?><a class="ss-button ss-outline" href="smart-search.php<?=$customer?'':'?view=customer'?>" id="ss-view"><?=$customer?'Return to working view':'Customer View'?></a><?php else:?><a class="ss-button ss-outline" href="<?=smart_h(trade_customer_view_settings_url())?>">Set up Customer View</a><?php endif;?></div></div>
<label class="ss-label" for="ss-input">Tyre size, brand or feature</label><div class="ss-combo" id="ss-combo"><div id="ss-tokens" class="ss-tokens"></div><input id="ss-input" type="search" maxlength="120" autocomplete="off" spellcheck="false" placeholder="e.g. 23555, Winter, Maxxis" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="ss-suggestions"><button id="ss-submit" class="ss-button ss-primary" type="button">Search</button></div>
<div id="ss-suggestions" role="listbox" hidden></div>
<div class="ss-search-foot"><span>Choose a complete fitment to start. Add filters in any order.</span><div><button class="ss-link" id="ss-restore" type="button">Restore last search</button><button class="ss-link" id="ss-clear" type="button">Clear all</button></div></div>
</section>
<div id="ss-message" class="ss-message" role="status" aria-live="polite">Enter a tyre size to begin.</div>
<div id="ss-categories" class="ss-categories" hidden></div>
<div class="ss-workspace"><button id="ss-backdrop" class="ss-backdrop" type="button" aria-label="Close filters" hidden></button><aside id="ss-filters" class="ss-panel ss-filters" aria-label="Search filters"><div class="ss-filter-head"><h2>Filters</h2><button id="ss-reset-filters" class="ss-link" type="button">Reset</button><button id="ss-close-filters" class="ss-button ss-outline ss-mobile-only" type="button">Close</button></div><div id="ss-filter-content"></div><button id="ss-apply" class="ss-button ss-primary ss-mobile-only" type="button">Show results</button></aside>
<section class="ss-results" aria-label="Tyre search results"><div class="ss-result-head"><div><h2 id="ss-count">Tyre results</h2><span id="ss-note"><?=$customer?'Availability is subject to confirmation.':($staff?'Stock from active feeds; delivery estimates subject to confirmation.':'Delivery dates are estimates and confirmed when we process your order.')?></span></div><div class="ss-result-controls"><button id="ss-open-filters" class="ss-button ss-outline ss-mobile-only" aria-expanded="false" aria-controls="ss-filters" type="button">Filters <span id="ss-filter-count"></span></button><label class="ss-sort-label" for="ss-sort">Sort</label><select id="ss-sort"><option value="recommended">Recommended (Maxxis first)</option><option value="price"><?=$staff&&!$customer?'Lowest buy price':'Lowest price'?></option><option value="price-desc"><?=$staff&&!$customer?'Highest buy price':'Highest price'?></option><option value="brand">Brand A–Z</option><option value="delivery">Earliest delivery</option></select></div></div><div id="ss-results" class="ss-panel ss-result-list"><div class="ss-empty">Your search results will appear here.</div></div></section></div>
<?php if($staff&&!$customer):?><p class="ss-disclaimer">Staff retail prices use the configured LTC retail rim markup plus VAT. The original Admin uses its own pricing settings.</p><?php endif;?>
<dialog id="ss-quote-dialog" class="ss-quote-dialog" aria-labelledby="ss-quote-title">
<h2 id="ss-quote-title">Copy retail quotation</h2>
<p>Automatic copying is unavailable. Select and copy the quotation below.</p>
<label for="ss-quote-text" class="ss-label">Quotation including VAT</label>
<textarea id="ss-quote-text" rows="4" readonly></textarea>
<form method="dialog"><button class="ss-button ss-outline" type="submit">Close</button></form>
</dialog>
</main><script src="js/smart-search.js?v=20261209-visual1" defer></script></body></html>
