<?php

/**
 * Self-study training order and the certificate of completion.
 *
 *   - Modules are done in order: a module opens only when every module before it is done.
 *   - The certificate (documents, category "Certificates", owner = the person) is made automatically:
 *     when the last module is finished, a PDF e-certificate is created (mentora_award_certificate) and the
 *     person is notified in the app and by email. The agent (or HR) can still replace it with their own file.
 *     The person can download it only after finishing every module (enforced in account/document.php too).
 *   - When the last module is finished, an intern also gets their AI assessment.
 */

declare(strict_types=1);

require_once __DIR__ . '/workflow.php';
require_once __DIR__ . '/pdf_export.php';
require_once __DIR__ . '/account_invites.php'; // mentora_app_url(), mentora_email_html(), the mailer

const MENTORA_CERTIFICATE_CATEGORY = 'Certificates';

/** The program a pathway's certificate is for. */
function mentora_certificate_program(string $pathway): string
{
    return mentora_pathway_folder($pathway) === 'intern'
        ? 'Student Virtual Assistant Training Program'
        : 'Professional Virtual Assistant Training Program';
}

/** Module keys this person has finished. */
function mentora_done_modules(PDO $pdo, int $userId): array
{
    $query = $pdo->prepare('SELECT module_key FROM training_progress WHERE user_id = ?');
    $query->execute([$userId]);

    return $query->fetchAll(PDO::FETCH_COLUMN);
}

/** A module is open when every module before it is done (the first is always open). */
function mentora_module_unlocked(array $modules, array $doneKeys, string $key): bool
{
    foreach (array_keys($modules) as $moduleKey) {
        if ($moduleKey === $key) {
            return true;
        }
        if (!in_array($moduleKey, $doneKeys, true)) {
            return false;
        }
    }

    return false;
}

/** The module that has to be finished before $key can open, or null. */
function mentora_module_blocker(array $modules, array $doneKeys, string $key): ?string
{
    foreach (array_keys($modules) as $moduleKey) {
        if ($moduleKey === $key) {
            return null;
        }
        if (!in_array($moduleKey, $doneKeys, true)) {
            return $moduleKey;
        }
    }

    return null;
}

function mentora_training_complete(PDO $pdo, int $userId, string $pathway): bool
{
    $modules = array_keys(mentora_training_modules($pathway));

    return !array_diff($modules, mentora_done_modules($pdo, $userId));
}

/** The certificate file uploaded for this person (newest), or null. */
function mentora_training_certificate(PDO $pdo, int $userId): ?array
{
    $query = $pdo->prepare(
        "SELECT d.id, d.name, d.original_name, d.size, d.created_at, CONCAT(u.first_name, ' ', u.last_name) AS uploaded_by_name
         FROM documents d LEFT JOIN users u ON u.id = d.uploaded_by
         WHERE d.owner_id = ? AND d.category = ? AND d.stored_name IS NOT NULL
         ORDER BY d.created_at DESC, d.id DESC LIMIT 1"
    );
    $query->execute([$userId, MENTORA_CERTIFICATE_CATEGORY]);

    return $query->fetch() ?: null;
}

/**
 * Upload (replacing any earlier one) or remove a person's certificate. For agent/edit_intern.php and
 * admin/user_edit.php. Returns [ok, message].
 */
