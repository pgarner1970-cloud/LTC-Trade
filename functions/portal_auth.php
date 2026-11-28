<?php
require_once __DIR__ . '/trade_guard.php';
function portal_role(): string {
    return portal_current()['usertype'] ?? '';
}
function portal_home(): string {
    return in_array($_SESSION['usertype'] ?? '', ['A','U'], true) ? 'staff-dashboard.php' : 'index.php';
}
function portal_login_csrf(): string {
    if (!is_string($_SESSION['portal_login_csrf'] ?? null)) {
        $_SESSION['portal_login_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['portal_login_csrf'];
}
function portal_require_permission(string $permission): array {
    $user = portal_current();
    if (!$user) { header('Location: login.php'); exit; }
    if (!portal_can($user['role_code'], $permission)) {
        http_response_code(403); exit('Staff access required.');
    }
    return $user;
}
function portal_staff_require(): void {
    portal_require_permission('staff_dashboard');
}
