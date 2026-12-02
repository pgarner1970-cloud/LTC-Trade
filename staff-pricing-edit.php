<?php
require_once __DIR__.'/functions/portal_auth.php';
portal_require_permission('pricing_view');
// Retired URL. Do not interpret a legacy rim ID as an independent pricing rule ID.
if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { http_response_code(405); exit('Legacy rim editing is disabled.'); }
header('Location: staff-pricing.php',true,303); exit;
