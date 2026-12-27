<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$error = '';
try {
    $pdo = database(); ensureSchema($pdo); ensureSecuritySchema($pdo);
    if (currentAppUser()) { requireLogin($pdo); header('Location: ' . appLandingPage($pdo),true,303); exit; }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        enforceSameOriginPost();
        $username = trim((string)($_POST['username'] ?? ''));
        if (loginIsRateLimited($pdo, $username)) {
            $error = 'Too many unsuccessful attempts. Please wait 15 minutes before trying again.';
        } else {
            $user = null;
            if ($username !== '' && mb_strlen($username, 'UTF-8') <= 80) {
                $stmt = $pdo->prepare('SELECT id,username,password_hash,is_admin,is_active,session_version FROM mt_users WHERE LOWER(username)=LOWER(:username) LIMIT 1');
                $stmt->execute(['username' => $username]);
                $user = $stmt->fetch();
            }
            $password = (string)($_POST['password'] ?? '');
            $passwordLengthOk = mb_strlen($password, 'UTF-8') <= 256;
            $hash = (string)($user['password_hash'] ?? '$2y$10$92IXUNpkjO0OQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
            $passwordMatches = $passwordLengthOk && password_verify($password, $hash);
            if ($user && (int)$user['is_active'] === 1 && $passwordMatches) {
                clearLoginAttempts($pdo, $username);
                session_regenerate_id(true);
                $_SESSION['mt_user'] = ['id' => (int)$user['id'], 'username' => $user['username'], 'is_admin' => (int)$user['is_admin'], 'session_version' => (int)$user['session_version']];
                if (mb_strlen($password, 'UTF-8') < 12) $_SESSION['mt_must_change_password'] = true;
                recordActivity($pdo, 'login', 'Signed in', 'Session', null, null, 'Successful sign-in');
                if (!empty($_SESSION['mt_must_change_password'])) { header('Location: change-password.php',true,303); exit; }
                header('Location: ' . appLandingPage($pdo),true,303); exit;
            }
            recordFailedLoginAttempt($pdo, $username);
            recordActivity($pdo, 'login_failed', 'Failed sign-in', 'Session', null, null, 'Invalid credentials or inactive account', ['id'=>null,'username'=>'Unknown']);
            $error = 'The username or password is incorrect, or this account is inactive.';
        }
        if($error!==''){
            $_SESSION['mt_login_error']=$error;
            header('Location: login.php',true,303);exit;
        }
    }
} catch (Throwable $exception) { $error = 'Database connection failed. Start MySQL and check config/database.php.'; }
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET' && isset($_SESSION['mt_login_error'])){
    $error=(string)$_SESSION['mt_login_error'];unset($_SESSION['mt_login_error']);
}
$companyProfile = appCompanyProfile($pdo ?? null);
$companyName = htmlspecialchars($companyProfile['company_name'], ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in | <?= $companyName ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261202-brand-logo-fit">
    <link rel="stylesheet" href="assets/css/login.css?v=20261211-split-layout">
</head>
<body class="login-page">
    <main class="login-shell">
        <section class="login-card" aria-labelledby="login-title">
            <div class="login-visual" aria-hidden="true">
                <?php if (trim((string)$companyProfile['logo_path']) !== ''): ?>
                    <img src="<?= htmlspecialchars($companyProfile['logo_path'], ENT_QUOTES, 'UTF-8') ?>" alt="">
                <?php else: ?>
                    <span class="login-visual-mark">MT</span>
                <?php endif; ?>
            </div>
            <div class="login-form-panel">
            <h1 id="login-title">Sign in</h1>
            <?php if ($error !== ''): ?>
                <div class="notice notice-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <form method="post" id="signInForm">
                <label class="field">
                    <span>Username</span>
                    <input name="username" autocomplete="username" required autofocus maxlength="80">
                </label>
                <label class="field">
                    <span>Password</span>
                    <div class="login-password-control"><input id="loginPassword" name="password" type="password" autocomplete="current-password" required><button class="login-password-toggle" type="button" aria-controls="loginPassword" aria-label="Show password">Show</button></div>
                </label>
                <button class="button button-primary" type="submit">Sign in</button>
            </form>
            </div>
        </section>
    </main>
<script>
const signInForm=document.getElementById('signInForm');
const loginPassword=document.getElementById('loginPassword');
const passwordToggle=document.querySelector('.login-password-toggle');
passwordToggle.addEventListener('click',()=>{const show=loginPassword.type==='password';loginPassword.type=show?'text':'password';passwordToggle.textContent=show?'Hide':'Show';passwordToggle.setAttribute('aria-label',show?'Hide password':'Show password')});
signInForm.addEventListener('submit',()=>{const button=signInForm.querySelector('button[type="submit"]');button.disabled=true;button.textContent='Signing in…'});
</script>
</body>
</html>
