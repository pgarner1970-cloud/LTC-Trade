<?php
require_once __DIR__.'/functions/portal_auth.php';
portal_require_permission('pricing_view');
header('Cache-Control: no-store, private');
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit('This pricing route is retired.');}
header('Location: staff-pricing.php',true,303);exit;
