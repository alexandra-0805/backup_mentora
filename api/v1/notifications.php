<?php

// GET api/v1/notifications.php[?page=2]: the signed-in person's own notifications (and ones for everyone),
// newest first, 20 per page. Reading them here doesn't mark them as read.

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';

$pdo = mentora_api_start();
$user = mentora_api_user();

$perPage = 20;
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
if ($page === false) {
    mentora_api_error(400, 'bad_page', 'page must be a whole number, 1 or higher.');
}

$count = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? OR user_id IS NULL');
$count->execute([$user['id']]);

$query = $pdo->prepare('SELECT id, title, body, read_at, created_at FROM notifications
    WHERE user_id = ? OR user_id IS NULL ORDER BY created_at DESC, id DESC
    LIMIT ' . $perPage . ' OFFSET ' . ($page - 1) * $perPage);
$query->execute([$user['id']]);

mentora_api_data([
    'page' => $page,
    'per_page' => $perPage,
    'total' => (int) $count->fetchColumn(),
    'items' => array_map(static fn(array $row): array => [
        'id' => (int) $row['id'],
        'title' => $row['title'],
        'body' => $row['body'],
        'read' => $row['read_at'] !== null,
        'created_at' => $row['created_at'],
    ], $query->fetchAll()),
]);
