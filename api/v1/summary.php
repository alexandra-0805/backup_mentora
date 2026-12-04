<?php

// GET api/v1/summary.php: how many accounts there are, by kind and status. HR admins only. Numbers only, no names.

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';

$pdo = mentora_api_start();
mentora_api_user(['admin']);

$people = [];
foreach (['admins', 'agents', 'interns', 'employee_vas'] as $kind) {
    $people[$kind] = ['pending' => 0, 'approved' => 0, 'active' => 0, 'rejected' => 0, 'disabled' => 0];
}
$rows = $pdo->query('SELECT role, pathway, status, COUNT(*) AS total FROM users GROUP BY role, pathway, status')->fetchAll();
foreach ($rows as $row) {
    $kind = match ($row['role']) {
        'admin' => 'admins',
        'agent' => 'agents',
        default => $row['pathway'] === 'internship' ? 'interns' : 'employee_vas',
    };
    $people[$kind][$row['status']] += (int) $row['total'];
}

mentora_api_data([
    'people' => $people,
    'departments' => (int) $pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn(),
]);
