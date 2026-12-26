<?php
declare(strict_types=1);

function startAppSession(): void
{
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('mt_project_session');
    $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    session_set_cookie_params([
        'httponly' => true,
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443 || $forwardedProto === 'https',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');
        header("Content-Security-Policy: frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
    }
}

function enforceSameOriginPost(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
    $fetchSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($fetchSite === 'cross-site') {
        http_response_code(403);
        exit('Request rejected. Reload the page and try again.');
    }
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') return;
    $requestHost = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $originHost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
    $originScheme = strtolower((string)(parse_url($origin, PHP_URL_SCHEME) ?? ''));
    $hostOnly = strtolower((string)(parse_url('http://' . $requestHost, PHP_URL_HOST) ?? ''));
    $hostPort = parse_url('http://' . $requestHost, PHP_URL_PORT);
    $forwardedProto = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
    $requestScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443 || $forwardedProto === 'https' ? 'https' : 'http';
    $originPort = parse_url($origin, PHP_URL_PORT);
    $requestPort = $hostPort ?: ($requestScheme === 'https' ? 443 : 80);
    $effectiveOriginPort = $originPort ?: ($originScheme === 'https' ? 443 : 80);
    if ($originHost === '' || !in_array($originScheme, ['http','https'], true) || $originScheme !== $requestScheme || $hostOnly !== $originHost || $requestPort !== $effectiveOriginPort) {
        http_response_code(403);
        exit('Request rejected. Reload the page and try again.');
    }
}

function ensureLoginAttemptSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_login_attempts (
        attempt_key CHAR(64) NOT NULL PRIMARY KEY,
        failed_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        window_started_at DATETIME NOT NULL,
        locked_until DATETIME NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_mt_login_attempts_updated (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensureUserSessionVersionSchema(PDO $pdo): void
{
    $table = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_users'")->fetchColumn();
    if (!(int)$table) return;
    $column = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_users' AND COLUMN_NAME='session_version'")->fetchColumn();
    if (!(int)$column) $pdo->exec('ALTER TABLE mt_users ADD COLUMN session_version INT UNSIGNED NOT NULL DEFAULT 1 AFTER is_active');
}

function loginAttemptKey(string $username): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $normalized = mb_substr(mb_strtolower(trim($username), 'UTF-8'), 0, 80, 'UTF-8');
    return hash('sha256', $normalized . "\0" . $ip);
}

function loginIsRateLimited(PDO $pdo, string $username): bool
{
    ensureLoginAttemptSchema($pdo);
    $query = $pdo->prepare('SELECT locked_until FROM mt_login_attempts WHERE attempt_key=:key LIMIT 1');
    $query->execute(['key' => loginAttemptKey($username)]);
    $lockedUntil = $query->fetchColumn();
    return $lockedUntil !== false && $lockedUntil !== null && strtotime((string)$lockedUntil) > time();
}

function recordFailedLoginAttempt(PDO $pdo, string $username): void
{
    ensureLoginAttemptSchema($pdo);
    $key = loginAttemptKey($username);
    $pdo->prepare("INSERT INTO mt_login_attempts(attempt_key,failed_attempts,window_started_at,locked_until)
        VALUES(:key,1,NOW(),NULL)
        ON DUPLICATE KEY UPDATE
        failed_attempts=IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE),1,failed_attempts+1),
        locked_until=IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE),NULL,locked_until),
        window_started_at=IF(window_started_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE),NOW(),window_started_at)")->execute(['key' => $key]);
    $pdo->prepare('UPDATE mt_login_attempts SET locked_until=DATE_ADD(NOW(),INTERVAL 15 MINUTE) WHERE attempt_key=:key AND failed_attempts>=5')->execute(['key' => $key]);
}

function clearLoginAttempts(PDO $pdo, string $username): void
{
    ensureLoginAttemptSchema($pdo);
    $pdo->prepare('DELETE FROM mt_login_attempts WHERE attempt_key=:key')->execute(['key' => loginAttemptKey($username)]);
}

