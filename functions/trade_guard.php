<?php
// Shared guard for customer-only Trade pages and endpoints.
ini_set('display_errors', '0');
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Cache-Control: no-store, private');
require_once __DIR__ . '/portal_access.php';
function trade_require(bool $page = false): void {
    $user = portal_current();
    if ($user && portal_can($user['role_code'], 'trade')) return;
    if ($user) { http_response_code(403); exit('Trade access required.'); }
    if ($page) { header('Location: login.php'); exit; }
    http_response_code(401); exit('Not authenticated.');
}
function trade_csrf_token(): string {
    if (empty($_SESSION['trade_csrf'])) $_SESSION['trade_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['trade_csrf'];
}
function trade_mutation(): void {
    trade_require();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('Error: method not allowed.'); }
    $token = $_SERVER['HTTP_X_TRADE_CSRF'] ?? '';
    if (!is_string($token) || !hash_equals(trade_csrf_token(), $token)) { http_response_code(403); exit('Error: refresh the page and try again.'); }
}
function trade_csrf_meta(): void {
    echo '<meta name="trade-csrf" content="' . trade_csrf_token() . '">';
}
function trade_json($data, int $status = 200): void {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE); exit;
}
function trade_error(string $message, int $status = 400): void {
    http_response_code($status); header('Content-Type: text/plain; charset=utf-8'); exit('Error: ' . $message);
}
// Do not return connection errors or SQL details to the customer.
set_exception_handler(static function (Throwable $e): void {
    error_log('LTC Trade endpoint failure: ' . get_class($e));
    http_response_code(500); exit('Request could not be completed.');
});
