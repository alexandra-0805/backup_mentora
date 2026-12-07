<?php

/**
 * Archive: a copy of every work record removed from the site, so HR can look at it again and restore it
 * (admin/archive.php). Table `archive` (config/db.php); archived files live in uploads/archive/ (never served
 * directly; admin/archive.php?file=ID sends them to HR).
 *
 * Two kinds of entry (archive.data, JSON):
 *   'row'     a deleted row: {"kind":"row","table":...,"row":{...},"links":[{"table","column","ids"}]}
 *             Restore inserts the row again (same id) and re-links what pointed to it (e.g. the people who were in a
 *             deleted department), and moves its file back to uploads/documents/.
 *   'status'  a record that was hidden by a status (declined application, turned-off account):
 *             {"kind":"status","table":...,"id":...,"expect":{...},"restore":{...},"snapshot":{...}}
 *             Restore sets the "restore" values again, if the record still has the "expect" values.
 *
 * Delete permanently (mentora_archive_purge): erases the saved copy and its file; for a declined application or a
 * turned-off account it deletes the account itself, with everything in it.
 *
 * Category = whose data it is: the role of the person the record belongs to (applicant, agent or admin), or of
 * the person who removed it when it belongs to no one (a department, a client, a team resource).
 *
 * Not archived: chat messages and group chats (people delete their own on purpose), notifications, and the
 * site's own housekeeping (expired links, sign-in attempts, typing indicators).
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_check.php';

const MENTORA_ARCHIVE_CATEGORIES = ['applicant' => 'Applicant data', 'agent' => 'Agent data', 'admin' => 'Admin data'];
const MENTORA_ARCHIVE_TYPES = [
    'application' => 'Application', 'screening' => 'Screening', 'account' => 'Account', 'department' => 'Department',
    'client' => 'Client', 'task' => 'Task', 'document' => 'Document', 'evaluation' => 'Evaluation', 'feedback' => 'Feedback',
];
const MENTORA_ARCHIVE_REASONS = ['declined' => 'Declined', 'turned_off' => 'Turned off', 'deleted' => 'Deleted', 'replaced' => 'Replaced'];

// Only these tables and links can be put back by a restore (archive.data is never trusted beyond this list).
const MENTORA_ARCHIVE_ROW_TABLES = ['departments', 'clients', 'client_tasks', 'documents', 'evaluations', 'site_feedback'];
const MENTORA_ARCHIVE_STATUS_TABLES = ['users' => ['status'], 'applications' => ['status', 'reviewed_at', 'planned_department_id']];
const MENTORA_ARCHIVE_LINKS = [
    'users.department_id', 'applications.planned_department_id', 'clients.department_id', 'ai_reviews.department_id',
    'applications.resume_document_id',
];

/** uploads/archive/ (created with the same lock-down as uploads/documents/ the first time it's needed). */
function mentora_archive_folder(): string
{
    $folder = MENTORA_APP_ROOT . '/uploads/archive';
    if (!is_dir($folder)) {
        @mkdir($folder, 0755, true);
    }
    if (!is_file($folder . '/.htaccess')) {
        @file_put_contents($folder . '/.htaccess', "# Archived files are private: never served directly. admin/archive.php checks that the\n"
            . "# person signed in is HR, then sends them.\nOptions -Indexes -ExecCGI\nRequire all denied\n\n"
            . "<IfModule mod_php.c>\n    php_flag engine off\n</IfModule>\n<IfModule mod_php7.c>\n    php_flag engine off\n</IfModule>\n");
    }

    return $folder;
}

/** applicant / agent / admin: the role of $userId, or $fallback when there's no such person. */
function mentora_archive_role(PDO $pdo, ?int $userId, ?string $fallback = null): string
{
    if ($userId) {
        $query = $pdo->prepare('SELECT role FROM users WHERE id = ?');
        $query->execute([$userId]);
        $role = $query->fetchColumn();
        if (is_string($role) && isset(MENTORA_ARCHIVE_CATEGORIES[$role])) {
            return $role;
        }
    }
    $fallback ??= (string) (mentora_current_user()['role'] ?? 'admin');

    return isset(MENTORA_ARCHIVE_CATEGORIES[$fallback]) ? $fallback : 'admin';
}

