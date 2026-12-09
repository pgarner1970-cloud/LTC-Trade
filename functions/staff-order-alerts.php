<?php
require_once __DIR__.'/portal_auth.php';
require_once __DIR__.'/../app/Services/StaffOrders.php';
require_once __DIR__.'/../app/Services/OrderNotifications.php';
require_once __DIR__.'/../app/Services/OrderAlerts.php';
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
if(($_SERVER['REQUEST_METHOD']??'')!=='GET')trade_json(['error'=>'Method not allowed'],405);
$user=portal_current();
if(!$user)trade_json(['error'=>'Not authenticated'],401);
if(!portal_can($user['role_code'],'orders_manage'))trade_json(['error'=>'Staff access required'],403);
// Polling must not hold the session lock during database reads.
session_write_close();
try {trade_json(\App\Services\OrderAlerts::snapshot(\App\Db\Db::pdo(),($_GET['dashboard']??'')==='1'));}
catch(Throwable $e){error_log('LTC staff order alerts unavailable: '.get_class($e));trade_json(['error'=>'Order alerts unavailable'],503);}
