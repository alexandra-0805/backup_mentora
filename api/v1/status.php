<?php

// GET api/v1/status.php: is the API running? No sign-in needed. Doesn't use the database.

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';

mentora_api_get_only();
mentora_api_data(['service' => 'Mentora', 'api_version' => 1]);
