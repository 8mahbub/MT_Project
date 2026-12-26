<?php
declare(strict_types=1);
require_once __DIR__ . '/config/security.php';
startAppSession();
try { require_once __DIR__ . '/config/database.php'; recordActivity(database(), 'logout', 'Signed out', 'Session', null, null, 'User signed out'); } catch (Throwable $error) {}
$_SESSION = [];
if (ini_get('session.use_cookies')) { $params = session_get_cookie_params(); setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool)$params['secure'], (bool)$params['httponly']); }
session_destroy();
header('Location: login.php');
exit;
