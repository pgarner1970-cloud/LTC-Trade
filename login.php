<?php
require_once __DIR__ . '/functions/account_security.php';
$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $csrf = $_POST['csrf'] ?? '';
    if (!is_string($csrf) || !hash_equals(portal_login_csrf(), $csrf)) {
        $error = 'Please refresh the page and try again.';
    } elseif ($username === '' || $password === '' || strlen($username) > 200 || strlen($password) > 1024) {
        $error = 'Enter your username and password.';
    } else {
        try {
            $pdo = \App\Db\Db::pdo();
            if (!security_rate('login', $username, 60, 10)) {
                http_response_code(429); throw new LogicException('Rate limit');
            }
            $user = portal_lookup($username);
            // Run a password check even when the username is unknown.
            $checked = password_verify($password, $user['hash'] ?? '$2y$12$8HVTYRQ2uKwcIldv71hmC.tVThcyfvU7SwM68wiivpbY2rM.9JbJa');
            if (!$user || !$checked) {
                $error = 'Invalid username or password.';
            } elseif (!portal_role_matches((string)$user['usertype'], (string)$user['role_code']) || $user['account_status'] !== 'active') {
                $error = ($user['account_status'] === 'pending') ? 'Your account is awaiting LTC approval. Please verify your email if you have not already done so.' : 'Account access is unavailable. Please contact LTC.';
            } elseif (!portal_account_active($user)) {
                $error = 'Please verify your email address before signing in.';
            } else {
                $stmt = $pdo->prepare('UPDATE tblportaluseraccess SET last_login_at=NOW() WHERE user_id=? AND account_status=\'active\'');
                $stmt->execute([$user['id']]);
                if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed');
                $_SESSION = [];
                $_SESSION['username'] = $user['username'];
                $_SESSION['usertype'] = $user['usertype'];
                $_SESSION['portal_user_id'] = (int)$user['id'];
                $_SESSION['portal_role_code'] = $user['role_code'];
                $_SESSION['portal_access_revision'] = (string)$user['access_revision'];
                $_SESSION['portal_auth_proof'] = hash('sha256', $user['hash']);
                header('Location: ' . portal_home()); exit;
            }
        } catch (LogicException $e) {
            $error = 'Too many sign-in attempts. Please try again later.';
        } catch (Throwable $e) {
            error_log('LTC portal login failure: ' . get_class($e));
            $error = 'Sign in is temporarily unavailable. Please try again later.';
        }
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>LTC Portal - Sign in</title><link rel="stylesheet" href="css/auth.css?v=20261004-1"></head>
<body class="auth-page"><main class="auth-shell"><div class="auth-wrap"><img class="auth-logo" src="ltc_logo_600w.png" alt="LTC Tyres">
<section class="auth-card"><div class="auth-head"><h1>Sign in to LTC Portal</h1><p>For LTC staff and Trade customers.</p></div><div class="auth-body">
<?php if (isset($_GET['password_changed'])): ?><div class="auth-success">Please sign in with your new password if you have just changed it.</div><?php endif; ?>
<?php if ($error): ?><div class="auth-error" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<form method="post" action="login.php">
<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(portal_login_csrf(), ENT_QUOTES, 'UTF-8'); ?>">
<div class="auth-grid">
<div class="auth-field auth-full"><label for="username">Username</label><input id="username" name="username" maxlength="50" required autocomplete="username"></div>
<div class="auth-field auth-full"><label for="password">Password</label><div class="auth-password"><input id="password" type="password" name="password" maxlength="200" required autocomplete="current-password"><button class="auth-show" type="button" data-show-password="password">Show</button></div></div>
<div class="auth-full"><button class="auth-btn" type="submit">Sign in</button></div>
</div></form>
<div class="auth-links"><a href="uforgotpass.php">Forgotten password?</a><br>Need Trade access? <a href="registeracc.php">Create an account</a></div>
</div></section></div></main><script src="js/registeracc.js?v=20261004-1"></script></body></html>
