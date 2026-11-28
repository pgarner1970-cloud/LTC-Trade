<?php
// Portal routing and authentication state. Staff access is checked against the database.
require_once __DIR__ . '/trade_guard.php';
require_once __DIR__ . '/../app/Db/Db.php';
function portal_role(): string {
    if (!is_string($_SESSION['username'] ?? null) || $_SESSION['username'] === '') return '';
    $role = $_SESSION['usertype'] ?? '';
    return in_array($role, ['A', 'T'], true) ? $role : '';
}
function portal_home(): string {
    return portal_role() === 'A' ? 'staff-dashboard.php' : 'index.php';
}
function portal_login_csrf(): string {
    if (!is_string($_SESSION['portal_login_csrf'] ?? null)) {
        $_SESSION['portal_login_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['portal_login_csrf'];
}
function portal_staff_require(): void {
    if (portal_role() !== 'A' || !is_string($_SESSION['portal_staff_proof'] ?? null)) {
        if (portal_role() === 'T') { http_response_code(403); exit('Staff access required.'); }
        header('Location: login.php'); exit;
    }
    try {
        $pdo = \App\Db\Db::pdo();
        $stmt = $pdo->prepare("SELECT hash FROM tblusers WHERE username = ? AND usertype = 'A' LIMIT 1");
        $stmt->execute([$_SESSION['username']]);
        $hash = $stmt->fetchColumn();
        if (!is_string($hash) || $hash === '' || !hash_equals($_SESSION['portal_staff_proof'], hash('sha256', $hash))) {
            $_SESSION = [];
            session_destroy();
            header('Location: login.php'); exit;
        }
    } catch (Throwable $e) {
        error_log('LTC staff authorisation check failed: ' . get_class($e));
        http_response_code(503); exit('Staff access is temporarily unavailable.');
    }
}