/** One row as it is now (for archiving it before it's deleted), or null. */
function mentora_archive_fetch(PDO $pdo, string $table, int $id): ?array
{
    if (!in_array($table, MENTORA_ARCHIVE_ROW_TABLES, true)) {
        return null;
    }
    $query = $pdo->prepare("SELECT * FROM `$table` WHERE id = ?");
    $query->execute([$id]);

    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Ids of the rows in $table whose $column points at $id (saved so a restore can link them again). */
function mentora_archive_links(PDO $pdo, string $table, string $column, int $id): array
{
    if (!in_array("$table.$column", MENTORA_ARCHIVE_LINKS, true)) {
        return [];
    }
    $query = $pdo->prepare("SELECT id FROM `$table` WHERE `$column` = ?");
    $query->execute([$id]);
    $ids = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));

    return $ids ? [['table' => $table, 'column' => $column, 'ids' => $ids]] : [];
}

/**
 * Save a copy of a row that is about to be deleted. Call it before the DELETE.
 * $options: category (else from owner_id), owner_id, title, details, reason ('deleted' / 'replaced'), links.
 * A document's file is moved to uploads/archive/ by mentora_archive_file() after the DELETE.
 */
function mentora_archive_row(PDO $pdo, string $type, string $table, array $row, array $options = []): int
{
    $ownerId = isset($options['owner_id']) ? (int) $options['owner_id'] : null;
    $data = ['kind' => 'row', 'table' => $table, 'row' => $row, 'links' => $options['links'] ?? []];

    return mentora_archive_insert($pdo, $type, (int) ($row['id'] ?? 0) ?: null, $ownerId, $options, $data, $row['stored_name'] ?? null);
}

/**
 * Save a record that a status change is about to hide (declined, turned off). Call it with the change.
 * $expect: the values it has once hidden; $restore: the values a restore puts back; $options as above, plus
 * 'snapshot' (what to show on the Archive page).
 */
function mentora_archive_status(PDO $pdo, string $type, string $table, int $id, array $expect, array $restore, array $options = []): int
{
    $ownerId = isset($options['owner_id']) ? (int) $options['owner_id'] : null;
    $data = ['kind' => 'status', 'table' => $table, 'id' => $id, 'expect' => $expect, 'restore' => $restore, 'snapshot' => $options['snapshot'] ?? []];

    return mentora_archive_insert($pdo, $type, $id, $ownerId, $options, $data, null);
}

function mentora_archive_insert(PDO $pdo, string $type, ?int $recordId, ?int $ownerId, array $options, array $data, ?string $fileName): int
{
    $me = mentora_current_user();
    $category = (string) ($options['category'] ?? mentora_archive_role($pdo, $ownerId));
    $reason = (string) ($options['reason'] ?? 'deleted');
    $pdo->prepare('INSERT INTO archive (category, record_type, record_id, owner_id, title, details, reason, data, file_name, archived_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([
            isset(MENTORA_ARCHIVE_CATEGORIES[$category]) ? $category : 'admin',
            $type,
            $recordId,
            $ownerId ?: null,
            mb_substr((string) ($options['title'] ?? MENTORA_ARCHIVE_TYPES[$type] ?? $type), 0, 255),
            isset($options['details']) ? mb_substr((string) $options['details'], 0, 500) : null,
            isset(MENTORA_ARCHIVE_REASONS[$reason]) ? $reason : 'deleted',
            json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            $fileName && preg_match('/^d-[a-f0-9]{24}\.[a-z]+$/', $fileName) ? $fileName : null,
            $me['id'] ?? null,
        ]);

    return (int) $pdo->lastInsertId();
}

/** Move a deleted document's file into uploads/archive/ (instead of deleting it). */
function mentora_archive_file(?string $storedName): void
{
    if ($storedName && preg_match('/^d-[a-f0-9]{24}\.[a-z]+$/', $storedName)) {
        $from = MENTORA_APP_ROOT . '/uploads/documents/' . $storedName;
        if (is_file($from)) {
            @rename($from, mentora_archive_folder() . '/' . $storedName);
        }
    }
}

/**
 * Archive a document (row + file) and delete it. For every page that deletes or replaces a document.
 * Inside a transaction, pass $moveFile = false and call mentora_archive_file() with the returned name after the
 * commit (so a rollback never leaves the document without its file).
 */