function mentora_handle_certificate_post(PDO $pdo, array $staff, array $person, string $action): array
{
    $userId = (int) $person['id'];
    $old = $pdo->prepare('SELECT id, stored_name FROM documents WHERE owner_id = ? AND category = ?');
    $old->execute([$userId, MENTORA_CERTIFICATE_CATEGORY]);
    $previous = $old->fetchAll();

    if ($action === 'remove_certificate') {
        foreach ($previous as $document) {
            $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$document['id']]);
            mentora_delete_document_file($document['stored_name']);
        }
        return [true, 'Certificate removed.'];
    }

    $file = $_FILES['certificate'] ?? null;
    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        return [false, 'Upload the certificate as a PDF, JPG or PNG file.'];
    }
    $stored = mentora_store_document('certificate');
    if (!$stored['ok']) {
        return [false, $stored['error']];
    }
    $fullName = trim($person['first_name'] . ' ' . $person['last_name']);
    $pdo->prepare("INSERT INTO documents (name, owner_id, uploaded_by, category, status, stored_name, original_name, mime, size)
        VALUES (?, ?, ?, ?, 'published', ?, ?, ?, ?)")
        ->execute([
            'Certificate of completion · ' . $fullName,
            $userId,
            $staff['id'],
            MENTORA_CERTIFICATE_CATEGORY,
            $stored['stored_name'],
            $stored['original_name'],
            $stored['mime'],
            $stored['size']
        ]);
    foreach ($previous as $document) { // the new file replaces the old one
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$document['id']]);
        mentora_delete_document_file($document['stored_name']);
    }

    $complete = mentora_training_complete($pdo, $userId, $person['pathway']);
    if ($complete) {
        mentora_notify(
            $pdo,
            $userId,
            'Your certificate is ready',
            'Download your certificate of completion from your Training page.',
            'applicant/' . mentora_pathway_folder($person['pathway']) . '/training.php#certificate'
        );
    }

    return [
        true,
        'Certificate uploaded. ' . ($complete ? $person['first_name'] . ' can download it now.' : $person['first_name'] . ' can download it after finishing all modules.')
    ];
}

/**
 * The certificate design (assets/images/certificate-template.png): logo, waves, ribbon, seal and the founder's
 * signature are part of the picture. The name, program and date spots are left blank and filled in per person.
 * Positions below are in points on the A4 landscape page (842 x 595), measured from the bottom-left corner.
 */
const MENTORA_CERTIFICATE_TEMPLATE = '/assets/images/certificate-template.png';

