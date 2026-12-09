<?php
// A saved, validated rule is required to enter Trade Customer View.
// An explicitly saved zero is valid; absence of a rule is not a zero markup.
require_once __DIR__.'/../app/Services/CustomerPricing.php';
function trade_customer_view_ready(int $userId): bool {
    try {
        return \App\Services\CustomerPricing::load(\App\Db\Db::pdo(),$userId)!==null;
    } catch (Throwable $e) {
        error_log('LTC Customer View configuration unavailable: '.get_class($e));
        return false;
    }
}
function trade_customer_view_settings_url(): string {
    return 'my-account.php?retail_required=1#retail-pricing';
}