function mentora_archive_delete_document(PDO $pdo, int $documentId, string $reason = 'deleted', bool $moveFile = true): ?string
{
    $document = mentora_archive_fetch($pdo, 'documents', $documentId);
    if (!$document) {
        return null;
    }
    $ownerId = (int) ($document['owner_id'] ?? 0) ?: null;
    $owner = $ownerId ? mentora_archive_person_name($pdo, $ownerId) : null;
    mentora_archive_row($pdo, 'document', 'documents', $document, [
        'owner_id' => $ownerId,
        'category' => mentora_archive_role($pdo, $ownerId ?? ((int) ($document['uploaded_by'] ?? 0) ?: null)),
        'title' => (string) $document['name'],
        'details' => trim($document['category'] . ($owner ? ' · ' . $owner : '') . ($document['original_name'] ? ' · ' . $document['original_name'] : '')),
        'reason' => $reason,
        'links' => $reason === 'replaced' ? [] : mentora_archive_links($pdo, 'applications', 'resume_document_id', $documentId),
    ]);
    $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$documentId]);
    if ($moveFile) {
        mentora_archive_file($document['stored_name'] ?? null);
    }

    return $document['stored_name'] ?? null;
}

function mentora_archive_person_name(PDO $pdo, int $userId): ?string
{
    $query = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM users WHERE id = ?");
    $query->execute([$userId]);
    $name = $query->fetchColumn();

    return is_string($name) ? trim($name) : null;
}

/** The record came back another way (Reopen, Turn on): its open archive entries are marked restored. */
function mentora_archive_mark_restored(PDO $pdo, string $type, int $recordId): void
{
    $me = mentora_current_user();
    $pdo->prepare('UPDATE archive SET restored_at = NOW(), restored_by = ? WHERE record_type = ? AND record_id = ? AND restored_at IS NULL')
        ->execute([$me['id'] ?? null, $type, $recordId]);
}

/**
 * Delete permanently (admin/archive.php). Returns [ok, message].
 *   - a deleted record: its saved copy and archived file are erased (it's already gone from the site);
 *   - a declined application or turned-off account: the account itself is deleted, with everything in it
 *     (mentora_archive_delete_account), if it is still declined / turned off;
 *   - an entry that was restored: only the line in the Archive goes (the restored record stays).
 */
function mentora_archive_purge(PDO $pdo, int $archiveId): array
{
    $query = $pdo->prepare('SELECT * FROM archive WHERE id = ?');
    $query->execute([$archiveId]);
    $entry = $query->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        return [false, 'That archive entry no longer exists.'];
    }
    $title = '“' . $entry['title'] . '”';
    $data = json_decode((string) $entry['data'], true);
    $data = is_array($data) ? $data : [];

    if ($entry['restored_at'] !== null) {
        $pdo->prepare('DELETE FROM archive WHERE id = ?')->execute([$archiveId]);
        return [true, $title . ' was removed from the Archive. The restored record stays.'];
    }

    if (($data['kind'] ?? '') === 'status') {
        $table = (string) ($data['table'] ?? '');
        $expect = array_intersect_key((array) ($data['expect'] ?? []), array_flip(MENTORA_ARCHIVE_STATUS_TABLES[$table] ?? []));
        $userId = (int) ($entry['owner_id'] ?? 0);
        $recordId = (int) ($data['id'] ?? 0);
        // Only while it's still declined / turned off (someone may have reopened or turned it on meanwhile).
        $where = implode('', array_map(static fn($c) => " AND `$c` <=> ?", array_keys($expect)));
        $still = $expect && $userId ? $pdo->prepare("SELECT 1 FROM `$table` WHERE id = ?$where") : null;
        if ($still) {
            $still->execute([$recordId, ...array_values($expect)]);
        }
        if (!$still || !$still->fetchColumn()) {
            $pdo->prepare('DELETE FROM archive WHERE id = ?')->execute([$archiveId]);
            return [true, $title . ' is no longer declined or turned off, so the account was kept; only its Archive entry was removed.'];
        }
        $error = mentora_archive_delete_account($pdo, $userId);
        return $error === null
            ? [true, $title . ' was deleted permanently, with everything in the account.']
            : [false, $error];
    }

    $pdo->prepare('DELETE FROM archive WHERE id = ?')->execute([$archiveId]);
    mentora_archive_unlink($entry['file_name']);

    return [true, $title . ' was deleted permanently.'];
}

