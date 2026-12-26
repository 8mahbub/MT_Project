<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';

try {
    $pdo = database();
    ensureSchema($pdo);
    ensureSecuritySchema($pdo);
    requireLogin($pdo);
    $user = currentAppUser();
    if ($user && appLandingPage($pdo) !== 'no-access.php') {
        header('Location: ' . appLandingPage($pdo));
        exit;
    }
    recordActivityPageView($pdo);
} catch (Throwable $error) {
    header('Location: login.php');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Access Not Assigned | <?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="assets/css/app.css?v=20261202-brand-logo-fit">
    <style>.access-page{min-height:100vh;display:grid;place-items:center;padding:24px}.access-card{width:min(480px,100%);padding:34px}</style>
</head>
<body>
    <main class="access-page">
        <section class="form-card access-card">
            <div class="login-mark"><?= appCompanyBrand($pdo ?? null) ?><?= htmlspecialchars(appCompanyProfile($pdo ?? null)['company_name'], ENT_QUOTES, 'UTF-8') ?></div>
            <h1>Access not assigned</h1>
            <p class="muted-copy">Your account does not currently have access to any workspace section. Contact Admin to request access.</p>
            <a class="button button-primary button-link" href="logout.php">Sign out</a>
        </section>
    </main>
</body>
</html>
