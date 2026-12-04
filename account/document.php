<?php

/**
 * Downloads a document to someone allowed to see it (anyone else gets "not found"):
 *   - agents and HR admins: every document
 *   - the person who uploaded it
 *   - everyone signed in: published team documents (not other people's application documents)
 * Files live in uploads/documents/, which the web server never serves directly (see its .htaccess).
 *   document.php?id=5             PDFs and images open in the browser, inside a small Mentora page
 *                                 (Mentora logo and the document's name on the tab)
 *   document.php?id=5&raw=1       the file itself (what that page shows)
 *   document.php?id=5&download=1  always downloads
 * When a document can't be shown, a friendly error page explains why (includes/error_page.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php'; // $pdo (workflow.php loads it too; listed here so the editor sees it)
require_once __DIR__ . '/../includes/workflow.php';
require_once __DIR__ . '/../includes/error_page.php';

$me = mentora_require_login();
$homePath = mentora_home_path($me);

$notFound = static function () use ($homePath): never {
    mentora_error_page(
        404,
        'missing',
        'Document not found',
        'This document doesn’t exist, was removed, or isn’t shared with you. If you think you should see it, ask the person who shared it.',
        [['Back to my dashboard', $homePath]]
    );
};

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id) {
    $notFound();
}
$query = $pdo->prepare('SELECT name, owner_id, category, status, stored_name, original_name FROM documents WHERE id = ?');
$query->execute([$id]);
$document = $query->fetch();
if (!$document) {
    $notFound();
}

$isStaff = in_array($me['role'], ['agent', 'admin'], true);
$isOwner = (int) ($document['owner_id'] ?? 0) === (int) $me['id'];
$isPrivate = in_array($document['category'], ['Application documents', 'Certificates'], true);
$isPublic = $document['status'] === 'published' && !$isPrivate;
if (!$isStaff && !$isOwner && !$isPublic) {
    $notFound();
}
// A certificate of completion unlocks for its owner only after every training module is done.
if (!$isStaff && $document['category'] === 'Certificates') {
    require_once __DIR__ . '/../includes/training_certificate.php';
    if (!mentora_training_complete($pdo, (int) $me['id'], (string) $me['pathway'])) {
        mentora_error_page(
            403,
            'lock',
            'Your certificate is locked',
            'Finish all your training modules to unlock your certificate of completion. Your progress is saved, so you can pick up where you left off.',
            [
                ['Go to my training', 'applicant/' . mentora_pathway_folder((string) $me['pathway']) . '/training.php'],
                ['Back to my dashboard', $homePath],
            ]
        );
    }
}

$types = [
    'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
];
if (!preg_match('/^d-[a-f0-9]{24}\.([a-z]+)$/', (string) $document['stored_name'], $match) || !isset($types[$match[1]])) {
    $notFound();
}
$path = MENTORA_APP_ROOT . '/uploads/documents/' . $document['stored_name'];
if (!is_file($path)) {
    $notFound();
}

$extension = $match[1];
$inline = in_array($extension, ['pdf', 'jpg', 'png'], true) && !isset($_GET['download']);
$fileName = (string) $document['original_name'] !== '' ? (string) $document['original_name'] : 'document.' . $extension;
$asciiName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $fileName) ?: 'document.' . $extension;

// Viewing (not downloading) a PDF or picture: show it inside a small Mentora page, so the browser tab has the
// Mentora logo and the document's name. (A file opened on its own gets the web server's default tab icon.)
// That page loads the file itself with &raw=1.
if ($inline && !isset($_GET['raw'])) {
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $title = (string) $document['name'] !== '' ? (string) $document['name'] : $fileName;
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; frame-src 'self'; img-src 'self'; style-src 'unsafe-inline'");
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $h($title) ?> | Mentora</title>
    <link rel="icon" type="image/png" href="../assets/images/mentora-logo.png?v=1">
    <style>
        html, body { margin: 0; height: 100%; background: #525659; }
        iframe { display: block; width: 100%; height: 100%; border: 0; }
    </style>
</head>
<body>
    <iframe src="document.php?id=<?= (int) $id ?>&amp;raw=1" title="<?= $h($title) ?>"></iframe>
</body>
</html>
    <?php
    exit;
}

header('Content-Type: ' . $types[$extension]);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
header('X-Content-Type-Options: nosniff');
// frame-ancestors 'self': only Mentora's own viewer page (above) may show the file inside it.
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'; sandbox");
readfile($path);
