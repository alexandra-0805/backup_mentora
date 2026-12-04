<?php

/**
 * A friendly error page (instead of a plain-text message), in the same look as the sign-in pages:
 * an icon, a title, a short explanation and buttons to go back. Used by account/document.php and
 * account/attachment.php.
 *
 *   mentora_error_page(404, 'missing', 'Document not found', 'It may have been removed.', [['Back to home', 'index.php']]);
 *
 * Button links are paths from the app root (e.g. "applicant/intern/training.php"); the first button is the main one.
 */

declare(strict_types=1);

/**
 * The big icon at the top of an error page: 'missing' (a document with a question mark), 'lock',
 * or 'attachment' (a paperclip with a question mark).
 */
function mentora_error_icon(string $name): string
{
    $shapes = match ($name) {
        'lock' => '<rect x="5" y="10.5" width="14" height="10" rx="2.2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/><path d="M12 14.5v2.5"/>',
        'attachment' => '<path d="m15.5 7.5-6.4 6.4a1.8 1.8 0 0 0 2.5 2.5l6.9-6.9a3.6 3.6 0 0 0-5.1-5.1l-6.9 6.9a5.4 5.4 0 0 0 7.6 7.6l1-1"/>'
            . '<path d="M18.2 15.2a1.5 1.5 0 1 1 2 1.4c-.4.2-.7.5-.7.9v.3"/><path d="M19.5 20.6h.01"/>',
        default => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8Z"/><path d="M14 3v5h5"/>'
            . '<path d="M10.2 12.2a1.9 1.9 0 1 1 2.6 1.8c-.5.2-.8.6-.8 1.1v.4"/><path d="M12 17.8h.01"/>',
    };

    return '<svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $shapes . '</svg>';
}

function mentora_error_page(int $status, string $icon, string $title, string $message, array $buttons): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');

    $prefix = mentora_root_prefix();
    $h = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    // Used by includes/header.php and includes/footer.php.
    $pageTitle = $title . ' | Mentora';
    $bodyClass = 'account-page';
    $headerStyle = 'signin-page';
    require __DIR__ . '/header.php';
    ?>
    <main class="auth-shell account-shell">
        <section class="auth-card error-card" aria-labelledby="error-title">
            <span class="error-icon is-<?= $h($icon) ?>"><?= mentora_error_icon($icon) ?></span>
            <h1 id="error-title"><?= $h($title) ?></h1>
            <p class="intro"><?= $h($message) ?></p>
            <div class="error-actions">
                <?php foreach (array_values($buttons) as $index => [$label, $path]): ?>
                    <a class="button <?= $index === 0 ? 'button-primary' : 'button-outline' ?>" href="<?= $h($prefix . $path) ?>"><?= $h($label) ?></a>
                <?php endforeach; ?>
            </div>
        </section>
    </main>
    <?php
    require __DIR__ . '/footer.php';
    exit;
}
