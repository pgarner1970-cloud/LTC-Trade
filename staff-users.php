<?php
require_once __DIR__ . '/functions/portal_user_admin.php';
$actor = portal_require_permission('users_trade');
$all = portal_can($actor['role_code'], 'users_all');
// Never select password hashes, verification tokens or OTPs into the directory.
$sql = "SELECT u.id,u.username,u.description,u.usertype,p.role_code,p.account_status,p.last_login_at,
 CASE WHEN u.usertype='T' AND (COALESCE(u.verification_token_hash,'')<>'' OR COALESCE(u.otp_code,'')<>'') THEN 'Pending verification' WHEN u.usertype='T' THEN 'Verified / legacy' ELSE 'Not required' END AS email_state
 FROM tblusers u LEFT JOIN tblportaluseraccess p ON p.user_id=u.id";
if (!$all) $sql .= " WHERE u.usertype='T' AND (p.role_code='trade_customer' OR p.role_code IS NULL)";
$sql .= ' ORDER BY u.username';
$users = \App\Db\Db::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$awaitingApproval=count(array_filter($users,static fn($u)=>$u['usertype']==='T'&&$u['account_status']==='pending'&&$u['email_state']==='Verified / legacy'));
$pendingVerification=count(array_filter($users,static fn($u)=>$u['usertype']==='T'&&$u['account_status']==='pending'&&$u['email_state']==='Pending verification'));

?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>LTC Portal – User Administration</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a">
<style>.ua-tools{display:flex;gap:12px;flex-wrap:wrap;margin:16px 0}.ua-tools input{flex:1;min-width:180px}.ua-tools select{width:auto}.ua-table{min-width:720px}.ua-status{display:inline-block;padding:3px 8px;border-radius:12px;background:#edf1f5}.ua-status.active{background:#e1f3e8;color:#19653b}.ua-status.suspended,.ua-status.unassigned{background:#f9e6e6;color:#922626}.ua-status.pending{background:#fff2d9;color:#79520a}</style></head>
<body class="staff-body"><?php include __DIR__ . '/functions/menu.php'; ?><main class="staff-main">
<header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>User Administration</h1><p><?= $all ? 'Staff and Trade accounts' : 'Trade accounts only' ?> · Manage accounts</p></div><div class="d-flex gap-2"><a class="btn btn-primary" href="staff-user-edit.php">Create account</a><a class="btn btn-outline-primary" href="staff-users.php">Refresh</a></div></header>
<section class="staff-panel"><h2>Accounts</h2><p><strong><?= $awaitingApproval ?></strong> Trade accounts ready for review · <strong><?= $pendingVerification ?></strong> awaiting email verification.</p><p>Create accounts, assign roles and manage portal access. Historical orders are retained; suspend accounts rather than delete them.</p>
<div class="ua-tools"><input class="form-control" id="ua-search" type="search" placeholder="Search username or description" aria-label="Search users"><select class="form-select" id="ua-role" aria-label="Role"><option value="">All roles</option><?php foreach (($all ? ['system_admin','ltc_manager','ltc_staff','trade_customer'] : ['trade_customer']) as $r): ?><option value="<?= ua_h($r) ?>"><?= ua_h(portal_role_label($r)) ?></option><?php endforeach; ?></select><select class="form-select" id="ua-status" aria-label="Account status"><option value="">All statuses</option><option value="pending">Pending</option><option value="active">Active</option><option value="suspended">Suspended</option><option value="unassigned">Unassigned</option></select></div>
<p id="ua-count" aria-live="polite"><?= count($users) ?> accounts</p><div class="staff-table-scroll"><table class="ua-table"><thead><tr><th>Username</th><th>Description</th><th>Role</th><th>Account status</th><th>Email verification</th><th>Last portal login</th><th>Action</th></tr></thead><tbody>
<?php foreach ($users as $u): $role = (string)($u['role_code'] ?? ''); $status = (string)($u['account_status'] ?? 'unassigned'); ?>
<tr data-role="<?= ua_h($role) ?>" data-status="<?= ua_h($status) ?>"><th scope="row"><?= ua_h($u['username']) ?></th><td><?= ua_h($u['description'] ?? '') ?></td><td><?= ua_h(portal_role_label($role)) ?> (<?= ua_h($u['usertype']) ?>)</td><td><span class="ua-status <?= ua_h($status) ?>"><?= ua_h(ucfirst($status)) ?></span></td><td><?= ua_h($u['email_state']) ?></td><td><?= ua_h($u['last_login_at'] ?? 'Not yet recorded') ?></td><td><a class="btn btn-sm btn-outline-primary" href="staff-user-edit.php?id=<?= (int)$u['id'] ?>">Edit</a></td></tr>
<?php endforeach; ?></tbody></table></div></section></main>
<script>(function(){const search=document.getElementById('ua-search'),role=document.getElementById('ua-role'),status=document.getElementById('ua-status'),rows=[...document.querySelectorAll('.ua-table tbody tr')];function filter(){let n=0;rows.forEach(r=>{r.hidden=!!((role.value&&r.dataset.role!==role.value)||(status.value&&r.dataset.status!==status.value)||!r.textContent.toLowerCase().includes(search.value.trim().toLowerCase()));if(!r.hidden)n++;});document.getElementById('ua-count').textContent=n+' accounts';}search.addEventListener('input',filter);role.addEventListener('change',filter);status.addEventListener('change',filter);})();</script></body></html>
