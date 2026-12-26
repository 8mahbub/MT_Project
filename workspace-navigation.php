<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/security.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

try {
    $pdo = database();
    ensureSecuritySchema($pdo);
    requireLogin($pdo);
    $items = [
        ['type' => 'section', 'label' => 'WORKSPACE'],
        ['label' => 'Dashboard', 'href' => 'dashboard.php'],
    ];
    $modules = [
        ['clients', 'Clients', 'clients.php'],
        ['items', 'Items', 'items.php'],
        ['employees', 'Employees', 'employees.php'],
        ['task_orders', 'Task Orders', 'task-orders.php'],
        ['requisitions', 'Requisitions', 'requisitions.php'],
        ['task_orders', 'Delivery Challans', 'delivery-challans.php'],
        ['bills', 'Bills', 'bills.php'],
    ];
    foreach ($modules as [$module, $label, $href]) {
        if (appCan($pdo, $module, 'view')) $items[] = ['label' => $label, 'href' => $href];
    }
    $items[] = ['type' => 'section', 'label' => 'REPORTS'];
    $items[] = ['label' => 'Daily Report', 'href' => 'reports.php'];

    $user = currentAppUser();
    if ($user && (int)$user['is_admin'] === 1) {
        $items[] = ['type' => 'section', 'label' => 'ADMINISTRATION'];
        $items[] = ['label' => 'App Control', 'href' => 'app-control.php'];
    }
    echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load workspace navigation.']);
}
