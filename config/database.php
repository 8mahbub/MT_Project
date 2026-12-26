<?php
declare(strict_types=1);

// Environment variables let production credentials stay outside the source tree.
// The root/blank fallback is only for a fresh local XAMPP installation.
define('DB_HOST', getenv('MT_DB_HOST') !== false && getenv('MT_DB_HOST') !== '' ? getenv('MT_DB_HOST') : '127.0.0.1');
define('DB_PORT', (int)(getenv('MT_DB_PORT') !== false && getenv('MT_DB_PORT') !== '' ? getenv('MT_DB_PORT') : '3306'));
define('DB_NAME', getenv('MT_DB_NAME') !== false ? getenv('MT_DB_NAME') : 'db_project_mt');
define('DB_USER', getenv('MT_DB_USER') !== false ? getenv('MT_DB_USER') : 'root');
define('DB_PASS', getenv('MT_DB_PASS') !== false ? getenv('MT_DB_PASS') : '');

function database(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]
    );

    return $pdo;
}
