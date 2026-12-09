<?php
// Central, fail-closed access policy for the unified portal.
require_once __DIR__ . '/../app/Db/Db.php';
function portal_role_matches(string $type, string $role): bool {
    $allowed = ['A'=>['system_admin','ltc_manager'], 'U'=>['ltc_staff'], 'T'=>['trade_customer']];
    return in_array($role, $allowed[$type] ?? [], true);
}
function portal_account_active(array $user): bool {
    return ($user['account_status'] ?? null) === 'active'
        && portal_role_matches((string)($user['usertype'] ?? ''), (string)($user['role_code'] ?? ''))
        && ($user['usertype'] !== 'T' || (empty($user['otp_code']) && empty($user['verification_token_hash'])));
}
function portal_can(string $role, string $permission): bool {
    $permissions = [
        'system_admin'=>['staff_dashboard','staff_search','users_all','users_trade','pricing_view','suppliers_manage','manufacturers_manage','orders_manage','orders_correct'],
        'ltc_manager'=>['staff_dashboard','staff_search','users_trade','pricing_view','suppliers_manage','manufacturers_manage','orders_manage','orders_correct'],
        'ltc_staff'=>['staff_dashboard','staff_search','orders_manage'],
        'trade_customer'=>['trade']
    ];
    return in_array($permission, $permissions[$role] ?? [], true);
}
function portal_role_label(string $role): string {
    return ['system_admin'=>'System Administrator','ltc_manager'=>'LTC Manager','ltc_staff'=>'LTC Staff','trade_customer'=>'Trade Customer'][$role] ?? 'Unassigned';
}
function portal_lookup(string $username): ?array {
    $stmt = \App\Db\Db::pdo()->prepare('SELECT u.id,u.username,u.usertype,u.hash,u.otp_code,u.verification_token_hash,p.role_code,p.account_status,f.factor_id,COALESCE((SELECT MAX(a.id) FROM tblportaluseraudit a WHERE a.target_user_id=u.id),0) AS access_revision FROM tblusers u LEFT JOIN tblportaluseraccess p ON p.user_id=u.id LEFT JOIN tblportaltotp f ON f.user_id=u.id WHERE u.username=? LIMIT 1');
    $stmt->execute([$username]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
function portal_current(): ?array {
    // One database verification per HTTP request, never a persistent session cache.
    static $checked = false, $current = null;
    if ($checked) return $current;
    $checked = true;
    $name = $_SESSION['username'] ?? null;
    $proof = $_SESSION['portal_auth_proof'] ?? null;
    if (!is_string($name) || $name === '' || !is_string($proof)) return null;
    $user = portal_lookup($name);
    if (!$user || !portal_account_active($user) || !hash_equals($proof, hash('sha256', (string)$user['hash']))
        || (int)$user['id'] !== (int)($_SESSION['portal_user_id'] ?? 0)
        || $user['usertype'] !== ($_SESSION['usertype'] ?? null)
        || $user['role_code'] !== ($_SESSION['portal_role_code'] ?? null)
        || ($user['factor_id'] ?? null) !== ($_SESSION['portal_factor_id'] ?? null)
        || (string)$user['access_revision'] !== ($_SESSION['portal_access_revision'] ?? null)) {
        $_SESSION = [];
        session_destroy();
        return null;
    }
    // Only return identity and access metadata to page code.
    return $current = ['id'=>(int)$user['id'],'username'=>$user['username'],'usertype'=>$user['usertype'],'role_code'=>$user['role_code']];
}
