<?php

/**
 * Archive (HR admins): every work record removed from the site, sorted by whose data it is.
 *   archive.php?category=applicant|agent|admin   the list (Applicant data is the default)
 *   archive.php?file=ID                          downloads an archived file (a deleted document)
 *   POST action=restore&id=ID                    puts the record back (includes/archive.php)
 *   POST action=purge&id=ID                      deletes it permanently (a declined / turned-off account: the account)
 * Opened from the Archive button on Users & access (not in the sidebar).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php'; // $pdo (workflow.php loads it too; listed here so the editor sees it)
require_once __DIR__ . '/../includes/workflow.php';
require_once __DIR__ . '/../includes/archive.php';

$category = isset(MENTORA_ARCHIVE_CATEGORIES[$_GET['category'] ?? $_POST['category'] ?? '']) ? (string) ($_GET['category'] ?? $_POST['category']) : 'applicant';

if (mentora_is_post()) {
    mentora_post_user(['admin'], 'admin/archive.php?category=' . $category);
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'restore' || $action === 'purge') {
        [$ok, $message] = $action === 'restore'
            ? mentora_archive_restore($pdo, (int) ($_POST['id'] ?? 0))
            : mentora_archive_purge($pdo, (int) ($_POST['id'] ?? 0));
        mentora_flash($message, $ok ? 'success' : 'error');
    }
    mentora_redirect('admin/archive.php?category=' . $category);
}

mentora_require_login(['admin']);

// An archived file, to HR only (uploads/archive/ is never served directly).
if (isset($_GET['file'])) {
    $query = $pdo->prepare('SELECT title, file_name, data FROM archive WHERE id = ?');
    $query->execute([(int) $_GET['file']]);
    $entry = $query->fetch();
    $path = $entry && $entry['file_name'] ? mentora_archive_folder() . '/' . $entry['file_name'] : '';
    if (!$entry || !preg_match('/^d-[a-f0-9]{24}\.([a-z]+)$/', (string) $entry['file_name'], $match) || !is_file($path)) {
        http_response_code(404);
        exit('This archived file is no longer available.');
    }
    $row = (array) (json_decode((string) $entry['data'], true)['row'] ?? []);
    $fileName = (string) ($row['original_name'] ?? '') !== '' ? (string) $row['original_name'] : 'document.' . $match[1];
    $asciiName = preg_replace('/[^A-Za-z0-9._ -]/', '_', $fileName) ?: 'document.' . $match[1];
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . $asciiName . '"; filename*=UTF-8\'\'' . rawurlencode($fileName));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    readfile($path);
    exit;
}

$pageTitle = 'Archive';
$activePage = 'user&access_management.php'; // not in the sidebar; highlight Users & access, which it's opened from
require __DIR__ . '/../includes/admin_layout.php';

$counts = array_fill_keys(array_keys(MENTORA_ARCHIVE_CATEGORIES), 0);
foreach ($pdo->query('SELECT category, COUNT(*) FROM archive WHERE restored_at IS NULL GROUP BY category')->fetchAll(PDO::FETCH_KEY_PAIR) as $key => $total) {
    $counts[$key] = (int) $total;
}
$query = $pdo->prepare("SELECT a.*, CONCAT(b.first_name, ' ', b.last_name) AS archived_by_name, b.role AS archived_by_role,
        CONCAT(r.first_name, ' ', r.last_name) AS restored_by_name
    FROM archive a
    LEFT JOIN users b ON b.id = a.archived_by
    LEFT JOIN users r ON r.id = a.restored_by
    WHERE a.category = ?
    ORDER BY a.restored_at IS NOT NULL, a.archived_at DESC, a.id DESC");
$query->execute([$category]);
$entries = $query->fetchAll();
$types = array_unique(array_column($entries, 'record_type'));

$roleNames = ['admin' => 'HR', 'agent' => 'Agent', 'applicant' => 'Applicant'];
$reasonBadge = ['declined' => 'warn', 'turned_off' => 'warn', 'deleted' => 'danger', 'replaced' => 'info'];
// What the Archive page shows of a removed row: everything except technical columns and database ids.
$hidden = ['id', 'ip_hash', 'stored_name', 'mime', 'password_hash', 'ratings', 'created_by', 'uploaded_by'];
$label = static fn(string $column): string => ucfirst(str_replace(['_id', '_'], ['', ' '], $column));
$restoreNote = [
    'application' => 'The application goes back to Waiting on Applications.',
    'screening' => 'The application goes back to screening.',
    'account' => 'The account is turned on again, so they can sign in.',
    'department' => 'The department comes back, with the people, applications and client that were in it (unless they were moved meanwhile).',
    'document' => 'The document and its file come back.',
    'client' => 'The client comes back.',
    'task' => 'The task comes back for its client.',
    'evaluation' => 'The evaluation comes back (not published).',
    'feedback' => 'The review shows on the Feedback page again.',
];
?>
<div class="admin-heading">
    <div>
        <h1>Archive</h1>
        <p>Everything removed from Mentora (declined, turned off, deleted or replaced), sorted by whose data it is. Open any entry to see what was saved, restore it, or delete it permanently.</p>
    </div>
</div>
<?= mentora_flash_html() ?>

<nav class="application-tabs" aria-label="Archive category">
    <?php foreach (MENTORA_ARCHIVE_CATEGORIES as $key => $name): ?>
        <a href="archive.php?category=<?= $key ?>"<?= $key === $category ? ' aria-current="page"' : '' ?>><?= mentora_h($name) ?><b><?= $counts[$key] ?></b></a>
    <?php endforeach; ?>
</nav>

<section class="admin-panel data-panel">
    <div class="table-toolbar" data-table-filter="archive-table">
        <input type="search" data-filter="search" placeholder="Search name, title or details" aria-label="Search the archive">
        <select data-filter="type" aria-label="Type">
            <option value="all">All types</option>
            <?php foreach (MENTORA_ARCHIVE_TYPES as $key => $name): if (in_array($key, $types, true)): ?>
            <option value="<?= $key ?>"><?= $name ?></option>
            <?php endif; endforeach; ?></select>
        <select data-filter="state" aria-label="State">
            <option value="all">Archived and restored</option>
            <option value="archived">Archived</option>
            <option value="restored">Restored</option>
        </select>
    </div>
    <table class="admin-table" id="archive-table">
        <thead>
            <tr>
                <th>Type</th>
                <th>Record</th>
                <th>Removed</th>
                <th>State</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$entries): ?>
            <tr><td colspan="5" class="table-note">Nothing in <?= mentora_h(MENTORA_ARCHIVE_CATEGORIES[$category]) ?> yet. Records show here when they’re declined, turned off, deleted or replaced.</td></tr>
        <?php endif; ?>
        <?php foreach ($entries as $entry):
            $data = json_decode((string) $entry['data'], true) ?: [];
            $fields = ($data['kind'] ?? '') === 'status' ? (array) ($data['snapshot'] ?? []) : (array) ($data['row'] ?? []);
            $restored = $entry['restored_at'] !== null;
        ?>
            <tr data-type="<?= mentora_h($entry['record_type']) ?>" data-state="<?= $restored ? 'restored' : 'archived' ?>">
                <td><span class="badge info"><?= mentora_h(MENTORA_ARCHIVE_TYPES[$entry['record_type']] ?? $entry['record_type']) ?></span></td>
                <td>
                    <?= mentora_h($entry['title']) ?>
                    <?php if ($entry['details']): ?><br><small><?= mentora_h($entry['details']) ?></small><?php endif; ?>
                    <?php if ($fields): ?>
                        <details class="assessment-details">
                            <summary>What was saved</summary>
                            <dl>
                                <?php foreach ($fields as $column => $value): if (in_array($column, $hidden, true) || str_ends_with((string) $column, '_id') || $value === null || $value === '') { continue; } ?>
                                    <dt><?= mentora_h(is_int($column) ? '' : ($data['kind'] === 'status' ? (string) $column : $label((string) $column))) ?></dt>
                                    <dd><?= nl2br(mentora_h(is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE))) ?></dd>
                                <?php endforeach; ?>
                            </dl>
                        </details>
                    <?php endif; ?>
                </td>
                <td>
                    <span class="badge <?= $reasonBadge[$entry['reason']] ?? '' ?>"><?= mentora_h(MENTORA_ARCHIVE_REASONS[$entry['reason']] ?? $entry['reason']) ?></span>
                    <br><small><?= mentora_h(date('d M Y, g:i A', strtotime($entry['archived_at']))) ?></small>
                    <br><small>by <?= $entry['archived_by_name'] ? mentora_h(trim($entry['archived_by_name'])) . ' (' . ($roleNames[$entry['archived_by_role']] ?? '') . ')' : 'Mentora' ?></small>
                </td>
                <td>
                    <?php if ($restored): ?>
                        <span class="badge">Restored</span><br><small><?= mentora_h(date('d M Y', strtotime($entry['restored_at']))) ?><?= $entry['restored_by_name'] ? ' · ' . mentora_h(trim($entry['restored_by_name'])) : '' ?></small>
                    <?php else: ?>
                        <span class="badge warn">Archived</span>
                    <?php endif; ?>
                </td>
                <td class="row-actions">
                    <?php if ($entry['file_name'] && !$restored): ?>
                        <a class="admin-btn" href="archive.php?file=<?= (int) $entry['id'] ?>"><?= mentora_icon('download') ?>File</a>
                    <?php endif; ?>
                    <?php if (!$restored): ?>
                        <form method="post">
                            <?= mentora_csrf_field() ?>
                            <input type="hidden" name="action" value="restore">
                            <input type="hidden" name="id" value="<?= (int) $entry['id'] ?>">
                            <input type="hidden" name="category" value="<?= mentora_h($category) ?>">
                            <button class="admin-btn primary" type="submit"
                                data-confirm-title="Restore “<?= mentora_h($entry['title']) ?>”?"
                                data-confirm="<?= mentora_h($restoreNote[$entry['record_type']] ?? 'It comes back where it was.') ?>">Restore</button>
                        </form>
                    <?php endif; ?>
                    <?php $isAccount = in_array($entry['record_type'], ['application', 'screening', 'account'], true); ?>
                    <form method="post">
                        <?= mentora_csrf_field() ?>
                        <input type="hidden" name="action" value="purge">
                        <input type="hidden" name="id" value="<?= (int) $entry['id'] ?>">
                        <input type="hidden" name="category" value="<?= mentora_h($category) ?>">
                        <button class="admin-btn danger" type="submit" data-confirm-tone="danger"
                            data-confirm-title="<?= $restored ? 'Remove' : 'Delete' ?> “<?= mentora_h($entry['title']) ?>”<?= $restored ? ' from the Archive' : ' permanently' ?>?"
                            data-confirm="<?= mentora_h(match (true) {
                                $restored => 'Only this line in the Archive goes. The restored record stays on the site.',
                                $isAccount => 'Their account is deleted for good, with everything in it: application, documents, training, reports, evaluations and messages. This can’t be undone.',
                                default => 'The saved copy' . ($entry['file_name'] ? ' and its file are' : ' is') . ' erased for good. This can’t be undone.',
                            }) ?>"><?= $restored ? 'Remove' : 'Delete permanently' ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="table-note">Showing <span data-filter-count="archive-table"><?= count($entries) ?></span> entr<?= count($entries) === 1 ? 'y' : 'ies' ?> in <?= mentora_h(MENTORA_ARCHIVE_CATEGORIES[$category]) ?>. Not archived: chat messages people delete themselves, and notifications.</div>
</section>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
