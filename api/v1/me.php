<?php

// GET api/v1/me.php: the signed-in person's own account.

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';

mentora_api_start();
$user = mentora_api_user();

mentora_api_data([
    'id' => $user['id'],
    'code' => $user['user_code'],
    'username' => $user['username'],
    'name' => $user['name'],
    'email' => $user['email'],
    'role' => $user['role'],
    'pathway' => $user['role'] === 'applicant' ? $user['pathway'] : null,
]);