/** Erase an archived file (uploads/archive/). */
function mentora_archive_unlink(?string $fileName): void
{
    if ($fileName && preg_match('/^d-[a-f0-9]{24}\.[a-z]+$/', $fileName) && is_file(MENTORA_APP_ROOT . '/uploads/archive/' . $fileName)) {
        @unlink(MENTORA_APP_ROOT . '/uploads/archive/' . $fileName);
    }
}

/**
 * Delete an account for good. The database removes what belongs only to them (application, training, reports,
 * attendance, evaluations, notifications, messages sent to them...); things others use stay, without their name
 * (messages they sent in others' chats, clients and tasks they owned, team documents they uploaded). Their personal
 * documents, profile photo, attachments of the deleted messages and their Archive entries are erased too.
 * Returns null, or why it couldn't be done.
 */
function mentora_archive_delete_account(PDO $pdo, int $userId): ?string
{
    $me = mentora_current_user();
    if ($me !== null && (int) $me['id'] === $userId) {
        return 'You can’t delete your own account.';
    }
    $user = $pdo->prepare('SELECT avatar_path FROM users WHERE id = ?');
    $user->execute([$userId]);
    $avatar = $user->fetchColumn();
    if ($avatar === false) {
        return 'That account no longer exists.';
    }
    $collect = static function (string $sql) use ($pdo, $userId): array {
        $query = $pdo->prepare($sql);
        $query->execute([$userId]);
        return $query->fetchAll(PDO::FETCH_COLUMN);
    };
    $documents = $collect("SELECT stored_name FROM documents WHERE owner_id = ? AND category IN ('Application documents', 'Certificates') AND stored_name IS NOT NULL");
    $attachments = $collect('SELECT a.stored_name FROM message_attachments a JOIN messages m ON m.id = a.message_id WHERE m.recipient_id = ? AND a.stored_name IS NOT NULL');
    $archived = $collect('SELECT file_name FROM archive WHERE owner_id = ? AND file_name IS NOT NULL AND restored_at IS NULL');

    try {
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM documents WHERE owner_id = ? AND category IN ('Application documents', 'Certificates')")->execute([$userId]);
        $pdo->prepare('DELETE FROM archive WHERE owner_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Mentora: deleting account #' . $userId . ' failed: ' . $exception->getMessage());
        return 'The account couldn’t be deleted right now. Please try again.';
    }

    // Files, once the rows are gone.
    foreach ($documents as $storedName) {
        mentora_delete_document_file((string) $storedName);
    }
    foreach ($archived as $fileName) {
        mentora_archive_unlink((string) $fileName);
    }
    if (is_string($avatar) && preg_match('#^uploads/avatars/(u\d+-[a-f0-9]{16}\.(?:jpg|png|webp))$#', $avatar, $match)) {
        @unlink(MENTORA_APP_ROOT . '/uploads/avatars/' . $match[1]);
    }
    $stillUsed = $pdo->prepare('SELECT 1 FROM message_attachments WHERE stored_name = ? LIMIT 1');
    foreach ($attachments as $storedName) {
        $stillUsed->execute([$storedName]);
        if (!$stillUsed->fetchColumn() && preg_match('/^[A-Za-z0-9._-]+$/', (string) $storedName) === 1) {
            @unlink(MENTORA_APP_ROOT . '/uploads/messages/' . $storedName);
        }
    }

    return null;
}

