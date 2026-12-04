<?php

// GET api/v1/departments.php: departments and the skills they need. HR admins and agents only.

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';

$pdo = mentora_api_start();
mentora_api_user(['admin', 'agent']);

$rows = $pdo->query('SELECT id, name, description, required_skills FROM departments ORDER BY name')->fetchAll();

mentora_api_data(array_map(static fn(array $row): array => [
    'id' => (int) $row['id'],
    'name' => $row['name'],
    'description' => $row['description'],
    'required_skills' => array_values(array_filter(array_map('trim', explode(',', (string) $row['required_skills'])), 'strlen')),
], $rows));
