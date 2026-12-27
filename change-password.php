<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
$error = '';
$success = '';
try {
    $pdo = database();
    ensureSchema($pdo);
    ensureSecuritySchema($pdo);
    requireLogin($pdo);
    $user = currentAppUser();
    $token = $_SESSION['mt_password_csrf'] ?? bin2hex(random_bytes(32));
    $_SESSION['mt_password_csrf'] = $token;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        enforceSameOriginPost();
        if (!hash_equals($token, (string)($_POST['csrf_token'] ?? ''))) {
            http_response_code(422);
            $error = 'The form expired. Reload this page and try again.';
        } else {
            $current = (string)($_POST['current_password'] ?? '');
            $password = (string)($_POST['new_password'] ?? '');
            $confirm = (string)($_POST['confirm_password'] ?? '');
            $query = $pdo->prepare('SELECT password_hash FROM mt_users WHERE id=:id AND is_active=1 LIMIT 1');
            $query->execute(['id' => (int)$user['id']]);
            $hash = (string)$query->fetchColumn();
            if ($hash === '' || !password_verify($current, $hash)) $error = 'Current password is incorrect.';
            elseif (mb_strlen($password, 'UTF-8') < 12) $error = 'Use a password with at least 12 characters.';
            elseif (mb_strlen($password, 'UTF-8') > 256) $error = 'Use a password with 256 characters or fewer.';
            elseif (!hash_equals($password, $confirm)) $error = 'The new passwords do not match.';
            elseif (password_verify($password, $hash)) $error = 'Choose a password different from your current password.';
            else {
                $update = $pdo->prepare('UPDATE mt_users SET password_hash=:hash,session_version=session_version+1 WHERE id=:id AND is_active=1');
                $update->execute(['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => (int)$user['id']]);
                $version = $pdo->prepare('SELECT session_version FROM mt_users WHERE id=:id');
                $version->execute(['id' => (int)$user['id']]);
                $_SESSION['mt_user']['session_version'] = (int)$version->fetchColumn();
                unset($_SESSION['mt_must_change_password'], $_SESSION['mt_password_csrf']);
                session_regenerate_id(true);
                recordActivity($pdo, 'password_change', 'Changed password', 'User', (int)$user['id'], $user['username'], 'Password changed successfully');
                header('Location: ' . appLandingPage($pdo),true,303);
                exit;
            }
        }
    }
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST' && $error!==''){
        $_SESSION['mt_password_error']=$error;header('Location: change-password.php',true,303);exit;
    }
    if(isset($_SESSION['mt_password_error'])){$error=(string)$_SESSION['mt_password_error'];unset($_SESSION['mt_password_error']);}
    $company = appCompanyProfile($pdo);
    $companyName = htmlspecialchars($company['company_name'], ENT_QUOTES, 'UTF-8');
} catch (Throwable $exception) {
    http_response_code(500);
    exit('Could not load the password page. Check the database connection and server log.');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Change password | <?= $companyName ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261202-brand-logo-fit">
    <link rel="stylesheet" href="assets/css/login.css?v=20261210-security">
</head>
<body class="login-page">
    <main class="login-shell">
        <section class="login-card" aria-labelledby="password-title">
            <div class="login-brand"><?= appCompanyBrand($pdo) ?><span><?= $companyName ?></span></div>
            <h1 id="password-title">Change password</h1>
            <?php if (!empty($_SESSION['mt_must_change_password'])): ?><div class="notice notice-error" role="status">For account safety, set a new password with at least 12 characters to continue.</div><?php endif; ?>
            <?php if ($error !== ''): ?><div class="notice notice-error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
                <label class="field"><span>Current password</span><input name="current_password" type="password" autocomplete="current-password" required></label>
                <label class="field"><span>New password <small>(at least 12 characters)</small></span><input name="new_password" type="password" autocomplete="new-password" minlength="12" required></label>
                <label class="field"><span>Confirm new password</span><input name="confirm_password" type="password" autocomplete="new-password" minlength="12" required></label>
                <button class="button button-primary" type="submit">Save new password</button>
                <?php if (empty($_SESSION['mt_must_change_password'])): ?><a class="button button-secondary button-link" href="dashboard.php">Cancel</a><?php endif; ?>
            </form>
        </section>
    </main>
</body>
</html>