function ensureSecuritySchema(PDO $pdo): void
{
    ensureLoginAttemptSchema($pdo);
    ensureUserSessionVersionSchema($pdo);
    // Serialize the one-time permission/security migrations. Re-running these INSERT IGNORE
    // statements on every API poll burns auto-increment values and deadlocks concurrent requests.
    $markerKey='security_bootstrap_20261130_v1';
    $markerTable=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_security_migrations'");
    $markerTable->execute();
    if(!(int)$markerTable->fetchColumn())$pdo->exec("CREATE TABLE IF NOT EXISTS mt_security_migrations (migration_key VARCHAR(80) NOT NULL PRIMARY KEY,executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $marker=$pdo->prepare('SELECT 1 FROM mt_security_migrations WHERE migration_key=:key LIMIT 1');
    $marker->execute(['key'=>$markerKey]);
    if($marker->fetchColumn()){startAppSession();return;}
    $lock=$pdo->query("SELECT GET_LOCK('mt_project_security_bootstrap',30)")->fetchColumn();
    if((int)$lock!==1)throw new RuntimeException('Could not acquire the database security migration lock.');
    $marker->execute(['key'=>$markerKey]);
    if($marker->fetchColumn()){$pdo->query("SELECT RELEASE_LOCK('mt_project_security_bootstrap')");startAppSession();return;}

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_users (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(80) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        is_admin TINYINT(1) NOT NULL DEFAULT 0,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        session_version INT UNSIGNED NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_reminders (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        title VARCHAR(190) NOT NULL,
        details TEXT NULL,
        due_at DATETIME NULL,
        repeat_rule ENUM('once','daily','weekly') NOT NULL DEFAULT 'once',
        status ENUM('open','completed') NOT NULL DEFAULT 'open',
        notified_at DATETIME NULL,
        next_reminder_id INT UNSIGNED NULL,
        completed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_mt_reminders_user_due (user_id,status,due_at),
        CONSTRAINT fk_mt_reminders_user FOREIGN KEY (user_id) REFERENCES mt_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $priorityColumn=$pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_reminders\' AND COLUMN_NAME=\'is_important\'');
    $priorityColumn->execute();
    if (!(int)$priorityColumn->fetchColumn()) $pdo->exec('ALTER TABLE mt_reminders ADD COLUMN is_important TINYINT(1) NOT NULL DEFAULT 0 AFTER details');
    $checkedColumn=$pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_reminders\' AND COLUMN_NAME=\'is_checked\'');
    $checkedColumn->execute();
    if (!(int)$checkedColumn->fetchColumn()) $pdo->exec('ALTER TABLE mt_reminders ADD COLUMN is_checked TINYINT(1) NOT NULL DEFAULT 0 AFTER is_important');
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_reminder_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        reminder_id INT UNSIGNED NULL,
        title VARCHAR(190) NOT NULL,
        details TEXT NULL,
        due_at DATETIME NULL,
        repeat_rule ENUM('once','daily','weekly') NOT NULL DEFAULT 'once',
        completed_at DATETIME NOT NULL,
        completion_comment TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_reminder_history_user_completed (user_id,completed_at,id),
        CONSTRAINT fk_mt_reminder_history_user FOREIGN KEY (user_id) REFERENCES mt_users(id) ON DELETE CASCADE,
        CONSTRAINT fk_mt_reminder_history_reminder FOREIGN KEY (reminder_id) REFERENCES mt_reminders(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (['mt_reminders','mt_reminder_history'] as $reminderTable) {
        $dueColumn=$pdo->prepare('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND COLUMN_NAME=\'due_at\'');
        $dueColumn->execute(['table'=>$reminderTable]);
        if (strtoupper((string)$dueColumn->fetchColumn()) !== 'YES') $pdo->exec("ALTER TABLE `$reminderTable` MODIFY due_at DATETIME NULL");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_reminder_notifications (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        reminder_id INT UNSIGNED NULL,
        title VARCHAR(190) NOT NULL,
        details TEXT NULL,
        due_at DATETIME NOT NULL,
        is_read TINYINT(1) NOT NULL DEFAULT 0,
        read_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_reminder_notifications_user_read (user_id,is_read,id),
        KEY idx_mt_reminder_notifications_reminder (reminder_id),
        CONSTRAINT fk_mt_reminder_notifications_user FOREIGN KEY (user_id) REFERENCES mt_users(id) ON DELETE CASCADE,
        CONSTRAINT fk_mt_reminder_notifications_reminder FOREIGN KEY (reminder_id) REFERENCES mt_reminders(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_user_permissions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        module_key VARCHAR(40) NOT NULL,
        can_view TINYINT(1) NOT NULL DEFAULT 0,
        can_add TINYINT(1) NOT NULL DEFAULT 0,
        can_edit TINYINT(1) NOT NULL DEFAULT 0,
        can_delete TINYINT(1) NOT NULL DEFAULT 0,
        UNIQUE KEY uq_mt_user_permission (user_id,module_key),
        CONSTRAINT fk_mt_user_permission_user FOREIGN KEY (user_id) REFERENCES mt_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_activity_logs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NULL,
        username VARCHAR(80) NOT NULL,
        action_key VARCHAR(80) NOT NULL,
        action_label VARCHAR(160) NOT NULL,
        entity_type VARCHAR(60) NULL,
        entity_id BIGINT UNSIGNED NULL,
        entity_label VARCHAR(190) NULL,
        page VARCHAR(190) NULL,
        request_method VARCHAR(10) NOT NULL DEFAULT 'GET',
        ip_address VARCHAR(45) NULL,
        device_label VARCHAR(120) NULL,
        user_agent VARCHAR(500) NULL,
        details VARCHAR(500) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_activity_created (created_at,id),
        KEY idx_mt_activity_user_created (user_id,created_at),
        KEY idx_mt_activity_action_created (action_key,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_user_data_access (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        grantee_id INT UNSIGNED NOT NULL,
        owner_id INT UNSIGNED NOT NULL,
        module_key VARCHAR(40) NOT NULL,
        can_view TINYINT(1) NOT NULL DEFAULT 1,
        can_edit TINYINT(1) NOT NULL DEFAULT 0,
        can_delete TINYINT(1) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_user_data_access (grantee_id,owner_id,module_key),
        CONSTRAINT fk_mt_user_data_grantee FOREIGN KEY (grantee_id) REFERENCES mt_users(id) ON DELETE CASCADE,
        CONSTRAINT fk_mt_user_data_owner FOREIGN KEY (owner_id) REFERENCES mt_users(id) ON DELETE CASCADE,
        KEY idx_mt_user_data_owner_module (owner_id,module_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Move saved module permissions to the renamed Task Orders module without losing access settings.
    $pdo->exec("UPDATE mt_user_permissions target
        INNER JOIN mt_user_permissions legacy ON legacy.user_id=target.user_id AND legacy.module_key='purchase_orders'
        SET target.can_view=GREATEST(target.can_view,legacy.can_view),target.can_add=GREATEST(target.can_add,legacy.can_add),target.can_edit=GREATEST(target.can_edit,legacy.can_edit),target.can_delete=GREATEST(target.can_delete,legacy.can_delete)
        WHERE target.module_key='task_orders'");
    $pdo->exec("INSERT INTO mt_user_permissions (user_id,module_key,can_view,can_add,can_edit,can_delete)
        SELECT legacy.user_id,'task_orders',legacy.can_view,legacy.can_add,legacy.can_edit,legacy.can_delete FROM mt_user_permissions legacy
        WHERE legacy.module_key='purchase_orders' AND NOT EXISTS (SELECT 1 FROM mt_user_permissions current WHERE current.user_id=legacy.user_id AND current.module_key='task_orders')");
    $pdo->exec("DELETE FROM mt_user_permissions WHERE module_key='purchase_orders'");
    $pdo->exec("INSERT INTO mt_user_permissions (user_id,module_key,can_view,can_add,can_edit,can_delete)
        SELECT legacy.user_id,'requisitions',legacy.can_view,legacy.can_add,legacy.can_edit,legacy.can_delete FROM mt_user_permissions legacy
        WHERE legacy.module_key='task_orders' AND NOT EXISTS (SELECT 1 FROM mt_user_permissions current WHERE current.user_id=legacy.user_id AND current.module_key='requisitions')");
    $pdo->exec("INSERT INTO mt_user_permissions (user_id,module_key,can_view,can_add,can_edit,can_delete)
        SELECT legacy.user_id,'materials_details',legacy.can_view,legacy.can_add,legacy.can_edit,legacy.can_delete FROM mt_user_permissions legacy
        WHERE legacy.module_key='requisitions' AND NOT EXISTS (SELECT 1 FROM mt_user_permissions current WHERE current.user_id=legacy.user_id AND current.module_key='materials_details')");
    $pdo->exec("UPDATE mt_user_data_access target
        INNER JOIN mt_user_data_access legacy ON legacy.grantee_id=target.grantee_id AND legacy.owner_id=target.owner_id AND legacy.module_key='purchase_orders'
        SET target.can_view=GREATEST(target.can_view,legacy.can_view),target.can_edit=GREATEST(target.can_edit,legacy.can_edit),target.can_delete=GREATEST(target.can_delete,legacy.can_delete)
        WHERE target.module_key='task_orders'");
    $pdo->exec("INSERT INTO mt_user_data_access (grantee_id,owner_id,module_key,can_view,can_edit,can_delete)
        SELECT legacy.grantee_id,legacy.owner_id,'task_orders',legacy.can_view,legacy.can_edit,legacy.can_delete FROM mt_user_data_access legacy
        WHERE legacy.module_key='purchase_orders' AND NOT EXISTS (SELECT 1 FROM mt_user_data_access current WHERE current.grantee_id=legacy.grantee_id AND current.owner_id=legacy.owner_id AND current.module_key='task_orders')");
    $pdo->exec("DELETE FROM mt_user_data_access WHERE module_key='purchase_orders'");
    $pdo->exec("INSERT INTO mt_user_data_access (grantee_id,owner_id,module_key,can_view,can_edit,can_delete)
        SELECT legacy.grantee_id,legacy.owner_id,'requisitions',legacy.can_view,legacy.can_edit,legacy.can_delete FROM mt_user_data_access legacy
        WHERE legacy.module_key='task_orders' AND NOT EXISTS (SELECT 1 FROM mt_user_data_access current WHERE current.grantee_id=legacy.grantee_id AND current.owner_id=legacy.owner_id AND current.module_key='requisitions')");
    $pdo->exec("INSERT INTO mt_user_data_access (grantee_id,owner_id,module_key,can_view,can_edit,can_delete)
        SELECT legacy.grantee_id,legacy.owner_id,'materials_details',legacy.can_view,legacy.can_edit,legacy.can_delete FROM mt_user_data_access legacy
        WHERE legacy.module_key='requisitions' AND NOT EXISTS (SELECT 1 FROM mt_user_data_access current WHERE current.grantee_id=legacy.grantee_id AND current.owner_id=legacy.owner_id AND current.module_key='materials_details')");
    // Record-level grants are replaced by module-wide user-to-user access policies.
    $pdo->exec('DROP TABLE IF EXISTS mt_record_access');

    $findUser = $pdo->prepare('SELECT id FROM mt_users WHERE username=:username LIMIT 1');
    $seed = $pdo->prepare('INSERT INTO mt_users (username,password_hash,is_admin,is_active) VALUES (:username,:hash,:admin,1)');
    foreach ([['Admin', 1], ['Mahbub', 0], ['Ibrahim', 0]] as [$username, $admin]) {
        $findUser->execute(['username'=>$username]);
        if (!$findUser->fetchColumn()) $seed->execute(['username' => $username, 'hash' => password_hash('1234', PASSWORD_DEFAULT), 'admin' => $admin]);
    }
    // The seeded Admin account must keep its administrator role even if it existed before this security setup.
    $pdo->exec("UPDATE mt_users SET is_admin=1,is_active=1 WHERE username='Admin'");
    $adminId=(int)$pdo->query("SELECT id FROM mt_users WHERE is_admin=1 ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_security_migrations (migration_key VARCHAR(80) NOT NULL PRIMARY KEY, executed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $migration=$pdo->prepare('SELECT 1 FROM mt_security_migrations WHERE migration_key=:key LIMIT 1');
    $migration->execute(['key'=>'activity_user_agent_cleanup_v1']);
    if (!$migration->fetchColumn()) {
        $pdo->exec('UPDATE mt_activity_logs SET user_agent=NULL WHERE user_agent IS NOT NULL');
        $pdo->prepare('INSERT INTO mt_security_migrations (migration_key) VALUES (:key)')->execute(['key'=>'activity_user_agent_cleanup_v1']);
    }
    $migration->execute(['key'=>'todo_history_backfill_v1']);
    if (!$migration->fetchColumn()) {
        $pdo->exec("INSERT INTO mt_reminder_history(user_id,reminder_id,title,details,due_at,repeat_rule,completed_at,completion_comment)
            SELECT r.user_id,r.id,r.title,r.details,r.due_at,r.repeat_rule,COALESCE(r.completed_at,r.updated_at),NULL
            FROM mt_reminders r WHERE r.status='completed' AND NOT EXISTS (SELECT 1 FROM mt_reminder_history h WHERE h.reminder_id=r.id)");
        $pdo->prepare('INSERT INTO mt_security_migrations (migration_key) VALUES (:key)')->execute(['key'=>'todo_history_backfill_v1']);
    }
    $migration->execute(['key'=>'record_ownership_v1']);
    if (!$migration->fetchColumn()) {
        foreach(['companies','customers','items','departments','employees','mt_task_orders','mt_bills','mt_money_receipts'] as $table){
            $check=$pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND COLUMN_NAME=\'created_by\'');
            $check->execute(['table'=>$table]);
            if(!(int)$check->fetchColumn())$pdo->exec("ALTER TABLE `$table` ADD COLUMN created_by INT UNSIGNED NULL");
            $pdo->exec("UPDATE `$table` SET created_by=$adminId WHERE created_by IS NULL");
        }
        foreach ([['companies','uq_companies_name','uq_companies_owner_name','company_name'], ['departments','uq_departments_name','uq_departments_owner_name','department_name']] as [$table,$oldIndex,$ownerIndex,$column]) {
            $old=$pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND INDEX_NAME=:idx');
            $old->execute(['table'=>$table,'idx'=>$oldIndex]);
            if ((int)$old->fetchColumn()) $pdo->exec("ALTER TABLE `$table` DROP INDEX `$oldIndex`");
            $new=$pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND INDEX_NAME=:idx');
            $new->execute(['table'=>$table,'idx'=>$ownerIndex]);
            if (!(int)$new->fetchColumn()) $pdo->exec("ALTER TABLE `$table` ADD UNIQUE KEY `$ownerIndex` (created_by, `$column`)");
        }
        $pdo->prepare('INSERT INTO mt_security_migrations (migration_key) VALUES (:key)')->execute(['key'=>'record_ownership_v1']);
    }
    $pdo->prepare('INSERT INTO mt_security_migrations (migration_key) VALUES (:key)')->execute(['key'=>$markerKey]);
    $pdo->query("SELECT RELEASE_LOCK('mt_project_security_bootstrap')");
    startAppSession();
}

function currentAppUser(): ?array
{
    startAppSession();
    return isset($_SESSION['mt_user']) && is_array($_SESSION['mt_user']) ? $_SESSION['mt_user'] : null;
}

function activityDeviceLabel(string $userAgent): string
{
    $device = preg_match('/ipad|tablet/i', $userAgent) ? 'Tablet' : (preg_match('/mobile|iphone|android/i', $userAgent) ? 'Mobile' : 'Computer');
    $os = match (true) {
        preg_match('/windows/i', $userAgent) === 1 => 'Windows',
        preg_match('/android/i', $userAgent) === 1 => 'Android',
        preg_match('/iphone|ipad|ios/i', $userAgent) === 1 => 'iOS',
        preg_match('/mac os|macintosh/i', $userAgent) === 1 => 'macOS',
        preg_match('/linux/i', $userAgent) === 1 => 'Linux',
        default => 'Unknown OS',
    };
    $browser = match (true) {
        preg_match('/edg\//i', $userAgent) === 1 => 'Edge',
        preg_match('/opr\//i', $userAgent) === 1 => 'Opera',
        preg_match('/chrome\//i', $userAgent) === 1 => 'Chrome',
        preg_match('/firefox\//i', $userAgent) === 1 => 'Firefox',
        preg_match('/safari\//i', $userAgent) === 1 => 'Safari',
        default => 'Browser unknown',
    };
    return $device . ' · ' . $os . ' · ' . $browser;
}

function recordActivity(PDO $pdo, string $actionKey, ?string $actionLabel = null, ?string $entityType = null, ?int $entityId = null, ?string $entityLabel = null, ?string $details = null, ?array $actorOverride = null): void
{
    try {
        $actor = $actorOverride ?? currentAppUser();
        if (!$actor && $actionKey !== 'login_failed') return;
        $username = trim((string)($actor['username'] ?? 'Unknown'));
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) === false) $ip = '';
        $agent = substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 500);
        $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $refererHost = $referer !== '' ? (string)(parse_url($referer, PHP_URL_HOST) ?? '') : '';
        $requestHost = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
        $refererPath = $referer !== '' ? (string)(parse_url($referer, PHP_URL_PATH) ?? '') : '';
        if ($actionKey !== 'page_view' && $refererHost !== '' && strcasecmp($refererHost, (string)$requestHost) === 0 && $refererPath !== '') $page = basename($refererPath);
        $method = strtoupper(substr((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 10));
        $insert = $pdo->prepare('INSERT INTO mt_activity_logs (user_id,username,action_key,action_label,entity_type,entity_id,entity_label,page,request_method,ip_address,device_label,user_agent,details) VALUES (:user_id,:username,:action_key,:action_label,:entity_type,:entity_id,:entity_label,:page,:method,:ip,:device,:agent,:details)');
        $insert->execute([
            'user_id' => isset($actor['id']) && (int)$actor['id'] > 0 ? (int)$actor['id'] : null,
            'username' => mb_substr($username !== '' ? $username : 'Unknown', 0, 80),
            'action_key' => mb_substr($actionKey, 0, 80),
            'action_label' => mb_substr($actionLabel ?: $actionKey, 0, 160),
            'entity_type' => $entityType !== null ? mb_substr($entityType, 0, 60) : null,
            'entity_id' => $entityId && $entityId > 0 ? $entityId : null,
            'entity_label' => $entityLabel !== null ? mb_substr($entityLabel, 0, 190) : null,
            'page' => $page !== '' ? mb_substr($page, 0, 190) : null,
            'method' => $method,
            'ip' => $ip !== '' ? $ip : null,
            'device' => activityDeviceLabel($agent),
            'agent' => null,
            'details' => $details !== null ? mb_substr($details, 0, 500) : null,
        ]);
    } catch (Throwable $error) {
        // Audit logging must not interrupt the requested application action.
    }
}

function recordActivityPageView(PDO $pdo): void
{
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($page === '' || in_array($page, ['login.php', 'logout.php', 'activities.php', 'index.php'], true)) return;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || isset($_GET['action']) || isset($_POST['action'])) return;
    recordActivity($pdo, 'page_view', 'Viewed page', 'Page', null, $page);
}

/** Store business mutations in the report's own dataset. Page visits and navigation never enter this report. */
function recordBusinessReportEvent(PDO $pdo, string $action, array $response): void
{
    if (($response['success'] ?? true) === false) return;
    $events = [
        'save_task_order'=>['task_order','Task Order created or updated','mt_task_orders','to_number'],
        'delete_task_order'=>['task_order','Task Order deleted','mt_task_orders','to_number'],
        'save_requisition'=>['task_order','Requisition created','mt_requisitions','requisition_number'],
        'update_requisition'=>['task_order','Requisition updated','mt_requisitions','requisition_number'],
        'delete_requisition'=>['task_order','Requisition deleted','mt_requisitions','requisition_number'],
        'save_bill'=>['bill','Bill created or updated','mt_bills','bill_number'],
        'save_bill_status'=>['bill','Bill status updated','mt_bills','bill_number'],
        'save_bill_correction'=>['bill','Bill corrected','mt_bills','bill_number'],
        'set_bill_issue'=>['bill','Bill issue recorded','mt_bills','bill_number'],
        'add_bill_payment'=>['payment','Payment collected','mt_bills','bill_number'],
        'save_client_payment'=>['payment','Client payment recorded','customers','customer_name'],
        'save_delivery_challan'=>['delivery','Delivery challan created','mt_delivery_challans','challan_number'],
        'receive_delivery_challan'=>['delivery','Delivery marked received','mt_delivery_challans','challan_number'],
        'update_delivery_challan'=>['delivery','Delivery status updated','mt_delivery_challans','challan_number'],
        'save_delivery_comment'=>['delivery','Delivery follow-up updated','mt_delivery_challans','challan_number'],
        'save_employee_assignment'=>['job_follow_up','Work assigned to employee',null,null],
        'update_employee_assignment'=>['job_follow_up','Employee assignment updated',null,null],
        'save_employee_assignment_progress'=>['job_follow_up','Employee work progress updated',null,null],
        'bulk_update_item_assignments'=>['job_follow_up','Work status updated for assigned people',null,null],
        'save_item'=>['other','Item created or updated','items','item_name'],
        'save_client'=>['client_communication','Client record created or updated','customers','customer_name'],
        'save_customer'=>['client_communication','Client record created or updated','customers','customer_name'],
        'delete_customer'=>['client_communication','Client record deleted','customers','customer_name'],
        'save_employee'=>['office_work','Employee record created or updated','employees','employee_name'],
        'delete_employee'=>['office_work','Employee record deleted','employees','employee_name'],
        'delete_item'=>['other','Item deleted','items','item_name'],
        'delete_bill'=>['bill','Bill deleted','mt_bills','bill_number'],
        'delete_delivery_challan'=>['delivery','Delivery challan deleted','mt_delivery_challans','challan_number'],
        'save_material_detail'=>['other','Material detail created or updated','mt_requisition_materials','item_name'],
    ];
    if (!isset($events[$action]) || !currentAppUser()) return;
    try {
        static $reportSchemaReady=false;
        if(!$reportSchemaReady){
            $tableCheck=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_daily_report_entries'");
            if(!(int)$tableCheck->fetchColumn())$pdo->exec("CREATE TABLE mt_daily_report_entries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT UNSIGNED NOT NULL, activity_date DATE NOT NULL, activity_time TIME NULL,
                category VARCHAR(100) NOT NULL DEFAULT 'other', title VARCHAR(190) NOT NULL, details TEXT NULL, note TEXT NULL,
                reference_label VARCHAR(190) NULL, follow_up_date DATE NULL,
                follow_up_status ENUM('not_required','pending','done') NOT NULL DEFAULT 'not_required',
                amount DECIMAL(14,2) NULL, source_type ENUM('manual','business_event') NOT NULL DEFAULT 'manual',
                event_key VARCHAR(80) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_mt_daily_entry_user_date (user_id,activity_date,id),
                KEY idx_mt_daily_entry_followup (user_id,follow_up_status,follow_up_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $columnCheck=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_daily_report_entries' AND COLUMN_NAME='source_type'");
            if(!(int)$columnCheck->fetchColumn())$pdo->exec("ALTER TABLE mt_daily_report_entries ADD COLUMN source_type ENUM('manual','business_event') NOT NULL DEFAULT 'manual', ADD COLUMN event_key VARCHAR(80) NULL");
            $categoryCheck=$pdo->query("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_daily_report_entries' AND COLUMN_NAME='category'");
            if((int)$categoryCheck->fetchColumn()<100)$pdo->exec('ALTER TABLE mt_daily_report_entries MODIFY category VARCHAR(100) NOT NULL DEFAULT \'other\'');
            $noteCheck=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_daily_report_entries' AND COLUMN_NAME='note'");
            if(!(int)$noteCheck->fetchColumn())$pdo->exec('ALTER TABLE mt_daily_report_entries ADD COLUMN note TEXT NULL AFTER details');
            $reportSchemaReady=true;
        }
        [$category,$title,$table,$labelColumn]=$events[$action];$computedAmount=null;
        if($action==='update_delivery_challan'){$category='job_follow_up';$title='Follow-up: delivery challan updated';}
        elseif($action==='save_delivery_comment'){$category='job_follow_up';$title='Follow-up: delivery status updated';}
        elseif($action==='receive_delivery_challan'){$title='Delivery follow-up: challan marked received';}
        $id=(int)($response['id']??$response['bill_id']??$response['challan_id']??$response['requisition_id']??$_POST['id']??$_POST['bill_id']??$_POST['challan_id']??$_POST['client_id']??0);
        $reference='';
        foreach(['to_number','task_order_number','bill_number','challan_number','requisition_number','reference_label','project_name','customer_name','client_name','item_name'] as $key){
            $value=$response[$key]??$_POST[$key]??'';
            if(is_scalar($value)&&trim((string)$value)!==''){$reference=trim((string)$value);break;}
        }
        if($reference===''&&$table&&$labelColumn&&$id>0){
            $lookup=$pdo->prepare("SELECT `$labelColumn` FROM `$table` WHERE id=:id LIMIT 1");$lookup->execute(['id'=>$id]);$found=$lookup->fetchColumn();if($found!==false)$reference=trim((string)$found);
        }
        if($reference===''&&$id>0)$reference=ucfirst(str_replace('_',' ',$category)).' #'.$id;
        $detailParts=[];
        foreach(['status','status_code','title','details','progress_note','note','comment','reason','issue_reason','edit_reason','remarks','description','delivery_comment','payment_method','payment_amount','discount_amount','amount','amount_total','total_amount','quantity','is_delivered','production_status','delivery_at','order_type','project_name'] as $key){
            $value=$_POST[$key]??null;if(is_scalar($value)&&trim((string)$value)!=='')$detailParts[]=ucwords(str_replace('_',' ',$key)).': '.trim((string)$value);
        }
        if(isset($response['message'])&&is_scalar($response['message'])&&!in_array($action,['add_bill_payment','save_client_payment'],true))$detailParts[]=(string)$response['message'];
        if($id>0&&$action==='save_task_order'){
            $q=$pdo->prepare('SELECT t.project_name,t.to_number,c.customer_name,co.company_name FROM mt_task_orders t LEFT JOIN customers c ON c.id=t.client_id LEFT JOIN companies co ON co.id=c.company_id WHERE t.id=:id LIMIT 1');$q->execute(['id'=>$id]);$order=$q->fetch();
            if($order){$reference=trim((string)($order['to_number']?:'TO #'.$id));
                $items=$pdo->prepare('SELECT item_name,quantity,unit FROM mt_task_order_items WHERE task_order_id=:id ORDER BY serial_no,id');$items->execute(['id'=>$id]);$itemLines=[];foreach($items->fetchAll() as $itemLine){$qty=rtrim(rtrim(number_format((float)$itemLine['quantity'],3,'.',''),'0'),'.');$itemLines[]=trim((string)$itemLine['item_name']).' x '.$qty.($itemLine['unit']?' '.$itemLine['unit']:'');}$detailParts=[];if(trim((string)$order['project_name'])!=='')$detailParts[]=trim((string)$order['project_name']);if($itemLines)$detailParts[]=implode(', ',$itemLines);
            }
            if(empty($_POST['id'])){$category='task_order';$title='Task Order created';}else{$category='job_follow_up';$title='Follow-up: Task Order updated';$changedStatus=trim((string)($_POST['production_status']??''));if($changedStatus!=='')$title.=' - '.$changedStatus;}
        }
        if($id>0&&in_array($action,['save_bill','save_bill_correction'],true)){
            $q=$pdo->prepare('SELECT b.bill_number,b.total_amount,COALESCE(co.company_name,c.customer_name) AS client_name FROM mt_bills b LEFT JOIN customers c ON c.id=b.client_id LEFT JOIN companies co ON co.id=COALESCE(b.company_id,c.company_id) WHERE b.id=:id LIMIT 1');$q->execute(['id'=>$id]);$bill=$q->fetch();if($bill){$reference=trim((string)($bill['bill_number']?:'Bill #'.$id));$items=$pdo->prepare('SELECT COUNT(*) FROM mt_bill_items WHERE bill_id=:id');$items->execute(['id'=>$id]);$itemCount=(int)$items->fetchColumn();$detailParts=[];$detailParts[]=($bill['client_name']?:'Not applicable').' | '.$itemCount.' item'.($itemCount===1?'':'s');$computedAmount=(float)$bill['total_amount'];}
            if($action==='save_bill')$title=empty($_POST['id'])?'Bill created':'Bill updated';
        }
        if($id>0&&$action==='add_bill_payment'){
            $q=$pdo->prepare('SELECT bill_number FROM mt_bills WHERE id=:id LIMIT 1');$q->execute(['id'=>$id]);$found=$q->fetchColumn();if($found!==false)$reference=(string)$found;
        }
        if($id>0&&in_array($action,['save_delivery_challan','update_delivery_challan','save_delivery_comment','receive_delivery_challan'],true)){
            $q=$pdo->prepare('SELECT challan_number,delivery_comment FROM mt_delivery_challans WHERE id=:id LIMIT 1');$q->execute(['id'=>$id]);$challan=$q->fetch();
            if($challan){$reference=(string)$challan['challan_number'];if(trim((string)$challan['delivery_comment'])!=='')$detailParts[]='Delivery note: '.$challan['delivery_comment'];$items=$pdo->prepare('SELECT item_name,size_text,quantity,unit FROM mt_delivery_challan_items WHERE challan_id=:id ORDER BY serial_no,id');$items->execute(['id'=>$id]);$lines=[];foreach($items->fetchAll() as $line)$lines[]=$line['item_name'].($line['size_text']?' ('.$line['size_text'].')':'').' x '.$line['quantity'].' '.$line['unit'];if($lines)$detailParts[]='Delivered items: '.implode('; ',$lines);}
        }
        if(in_array($action,['save_employee_assignment','update_employee_assignment','save_employee_assignment_progress','bulk_update_item_assignments'],true)){
            $assignmentId=(int)($_POST['assignment_id']??$_POST['id']??0);$orderId=(int)($_POST['task_order_id']??0);
            if($assignmentId>0){$q=$pdo->prepare('SELECT wa.title,wa.details,t.to_number,t.project_name FROM mt_employee_assignments wa LEFT JOIN mt_task_orders t ON t.id=wa.task_order_id WHERE wa.id=:id LIMIT 1');$q->execute(['id'=>$assignmentId]);$assignment=$q->fetch();if($assignment){$title=(string)$assignment['title']?:$title;if(trim((string)$assignment['details'])!=='')$detailParts[]='Assigned work: '.$assignment['details'];$reference=trim((string)($assignment['to_number']?:$assignment['project_name']));}}
            elseif($orderId>0){$q=$pdo->prepare('SELECT to_number,project_name FROM mt_task_orders WHERE id=:id LIMIT 1');$q->execute(['id'=>$orderId]);$order=$q->fetch();if($order)$reference=trim((string)($order['to_number']?:$order['project_name']));if(trim((string)($_POST['title']??''))!=='')$title=trim((string)$_POST['title']);}
        }
        $details=mb_substr(implode(' | ',array_unique($detailParts)),0,10000);
        $amount=$computedAmount;if($action!=='save_task_order')foreach(['payment_amount','amount_total','amount','total_amount'] as $key){$value=$_POST[$key]??$response[$key]??null;if(is_numeric($value)){$amount=(float)$value;break;}}
        if($amount===null&&$id>0&&in_array($action,['save_bill','save_bill_correction'],true)){$q=$pdo->prepare('SELECT total_amount FROM mt_bills WHERE id=:id LIMIT 1');$q->execute(['id'=>$id]);$value=$q->fetchColumn();if($value!==false)$amount=(float)$value;}
        $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Dhaka'));$reportDate=$now->format('Y-m-d');
        if(in_array($action,['add_bill_payment','save_client_payment'],true)){$paymentDate=trim((string)($_POST['payment_date']??''));$parsedDate=DateTimeImmutable::createFromFormat('!Y-m-d',$paymentDate,new DateTimeZone('Asia/Dhaka'));$dateErrors=DateTimeImmutable::getLastErrors();if($parsedDate&&(!$dateErrors||(!$dateErrors['warning_count']&&!$dateErrors['error_count']))&&$parsedDate->format('Y-m-d')===$paymentDate)$reportDate=$paymentDate;}
        $insert=$pdo->prepare("INSERT INTO mt_daily_report_entries(user_id,activity_date,activity_time,category,title,details,reference_label,amount,source_type,event_key) VALUES(:user,:day,:time,:category,:title,:details,:reference,:amount,'business_event',:event)");
        $insert->execute(['user'=>currentOwnerId(),'day'=>$reportDate,'time'=>$now->format('H:i:s'),'category'=>$category,'title'=>$title,'details'=>$details?:null,'reference'=>$reference?:null,'amount'=>$amount,'event'=>mb_substr($action,0,80)]);
    } catch (Throwable $error) {
        error_log('[mt_project] Business report event could not be saved: '.$error->getMessage());
    }
}

function recordApiActivity(PDO $pdo, string $action, array $response): void
{
    if (!preg_match('/^(save|update|delete|add|complete|set|receive|mark|create|remove|assign|revoke)_/', $action)) return;
    $type = match (true) {
        str_contains($action, 'delivery_challan') => 'Delivery Challan',
        str_contains($action, 'material_detail') || str_contains($action, 'material_price') => 'Material Details',
        str_contains($action, 'requisition') => 'Requisition',
        str_contains($action, 'task_order') || str_contains($action, 'to_') => 'Task Order',
        str_contains($action, 'payment') || str_contains($action, 'receipt') || str_contains($action, 'discount') => 'Payment',
        str_contains($action, 'bill') => 'Bill',
        str_contains($action, 'user') || str_contains($action, 'permission') => 'User',
        str_contains($action, 'company_profile') => 'Company Profile',
        str_contains($action, 'customer') || str_contains($action, 'company') => 'Client / Company',
        str_contains($action, 'item') => 'Item',
        str_contains($action, 'employee') || str_contains($action, 'department') => 'Employee / Department',
        str_contains($action, 'reminder') => 'Reminder',
        default => 'Record',
    };
    $id = 0;
    foreach (['id','task_order_id','challan_id','bill_id','payment_id','receipt_id','user_id','employee_id','item_id','client_id','company_id'] as $key) {
        $candidate = (int)($response[$key] ?? $_POST[$key] ?? 0);
        if ($candidate > 0) { $id = $candidate; break; }
    }
    if ($id < 1) foreach (['company','department'] as $nested) { $candidate=(int)($response[$nested]['id']??0); if($candidate>0){$id=$candidate;break;} }
    $existingId = 0;
    foreach (['id','task_order_id','challan_id','bill_id','user_id','employee_id','item_id','client_id'] as $key) $existingId = max($existingId, (int)($_POST[$key] ?? 0));
    $verb = match (true) {
        str_starts_with($action, 'delete_') || str_starts_with($action, 'remove_') => 'Deleted',
        str_starts_with($action, 'complete_') => 'Completed',
        str_starts_with($action, 'receive_') => 'Recorded receipt for',
        str_starts_with($action, 'add_') => 'Added',
        str_starts_with($action, 'save_') && ($existingId > 0 || $action === 'save_company_profile') => 'Updated',
        str_starts_with($action, 'update_') || str_starts_with($action, 'set_') || str_starts_with($action, 'mark_') => 'Updated',
        default => 'Created',
    };
    $label = $action === 'save_delivery_comment' ? 'Updated delivery status/comment' : $verb . ' ' . $type;
    $entityLabel = null;
    foreach (['challan_number','bill_number','receipt_number','requisition_number','to_number'] as $key) if (!empty($response[$key])) { $entityLabel = (string)$response[$key]; break; }
    if ($entityLabel === null) {
        $labelKey = match ($type) {
            'Task Order' => !empty($_POST['to_number']) ? 'to_number' : 'project_name',
            'Material Details' => 'item_name',
            'Client / Company' => !empty($_POST['customer_name']) ? 'customer_name' : 'company_name',
            'Item' => 'item_name',
            'Employee / Department' => !empty($_POST['employee_name']) ? 'employee_name' : 'department_name',
            'User' => 'username',
            default => '',
        };
        if ($labelKey !== '' && !empty($_POST[$labelKey])) $entityLabel = (string)$_POST[$labelKey];
        elseif ($type === 'Bill' && $id > 0) $entityLabel = 'BILL-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
        elseif ($type === 'Payment' && $id > 0) $entityLabel = 'Payment #' . $id;
    }
    if ($entityLabel === null && $id > 0) $entityLabel = $type . ' #' . $id;
    recordActivity($pdo, $action, $label, $type, $id ?: null, $entityLabel, 'API action: ' . $action);
}

function appModules(): array
{
    return [
        'clients' => 'Clients', 'items' => 'Items', 'employees' => 'Employees',
        'task_orders' => 'Task Orders', 'requisitions' => 'Requisitions', 'materials_details' => 'Materials Details', 'bills' => 'Bills', 'payments' => 'Payments',
    ];
}

function appCompanyProfile(?PDO $pdo = null): array
{
    static $profile = null;
    if ($profile !== null) return $profile;
    $profile = ['company_name'=>'Media Trade','address'=>'','phone'=>'','email'=>'','logo_path'=>''];
    if (!$pdo) return $profile;
    try {
        $stmt=$pdo->query("SELECT setting_key,setting_value FROM mt_app_settings WHERE setting_key IN ('company_name','address','phone','email','logo_path')");
        foreach($stmt->fetchAll() as $row){$key=(string)$row['setting_key'];if(array_key_exists($key,$profile))$profile[$key]=(string)($row['setting_value']??'');}
    } catch(Throwable $error) {
        // Keep the default profile visible if the settings table is not available yet.
    }
    if(trim($profile['company_name'])==='')$profile['company_name']='Media Trade';
    return $profile;
}

function appCompanyBrand(?PDO $pdo = null): string
{
    $profile=appCompanyProfile($pdo);$logo=trim($profile['logo_path']);
    if($logo==='')return '<span class="brand-mark">MT</span>';
    return '<span class="brand-mark brand-mark-image"><img src="'.htmlspecialchars($logo,ENT_QUOTES,'UTF-8').'" alt=""></span>';
}

function appCompanyTopbarMark(?PDO $pdo = null): string
{
    $profile=appCompanyProfile($pdo);$logo=trim($profile['logo_path']);
    if($logo!=='')return '<span class="topbar-user topbar-company-mark"><img src="'.htmlspecialchars($logo,ENT_QUOTES,'UTF-8').'" alt="Company logo"></span>';
    $words=preg_split('/\s+/u',trim($profile['company_name']))?:[];$initials='';
    foreach($words as $word){if($word!=='')$initials.=mb_substr($word,0,1);if(mb_strlen($initials)>=2)break;}
    if($initials==='')$initials='MT';
    return '<span class="topbar-user topbar-company-mark">'.htmlspecialchars(mb_strtoupper($initials),ENT_QUOTES,'UTF-8').'</span>';
}

function appRecordTables(): array
{
    return [
        'clients' => ['table'=>'customers','label'=>'customer_name'],
        'items' => ['table'=>'items','label'=>'item_name'],
        'employees' => ['table'=>'employees','label'=>'employee_name'],
        'task_orders' => ['table'=>'mt_task_orders','label'=>'project_name'],
        'requisitions' => ['table'=>'mt_requisitions','label'=>'requisition_number'],
        'materials_details' => ['table'=>'mt_requisition_materials','label'=>'item_name'],
        'bills' => ['table'=>'mt_bills','label'=>'bill_number'],
        'payments' => ['table'=>'mt_money_receipts','label'=>'receipt_number'],
    ];
}

function recordModuleForAlias(string $alias): ?string
{
    return match ($alias) {
        'customers','c' => 'clients', 'items' => 'items', 'employees','e' => 'employees', 'departments','d' => 'employees', 'mt_employee_assignments','wa' => 'employees',
        'mt_task_orders','task_order','task_orders' => 'task_orders', 'mt_requisitions','req','requisition' => 'requisitions', 'mt_requisition_materials','mat','material','materials_details' => 'materials_details', 'mt_bills','b' => 'bills',
        'mt_money_receipts','r' => 'payments', default => null,
    };
}

function appCan(PDO $pdo, string $module, string $capability): bool
{
    $user = currentAppUser();
    if (!$user) return false;
    if ((int)$user['is_admin'] === 1) return true;
    if (!in_array($module, array_keys(appModules()), true) || !in_array($capability, ['view','add','edit','delete'], true)) return false;
    $stmt = $pdo->prepare('SELECT can_view,can_add,can_edit,can_delete FROM mt_user_permissions WHERE user_id=:user_id AND module_key=:module LIMIT 1');
    $stmt->execute(['user_id' => (int)$user['id'], 'module' => $module]);
    $permission=$stmt->fetch();
    if(!$permission || !(bool)$permission['can_view']) return false;
    return $capability==='view' || (bool)$permission['can_'.$capability];
}

function currentModulePermissions(PDO $pdo, string $module): array
{
    $result=['view'=>false,'add'=>false,'edit'=>false,'delete'=>false];
    foreach(array_keys($result) as $capability)$result[$capability]=appCan($pdo,$module,$capability);
    return $result;
}

function appLandingPage(PDO $pdo): string
{
    $user=currentAppUser();
    if($user&&(int)$user['is_admin']===1)return 'dashboard.php';
    foreach (array_keys(appModules()) as $module) if (appCan($pdo, $module, 'view')) return 'dashboard.php';
    return 'no-access.php';
}

function recordOwnerWhere(string $alias): string
{
    $user=currentAppUser();
    if(!$user||(int)$user['is_admin']===1)return '1=1';
    if(!preg_match('/^[a-z][a-z0-9_]*$/i',$alias))throw new InvalidArgumentException('Invalid table alias.');
    $module=recordModuleForAlias($alias);
    if($module===null)return '1=1';
    $userId=(int)$user['id'];
    return "($alias.created_by=$userId OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=$userId AND da.owner_id=$alias.created_by AND da.module_key='$module' AND da.can_view=1))";
}

function recordEditWhere(string $alias): string
{
    $user=currentAppUser();
    if(!$user||(int)$user['is_admin']===1)return '1=1';
    if(!preg_match('/^[a-z][a-z0-9_]*$/i',$alias))throw new InvalidArgumentException('Invalid table alias.');
    $module=recordModuleForAlias($alias);
    if($module===null)return $alias.'.created_by='.(int)$user['id'];
    $userId=(int)$user['id'];
    $moduleEdit="EXISTS (SELECT 1 FROM mt_user_permissions up WHERE up.user_id=$userId AND up.module_key='$module' AND up.can_view=1 AND up.can_edit=1)";
    return "(($alias.created_by=$userId AND $moduleEdit) OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=$userId AND da.owner_id=$alias.created_by AND da.module_key='$module' AND da.can_view=1 AND da.can_edit=1))";
}

function recordOwnerOnlyWhere(string $alias): string
{
    $user=currentAppUser();
    if(!$user||(int)$user['is_admin']===1)return '1=1';
    if(!preg_match('/^[a-z][a-z0-9_]*$/i',$alias))throw new InvalidArgumentException('Invalid table alias.');
    $module=recordModuleForAlias($alias);
    if($module===null)return $alias.'.created_by='.(int)$user['id'];
    $userId=(int)$user['id'];
    return "(($alias.created_by=$userId AND EXISTS (SELECT 1 FROM mt_user_permissions up WHERE up.user_id=$userId AND up.module_key='$module' AND up.can_view=1 AND up.can_delete=1)) OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=$userId AND da.owner_id=$alias.created_by AND da.module_key='$module' AND da.can_view=1 AND da.can_delete=1))";
}

function canEditAppRecord(PDO $pdo, string $module, int $recordId): bool
{
    $user=currentAppUser();
    if(!$user||$recordId<1||!isset(appRecordTables()[$module]))return false;
    if((int)$user['is_admin']===1)return true;
    $table=appRecordTables()[$module]['table'];
    if(!appCan($pdo,$module,'view'))return false;
    $sql="SELECT 1 FROM `$table` x WHERE x.id=:id AND ((x.created_by=:owner AND EXISTS (SELECT 1 FROM mt_user_permissions up WHERE up.user_id=:permission_user AND up.module_key=:permission_module AND up.can_view=1 AND up.can_edit=1)) OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=:access_user AND da.owner_id=x.created_by AND da.module_key=:access_module AND da.can_view=1 AND da.can_edit=1)) LIMIT 1";
    $stmt=$pdo->prepare($sql);
    $stmt->execute(['id'=>$recordId,'owner'=>(int)$user['id'],'permission_module'=>$module,'permission_user'=>(int)$user['id'],'access_module'=>$module,'access_user'=>(int)$user['id']]);
    return (bool)$stmt->fetchColumn();
}

function canDeleteAppRecord(PDO $pdo, string $module, int $recordId): bool
{
    $user=currentAppUser();
    if(!$user||$recordId<1||!isset(appRecordTables()[$module]))return false;
    if((int)$user['is_admin']===1)return true;
    if(!appCan($pdo,$module,'view'))return false;
    $table=appRecordTables()[$module]['table'];
    $sql="SELECT 1 FROM `$table` x WHERE x.id=:id AND ((x.created_by=:owner AND EXISTS (SELECT 1 FROM mt_user_permissions up WHERE up.user_id=:permission_user AND up.module_key=:permission_module AND up.can_view=1 AND up.can_delete=1)) OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=:access_user AND da.owner_id=x.created_by AND da.module_key=:access_module AND da.can_view=1 AND da.can_delete=1)) LIMIT 1";
    $stmt=$pdo->prepare($sql);
    $stmt->execute(['id'=>$recordId,'owner'=>(int)$user['id'],'permission_module'=>$module,'permission_user'=>(int)$user['id'],'access_module'=>$module,'access_user'=>(int)$user['id']]);
    return (bool)$stmt->fetchColumn();
}

function recordEditFlagSql(string $alias, string $module): string
{
    $user=currentAppUser();
    if(!$user||(int)$user['is_admin']===1)return '1 AS can_edit_record';
    if(!preg_match('/^[a-z][a-z0-9_]*$/i',$alias)||!isset(appRecordTables()[$module]))throw new InvalidArgumentException('Invalid record access selector.');
    $userId=(int)$user['id'];
    return "CASE WHEN (($alias.created_by=$userId AND EXISTS (SELECT 1 FROM mt_user_permissions up WHERE up.user_id=$userId AND up.module_key='$module' AND up.can_view=1 AND up.can_edit=1)) OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=$userId AND da.owner_id=$alias.created_by AND da.module_key='$module' AND da.can_view=1 AND da.can_edit=1)) THEN 1 ELSE 0 END AS can_edit_record";
}

function recordDeleteFlagSql(string $alias): string
{
    $user=currentAppUser();
    if(!$user||(int)$user['is_admin']===1)return '1 AS can_delete_record';
    if(!preg_match('/^[a-z][a-z0-9_]*$/i',$alias))throw new InvalidArgumentException('Invalid record access selector.');
    $module=recordModuleForAlias($alias);
    if($module===null)return 'CASE WHEN '.$alias.'.created_by='.(int)$user['id'].' THEN 1 ELSE 0 END AS can_delete_record';
    $userId=(int)$user['id'];
    return "CASE WHEN (($alias.created_by=$userId AND EXISTS (SELECT 1 FROM mt_user_permissions up WHERE up.user_id=$userId AND up.module_key='$module' AND up.can_view=1 AND up.can_delete=1)) OR EXISTS (SELECT 1 FROM mt_user_data_access da WHERE da.grantee_id=$userId AND da.owner_id=$alias.created_by AND da.module_key='$module' AND da.can_view=1 AND da.can_delete=1)) THEN 1 ELSE 0 END AS can_delete_record";
}

function currentOwnerId(): int
{
    return (int)(currentAppUser()['id']??0);
}

function pageModuleKey(): ?string
{
    return match (basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))) {
        'clients.php','client-form.php'=>'clients','items.php','item-form.php'=>'items',
        'employees.php','employee-form.php','employee-view.php'=>'employees','task-orders.php','task-order-form.php','task-order-view.php','delivery-challans.php','delivery-challan-form.php','delivery-challan-view.php','delivery-challan-print-preview.php','delivery-challan-edit.php','delivery-challan-comment.php'=>'task_orders',
        'requisitions.php','requisition-form.php','requisition-view.php'=>'requisitions','materials-details.php','material-detail-form.php','material-details-view.php'=>'materials_details','bills.php','bill-form.php','bill-view.php','bill-edit.php','bill-print-preview.php'=>'bills','payment-history.php','money-receipt.php','deleted-money-receipts.php'=>'payments',default=>null,
    };
}

function requireLogin(PDO $pdo, ?string $module = null): void
{
    $user = currentAppUser();
    if (!$user) {
        header('Location: login.php');
        exit;
    }
    $stmt=$pdo->prepare('SELECT id,username,is_admin,is_active,session_version FROM mt_users WHERE id=:id LIMIT 1');$stmt->execute(['id'=>(int)$user['id']]);$fresh=$stmt->fetch();
    if(!$fresh||(int)$fresh['is_active']!==1){$_SESSION=[];session_destroy();header('Location: login.php');exit;}
    if ((int)($user['session_version'] ?? 0) !== (int)$fresh['session_version']) { $_SESSION=[]; session_destroy(); header('Location: login.php'); exit; }
    $_SESSION['mt_user']=['id'=>(int)$fresh['id'],'username'=>$fresh['username'],'is_admin'=>(int)$fresh['is_admin']];
    $_SESSION['mt_user']['session_version'] = (int)$fresh['session_version'];
    $user=$_SESSION['mt_user'];
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (!empty($_SESSION['mt_must_change_password']) && !in_array($page, ['change-password.php','logout.php'], true)) {
        header('Location: change-password.php');
        exit;
    }
    if ($module !== null && !appCan($pdo, $module, 'view')) {
        http_response_code(403);
        exit('Access denied. Ask Admin to grant permission.');
    }
}

function requireAdmin(PDO $pdo): void
{
    requireLogin($pdo);
    $user = currentAppUser();
    if (!$user || (int)$user['is_admin'] !== 1) {
        http_response_code(403);
        exit('Only Admin can manage users and permissions.');
    }
    if (!isset($_GET['action']) && !isset($_POST['action']) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') recordActivityPageView($pdo);
}

function requirePageAccess(PDO $pdo): void
{
    $page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (in_array($page, ['login.php', 'logout.php'], true)) return;
    $module = pageModuleKey();
    requireLogin($pdo, $module);
    if($module){
        if(in_array($page,['bill-form.php','requisition-form.php'],true)&&!appCan($pdo,'task_orders','view')){http_response_code(403);exit('Task Order view permission is required to create this record.');}
        $capability=match($page){'client-form.php','item-form.php','employee-form.php','task-order-form.php','requisition-form.php','material-detail-form.php'=>'add','bill-form.php'=>'add','bill-edit.php'=>'edit',default=>'view'};
        if(in_array($page,['client-form.php','item-form.php','employee-form.php','task-order-form.php','material-detail-form.php'],true)&&(int)($_GET['id']??0)>0)$capability='edit';
        $editId=(int)($_GET['id']??0);
        $recordModule=match($page){'client-form.php'=>'clients','item-form.php'=>'items','employee-form.php'=>'employees','task-order-form.php'=>'task_orders','material-detail-form.php'=>'materials_details','bill-edit.php'=>'bills',default=>null};
        if($editId>0&&$recordModule!==null){if(!canEditAppRecord($pdo,$recordModule,$editId)){http_response_code(403);exit('You do not have edit access to this record.');}}
        elseif(!appCan($pdo,$module,$capability)){http_response_code(403);exit('Access denied. Ask Admin to grant permission.');}
    }
    recordActivityPageView($pdo);
}

function requireActionPermission(PDO $pdo, string $action): void
{
    $module = null;
    $capability = 'view';
    if ($action==='bulk_update_item_assignments') $module='employees';
    elseif (str_contains($action, 'material_detail') || str_contains($action, 'material_price')) $module = 'materials_details';
    elseif (str_contains($action, 'requisition')) $module = 'requisitions';
    elseif (str_contains($action, 'delivery_challan') || str_contains($action, 'delivery_task_order') || str_contains($action, 'task_order_department')) $module = 'task_orders';
    elseif (str_contains($action, 'payment') || str_contains($action, 'receipt') || str_contains($action, 'discount')) $module = 'payments';
    elseif (str_contains($action, 'customer') || str_contains($action, 'company')) $module = 'clients';
    elseif (str_contains($action, 'item') && !str_contains($action, 'billable_task_order_items')) $module = 'items';
    elseif (str_contains($action, 'employee') || str_contains($action, 'department')) $module = 'employees';
    elseif (str_contains($action, 'task_order') || str_contains($action, 'to_')) $module = 'task_orders';
    elseif (str_contains($action, 'bill') && !str_contains($action, 'payment_history') && !str_contains($action, 'payment_clients') && !str_contains($action, 'due_bills')) $module = 'bills';

    if ($module === null) return;
    $recordId=(int)($_POST['id']??$_POST['bill_id']??$_POST['challan_id']??0);
    if(in_array($action,['receive_delivery_challan','update_delivery_challan','save_delivery_comment'],true)){
        $capability='edit';
    }elseif($action==='delete_delivery_challan'){
        $capability='delete';
    }elseif(str_starts_with($action,'delete_')){
        if($recordId>0){if(!canDeleteAppRecord($pdo,$module,$recordId)){http_response_code(403);jsonResponse(['success'=>false,'message'=>'You do not have delete access to this record.'],403);}$capability=null;}
        else $capability='delete';
    }elseif(in_array($action,['save_bill_correction','set_bill_issue','save_bill_status'],true)){
        if($recordId>0){if(!canEditAppRecord($pdo,$module,$recordId)){http_response_code(403);jsonResponse(['success'=>false,'message'=>'You do not have edit access to this record.'],403);}$capability=null;}
        else $capability='edit';
    }elseif(in_array($action,['update_employee_assignment','save_employee_assignment_progress','bulk_update_item_assignments'],true))$capability='edit';
    elseif(str_starts_with($action,'save_')&&$_SERVER['REQUEST_METHOD']==='POST'){
        if($recordId>0){if(!canEditAppRecord($pdo,$module,$recordId)){http_response_code(403);jsonResponse(['success'=>false,'message'=>'You do not have edit access to this record.'],403);}$capability=null;}
        else $capability='add';
    }elseif(in_array($action,['add_bill_payment','save_client_payment'],true))$capability='add';

    if ($capability!==null&&!appCan($pdo, $module, $capability)) {
        http_response_code(403);
        jsonResponse(['success' => false, 'message' => 'You do not have permission to perform this action.'], 403);
    }
    if ($action === 'save_bill_status' && (float)($_POST['payment_amount'] ?? 0) > 0 && !appCan($pdo, 'payments', 'add')) {
        http_response_code(403);
        jsonResponse(['success' => false, 'message' => 'Payment permission is required to record money received.'], 403);
    }
    if (in_array($action, ['get_department_work','save_employee_assignment'], true) && (int)($_GET['task_order_id'] ?? $_POST['task_order_id'] ?? 0) > 0 && !appCan($pdo, 'task_orders', 'view')) {
        http_response_code(403);
        jsonResponse(['success'=>false,'message'=>'Task Order view permission is required for this assignment.'],403);
    }
}