/** Draw the e-certificate: one A4 landscape page, returned as PDF bytes. $issuedOn is e.g. "December 4, 2026". */
function mentora_certificate_pdf(array $person, string $number, string $issuedOn): string
{
    [$width, $height] = MENTORA_PDF_PAGE;
    $name = trim($person['first_name'] . ' ' . $person['last_name']);
    $template = mentora_pdf_png(MENTORA_APP_ROOT . MENTORA_CERTIFICATE_TEMPLATE);
    if ($template) {
        $black = [0, 0, 0];
        $teal = [0, 0.376, 0.412]; // rgb(0, 96, 105), the teal of the design's text
        // Serif text centred on $centreX, shrunk if it's wider than $maxWidth.
        $serif = static function (float $centreX, float $y, string $text, float $size, float $maxWidth) use ($black): string {
            $text = mentora_pdf_text($text);
            $textWidth = mentora_pdf_times_width($text, $size);
            if ($textWidth > $maxWidth) {
                $size *= $maxWidth / $textWidth;
                $textWidth = $maxWidth;
            }
            return mentora_pdf_serif_op($centreX - $textWidth / 2, $y, $text, $size, $black);
        };
        $program = mentora_pdf_text(mb_strtoupper(mentora_certificate_program($person['pathway'])));
        $programSize = min(11.0, 11.0 * 430 / max(1, mentora_pdf_width($program, 11.0, true)));
        $numberText = mentora_pdf_text('Certificate no. ' . $number);

        $page = mentora_pdf_image_op('Design', 0, 0, $width, $height)
            . $serif($width / 2, 251, $name, 27, 420)                      // on the line under "proudly presented to"
            . mentora_pdf_text_op(($width - mentora_pdf_width($program, $programSize, true)) / 2, 203, $program, $programSize, true, $teal)
            . $serif(617, 91.5, $issuedOn, 11.5, 110)                       // above the "DATE" line
            . mentora_pdf_text_op(($width - mentora_pdf_width($numberText, 6.5, false)) / 2, 31, $numberText, 6.5, false, $teal);

        return mentora_pdf_document([$page], 'Certificate of completion - ' . mentora_pdf_text($name), ['Design' => $template]);
    }

    // Backup design, used only if the template picture is missing.
    $teal = [0.043, 0.384, 0.365];
    $gold = [0.722, 0.580, 0.255];
    $dark = [0.114, 0.114, 0.122];
    $grey = [0.36, 0.36, 0.38];
    $white = [1, 1, 1];
    // Text centred across the page, shrunk if it's too wide.
    $centred = static function (float $y, string $text, float $size, bool $bold, array $rgb, float $maxWidth = 720.0) use ($width): string {
        $text = mentora_pdf_text($text);
        $textWidth = mentora_pdf_width($text, $size, $bold);
        if ($textWidth > $maxWidth) {
            $size *= $maxWidth / $textWidth;
            $textWidth = $maxWidth;
        }
        return mentora_pdf_text_op(($width - $textWidth) / 2, $y, $text, $size, $bold, $rgb);
    };

    $modules = mentora_training_modules($person['pathway']);
    $hours = array_sum(array_map(static fn(array $module): float => (float) $module[1], $modules));
    $name = trim($person['first_name'] . ' ' . $person['last_name']);

    // The Mentora logo at the top (assets/images/mentora-logo.png); the text "MENTORA PH" if it can't be read.
    $logo = mentora_pdf_png(MENTORA_APP_ROOT . '/assets/images/mentora-logo.png');
    $logoSize = 76.0;
    $top = $logo
        ? mentora_pdf_image_op('Logo', ($width - $logoSize) / 2, 462, $logoSize, $logoSize * $logo['height'] / $logo['width'])
        : $centred(500, 'MENTORA PH', 13, true, $teal);

    $page = mentora_pdf_rect(0, 0, $width, $height, $white)
        // Frame: a thick teal border, then a thin gold line inside it.
        . mentora_pdf_rect(20, 20, $width - 40, $height - 40, $teal)
        . mentora_pdf_rect(28, 28, $width - 56, $height - 56, $white)
        . mentora_pdf_rect(38, 38, $width - 76, $height - 76, $gold)
        . mentora_pdf_rect(39.5, 39.5, $width - 79, $height - 79, $white)
        . $top
        . $centred(422, 'CERTIFICATE OF COMPLETION', 30, true, $teal)
        . mentora_pdf_rect(($width - 90) / 2, 406, 90, 2, $gold)
        . $centred(376, 'This certifies that', 13, false, $grey)
        . $centred(332, $name, 34, true, $dark, 640)
        . mentora_pdf_rect(($width - 440) / 2, 318, 440, 1, $grey)
        . $centred(290, 'has successfully completed the', 13, false, $grey)
        . $centred(262, mentora_certificate_program($person['pathway']), 20, true, $teal)
        . $centred(238, count($modules) . ' self-study modules · ' . rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.') . ' hours of training', 12, false, $grey)
        // Two signature-style lines at the bottom: the date and who issued it.
        . mentora_pdf_rect(150, 150, 200, 1, $dark)
        . mentora_pdf_text_op(150 + (200 - mentora_pdf_width(mentora_pdf_text($issuedOn), 12, true)) / 2, 158, mentora_pdf_text($issuedOn), 12, true, $dark)
        . mentora_pdf_text_op(150 + (200 - mentora_pdf_width('Date issued', 10, false)) / 2, 136, 'Date issued', 10, false, $grey)
        . mentora_pdf_rect($width - 350, 150, 200, 1, $dark)
        . mentora_pdf_text_op($width - 350 + (200 - mentora_pdf_width('Mentora PH Training Team', 12, true)) / 2, 158, 'Mentora PH Training Team', 12, true, $dark)
        . mentora_pdf_text_op($width - 350 + (200 - mentora_pdf_width('Issued by', 10, false)) / 2, 136, 'Issued by', 10, false, $grey)
        . $centred(70, 'Certificate no. ' . $number, 9, false, $grey);

    return mentora_pdf_document([$page], 'Certificate of completion - ' . mentora_pdf_text($name), $logo ? ['Logo' => $logo] : []);
}

/** A certificate's number: "MPH-" + the person's code + the year it was issued, e.g. MPH-INT-0100-2026. */
function mentora_certificate_number(array $person, int $issuedAt): string
{
    return 'MPH-' . ($person['user_code'] ?: $person['id']) . '-' . date('Y', $issuedAt);
}

/**
 * Rebuild someone's e-certificate after their name was changed (admin/user_edit.php, agent/edit_intern.php),
 * so it shows the new name. Keeps the original issue date and certificate number. Only for certificates
 * Mentora made: a file staff uploaded is left as it is. Returns true when the certificate was rebuilt.
 */
function mentora_refresh_certificate_name(PDO $pdo, int $userId): bool
{
    // The current certificate (the newest), only if Mentora made it (no uploader).
    $query = $pdo->prepare('SELECT id, stored_name, uploaded_by, created_at FROM documents
        WHERE owner_id = ? AND category = ? AND stored_name IS NOT NULL ORDER BY created_at DESC, id DESC LIMIT 1');
    $query->execute([$userId, MENTORA_CERTIFICATE_CATEGORY]);
    $certificate = $query->fetch();
    $person = mentora_person($pdo, $userId);
    if (!$certificate || $certificate['uploaded_by'] !== null || !$person
        || !preg_match('/^d-[a-f0-9]{24}\.pdf$/', (string) $certificate['stored_name'])) {
        return false;
    }
    try {
        $issuedAt = strtotime((string) $certificate['created_at']) ?: time();
        $pdf = mentora_certificate_pdf($person, mentora_certificate_number($person, $issuedAt), date('F j, Y', $issuedAt));
        if (file_put_contents(MENTORA_APP_ROOT . '/uploads/documents/' . $certificate['stored_name'], $pdf) === false) {
            error_log('Mentora certificate: could not rebuild the certificate of user ' . $userId . '.');
            return false;
        }
        $pdo->prepare('UPDATE documents SET name = ?, original_name = ?, size = ? WHERE id = ?')->execute([
            'Certificate of completion · ' . trim($person['first_name'] . ' ' . $person['last_name']),
            mentora_certificate_file_name($person),
            strlen($pdf),
            $certificate['id'],
        ]);
    } catch (Throwable $exception) {
        error_log('Mentora certificate rebuild failed: ' . $exception->getMessage()); // never blocks saving the name
        return false;
    }

    return true;
}

/** The file name of a person's e-certificate: their own name first, e.g. "Juan Dela Cruz - Certificate of Completion.pdf". */
function mentora_certificate_file_name(array $person): string
{
    $name = trim(preg_replace('/[^\p{L}\p{N} .\'-]+/u', '', trim($person['first_name'] . ' ' . $person['last_name'])) ?? '');

    return ($name !== '' ? $name : 'Mentora') . ' - Certificate of Completion.pdf';
}

/**
 * Make the e-certificate for someone who finished every module and save it as their certificate.
 * Does nothing (returns null) if they aren't done yet or already have one. Returns the new certificate.
 */
function mentora_issue_certificate(PDO $pdo, array $person): ?array
{
    $userId = (int) $person['id'];
    if (!mentora_training_complete($pdo, $userId, $person['pathway']) || mentora_training_certificate($pdo, $userId)) {
        return null;
    }
    $folder = MENTORA_APP_ROOT . '/uploads/documents';
    if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
        error_log('Mentora certificate: the documents folder could not be created.');
        return null;
    }
    $pdf = mentora_certificate_pdf($person, mentora_certificate_number($person, time()), date('F j, Y'));
    $storedName = 'd-' . bin2hex(random_bytes(12)) . '.pdf';
    if (file_put_contents($folder . '/' . $storedName, $pdf) === false) {
        error_log('Mentora certificate: the PDF could not be saved for user ' . $userId . '.');
        return null;
    }
    $fullName = trim($person['first_name'] . ' ' . $person['last_name']);
    // uploaded_by stays empty: made by Mentora, not uploaded by a person.
    $pdo->prepare("INSERT INTO documents (name, owner_id, uploaded_by, category, status, stored_name, original_name, mime, size)
        VALUES (?, ?, NULL, ?, 'published', ?, ?, 'application/pdf', ?)")
        ->execute([
            'Certificate of completion · ' . $fullName,
            $userId,
            MENTORA_CERTIFICATE_CATEGORY,
            $storedName,
            mentora_certificate_file_name($person),
            strlen($pdf),
        ]);

    return mentora_training_certificate($pdo, $userId);
}

/** Tell the person their certificate is ready: a notification, and an email when email is set up. */
function mentora_send_certificate_notice(PDO $pdo, array $person): void
{
    $page = 'applicant/' . mentora_pathway_folder($person['pathway']) . '/training.php#certificate';
    mentora_notify($pdo, (int) $person['id'], 'Your certificate is ready', 'You finished all modules. Download your certificate of completion from your Training page.', $page);
    if (!mentora_mail_enabled() || empty($person['email'])) {
        return;
    }
    $program = mentora_certificate_program($person['pathway']);
    $url = mentora_app_url($page);
    $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $text = "Hi {$person['first_name']},\n\n"
        . "Congratulations! You finished every module of the {$program}. Your certificate of completion is ready.\n\n"
        . "Download it from your Training page: {$url}\n\nMentora PH";
    $html = mentora_email_html(
        'Certificate of completion',
        'Congratulations, ' . $e($person['first_name']) . '!',
        '<p style="margin:0 0 22px;font-size:15px;line-height:1.6;color:#3a3a3c;">You finished every module of the <strong>' . $e($program) . '</strong>. Your certificate of completion is ready to download.</p>',
        'Download my certificate',
        $url,
        'Sign in to Mentora to open your Training page.',
        'Mentora PH'
    );
    $result = mentora_send_mail((string) $person['email'], trim($person['first_name'] . ' ' . $person['last_name']), 'Your Mentora certificate of completion', $text, $html);
    if (!$result['ok']) {
        error_log('Mentora certificate email to ' . $person['email'] . ' failed: ' . $result['error']);
    }
}

/**
 * Make and send the certificate if it's due (every module done, none yet). Returns true when one was sent now.
 * Called when the last module is finished, and from the Training page for anyone who finished before this existed.
 */
function mentora_award_certificate(PDO $pdo, array $person): bool
{
    try {
        if (mentora_issue_certificate($pdo, $person) === null) {
            return false;
        }
    } catch (Throwable $exception) {
        error_log('Mentora certificate failed: ' . $exception->getMessage()); // never blocks the training step
        return false;
    }
    mentora_send_certificate_notice($pdo, $person);

    return true;
}

/**
 * Called when someone finishes a module: on the last one, make and send the certificate, and for
 * an intern run the AI assessment and ranking (ai/intern_assessment.php), which hands them to their agent.
 */
function mentora_after_module_finished(PDO $pdo, array $person): void
{
    if (!mentora_training_complete($pdo, (int) $person['id'], $person['pathway'])) {
        return;
    }
    if (mentora_pathway_folder($person['pathway']) === 'intern') {
        require_once __DIR__ . '/../ai/intern_assessment.php';
        try {
            mentora_ai_assess_intern($pdo, (int) $person['id']);
        } catch (Throwable $exception) {
            error_log('Mentora AI assessment failed: ' . $exception->getMessage()); // never blocks the training step
        }
    }
    $name = trim($person['first_name'] . ' ' . $person['last_name']);
    if (mentora_training_certificate($pdo, (int) $person['id'])) {
        mentora_send_certificate_notice($pdo, $person); // an agent had already uploaded one
        return;
    }
    if (mentora_award_certificate($pdo, $person)) {
        return; // the e-certificate was made and sent
    }
    // Backup: the e-certificate couldn't be made, so ask a person to upload one.
    $isIntern = mentora_pathway_folder($person['pathway']) === 'intern';
    $title = 'Upload a certificate: ' . $name;
    $body = $name . ' finished all training modules and is waiting for their certificate of completion.';
    if ($isIntern && !empty($person['agent_id'])) {
        mentora_notify($pdo, (int) $person['agent_id'], $title, $body, 'agent/edit_intern.php?id=' . (int) $person['id'] . '#certificate');
    } elseif ($isIntern) {
        mentora_notify_roles($pdo, ['agent'], $title, $body, 'agent/edit_intern.php?id=' . (int) $person['id'] . '#certificate');
    } else {
        mentora_notify_roles($pdo, ['admin'], $title, $body, 'admin/user_edit.php?id=' . (int) $person['id'] . '#certificate');
    }
}

/** The upload / replace / remove panel for staff ($action = the page the form posts to). */
function mentora_render_certificate_panel(PDO $pdo, array $person, string $action, string $rootPrefix): void
{
    $modules = mentora_training_modules($person['pathway']);
    $doneCount = count(array_intersect(array_keys($modules), mentora_done_modules($pdo, (int) $person['id'])));
    $certificate = mentora_training_certificate($pdo, (int) $person['id']);
    $complete = $doneCount >= count($modules);
    ?>
    <section class="admin-panel" id="certificate" style="margin-top:16px">
        <h2>Certificate of completion <span class="badge <?= $certificate ? '' : ($complete ? 'warn' : 'info') ?>"><?= $certificate ? 'Issued' : ($complete ? 'Waiting for upload' : 'Not yet') ?></span>
        </h2>
        <p class="panel-subtitle"><?= mentora_h($person['first_name']) ?> has finished <?= $doneCount ?> of <?= count($modules) ?> self-study modules. <?= $complete
            ? 'Mentora makes and sends their e-certificate automatically. You can replace it with your own file.'
            : 'Mentora makes and sends their e-certificate automatically when they finish all modules.' ?></p>
        <?php if ($certificate): ?>
            <div class="list-row">
                <span><?= mentora_h($certificate['original_name']) ?><br><small><?= mentora_format_bytes((int) $certificate['size']) ?><?= $certificate['uploaded_by_name']
                    ? ' · uploaded ' . date('d M Y', strtotime($certificate['created_at'])) . ' by ' . mentora_h($certificate['uploaded_by_name'])
                    : ' · issued automatically ' . date('d M Y', strtotime($certificate['created_at'])) ?></small></span>
                <span class="row-actions"><a class="admin-btn"
                    href="<?= $rootPrefix ?>account/document.php?id=<?= (int) $certificate['id'] ?>"
                    target="_blank"
                    rel="noopener"><?= mentora_icon('view') ?>Open</a>
                    <form method="post" action="<?= mentora_h($action) ?>"><?= mentora_csrf_field() ?><input type="hidden" name="id" value="<?= (int) $person['id'] ?>"><button class="admin-btn" type="submit" name="action" value="remove_certificate" data-confirm-title="Remove this certificate?" data-confirm="<?= $complete
                        ? 'Mentora will make a new e-certificate the next time ' . mentora_h($person['first_name']) . ' opens their Training page.'
                        : mentora_h($person['first_name']) . ' won’t be able to download it until you upload a new one.' ?>" data-confirm-tone="danger" data-confirm-action="Remove">Remove</button>
                    </form>
                    </span>
                    </div>
        <?php endif; ?>
        <form method="post" action="<?= mentora_h($action) ?>" enctype="multipart/form-data" class="table-toolbar">
            <?= mentora_csrf_field() ?><input type="hidden"
                name="id"
                value="<?= (int) $person['id'] ?>"><input type="hidden" name="action" value="upload_certificate">
            <input type="file" name="certificate" required accept=".pdf,.jpg,.jpeg,.png" aria-label="Certificate file">
            <button class="admin-btn primary"
                type="submit"
                data-confirm-title="<?= $certificate ? 'Replace the certificate?' : 'Upload this certificate?' ?>"
                data-confirm="<?= $complete
                    ? mentora_h($person['first_name']) . ' will be notified and can download it right away.'
                    : mentora_h($person['first_name']) . ' can download it after finishing all modules.' ?>"><?= mentora_icon('upload') ?><?= $certificate ? 'Replace certificate' : 'Upload certificate' ?></button>
        </form>
        <p class="panel-subtitle">PDF, JPG or PNG · up to 10 MB.</p>
    </section>
    <?php
}