/** Put an archived record back. Returns [ok, message]. */
function mentora_archive_restore(PDO $pdo, int $archiveId): array
{
    $query = $pdo->prepare('SELECT * FROM archive WHERE id = ?');
    $query->execute([$archiveId]);
    $entry = $query->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        return [false, 'That archive entry no longer exists.'];
    }
    if ($entry['restored_at'] !== null) {
        return [false, '“' . $entry['title'] . '” was already restored.'];
    }
    $data = json_decode((string) $entry['data'], true);
    $kind = is_array($data) ? ($data['kind'] ?? '') : '';
    $me = mentora_current_user();
    $markRestored = static function () use ($pdo, $archiveId, $me): void {
        $pdo->prepare('UPDATE archive SET restored_at = NOW(), restored_by = ? WHERE id = ?')->execute([$me['id'] ?? null, $archiveId]);
    };

    if ($kind === 'status') {
        $table = (string) ($data['table'] ?? '');
        $allowed = MENTORA_ARCHIVE_STATUS_TABLES[$table] ?? [];
        $restore = array_intersect_key((array) ($data['restore'] ?? []), array_flip($allowed));
        $expect = array_intersect_key((array) ($data['expect'] ?? []), array_flip($allowed));
        if (!$restore) {
            return [false, 'This entry can’t be restored.'];
        }
        $set = implode(', ', array_map(static fn($c) => "`$c` = ?", array_keys($restore)));
        $where = implode('', array_map(static fn($c) => " AND `$c` <=> ?", array_keys($expect)));
        $pdo->beginTransaction();
        $update = $pdo->prepare("UPDATE `$table` SET $set WHERE id = ?$where");
        $update->execute([...array_values($restore), (int) ($data['id'] ?? 0), ...array_values($expect)]);
        if ($update->rowCount() === 0) {
            $pdo->rollBack();
            return [false, '“' . $entry['title'] . '” has changed since it was archived (or was removed), so it can’t be restored from here.'];
        }
        $markRestored();
        $pdo->commit();

        return [true, '“' . $entry['title'] . '” was restored.'];
    }

    if ($kind !== 'row' || !in_array($data['table'] ?? '', MENTORA_ARCHIVE_ROW_TABLES, true) || !is_array($data['row'] ?? null)) {
        return [false, 'This entry can’t be restored.'];
    }
    $table = (string) $data['table'];
    $columns = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    $row = array_intersect_key($data['row'], array_flip($columns)); // columns removed since then are left out
    $exists = $pdo->prepare("SELECT 1 FROM `$table` WHERE id = ?");
    $exists->execute([(int) ($row['id'] ?? 0)]);
    if ($exists->fetchColumn()) {
        $markRestored();
        return [true, '“' . $entry['title'] . '” is already back.'];
    }
    // People it pointed to who were removed since: the link is cleared rather than blocking the restore.
    foreach (['owner_id', 'uploaded_by', 'evaluator_id', 'created_by'] as $userColumn) {
        if (!empty($row[$userColumn]) && mentora_archive_person_name($pdo, (int) $row[$userColumn]) === null) {
            $row[$userColumn] = null;
        }
    }
    $file = $entry['file_name'];
    $archivedFile = $file ? mentora_archive_folder() . '/' . $file : null;
    if ($archivedFile && !is_file($archivedFile)) {
        return [false, 'The file for “' . $entry['title'] . '” is missing from the archive folder, so it can’t be restored.'];
    }

    try {
        $pdo->beginTransaction();
        $names = implode(', ', array_map(static fn($c) => "`$c`", array_keys($row)));
        $marks = implode(', ', array_fill(0, count($row), '?'));
        $pdo->prepare("INSERT INTO `$table` ($names) VALUES ($marks)")->execute(array_values($row));
        foreach ((array) ($data['links'] ?? []) as $link) {
            $target = ($link['table'] ?? '') . '.' . ($link['column'] ?? '');
            $ids = array_values(array_filter(array_map('intval', (array) ($link['ids'] ?? []))));
            if ($ids && in_array($target, MENTORA_ARCHIVE_LINKS, true)) {
                // Only rows that still point nowhere are linked again (someone may have been reassigned meanwhile).
                $pdo->prepare("UPDATE `{$link['table']}` SET `{$link['column']}` = ? WHERE `{$link['column']}` IS NULL AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')
                    ->execute([(int) $row['id'], ...$ids]);
            }
        }
        if ($archivedFile && !@rename($archivedFile, MENTORA_APP_ROOT . '/uploads/documents/' . $file)) {
            throw new RuntimeException('file');
        }
        $markRestored();
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Mentora archive restore #' . $archiveId . ' failed: ' . $exception->getMessage());
        $why = match (true) {
            $exception instanceof RuntimeException => 'its file couldn’t be moved back',
            $table === 'client_tasks' => 'its client was deleted',
            $table === 'evaluations' => 'the person it was about was removed',
            in_array($table, ['departments', 'clients'], true) => 'another one with the same name or department exists now',
            default => 'something it depends on was removed',
        };
        return [false, '“' . $entry['title'] . '” couldn’t be restored: ' . $why . '.'];
    }

    return [true, '“' . $entry['title'] . '” was restored.'];
}
