<?php

/**
 * Shared code for Mentora's API (api/v1/). Read-only: it only answers GET requests.
 *
 * Every answer is JSON:
 *   {"ok": true, "data": ...}   or   {"ok": false, "error": {"code": "...", "message": "..."}}
 *
 * Usage, at the top of an API page:
 *   require_once __DIR__ . '/../../includes/api.php';
 *   $pdo = mentora_api_start();                  // answers GET only, connects to the database
 *   $user = mentora_api_user(["admin"]);         // who may use it (empty list = anyone signed in)
 *   mentora_api_data([...]);
 *
 * People use the same sign-in (session cookie) as the website. Other websites can't read the answers,
 * because no cross-site (CORS) headers are sent.
 */

declare(strict_types=1);

/** Send the answer and stop. */
function mentora_api_send(int $status, array $body): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();   // nothing but the JSON may be sent
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function mentora_api_data(mixed $data): never
{
    mentora_api_send(200, ['ok' => true, 'data' => $data]);
}

function mentora_api_error(int $status, string $code, string $message): never
{
    mentora_api_send($status, ['ok' => false, 'error' => ['code' => $code, 'message' => $message]]);
}

/** Answer GET requests only. */
function mentora_api_get_only(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        mentora_api_error(405, 'method_not_allowed', 'This API only answers GET requests.');
    }
}

/** Check the request and connect to the database. Unexpected errors are logged, never shown. */
function mentora_api_start(): PDO
{
    mentora_api_get_only();
    ob_start();
    set_exception_handler(static function (Throwable $exception): void {
        error_log('Mentora API: ' . $exception->getMessage());
        mentora_api_error(500, 'server_error', 'Something went wrong. Please try again later.');
    });

    // config/db.php prints plain text and stops when it can't connect: answer in JSON instead.
    $connected = false;
    register_shutdown_function(static function () use (&$connected): void {
        if (!$connected) {
            mentora_api_error(500, 'server_error', 'Something went wrong. Please try again later.');
        }
    });
    global $pdo;   // includes/auth_check.php uses the global connection
    require_once __DIR__ . '/../config/db.php';
    require_once __DIR__ . '/auth_check.php';
    $connected = true;

    return $pdo;
}

/** The signed-in person. $roles limits who may continue; an empty list means anyone signed in. */
function mentora_api_user(array $roles = []): array
{
    $user = mentora_current_user();
    if ($user === null) {
        mentora_api_error(401, 'not_signed_in', 'Please sign in to Mentora first.');
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        mentora_api_error(403, 'not_allowed', 'Your account can’t use this.');
    }
    session_write_close();   // don't hold up the person's other pages

    return $user;
}
