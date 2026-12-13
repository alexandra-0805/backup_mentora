<?php

/**
 * AI screening (HR): Employee VA applications sorted by the AI resume review.
 *   Suitable   fills a department's lacking skills (that department was notified too)
 *   For review everything else, with the AI summary of skills and attainment; "flagged unsuitable" ones included
 * HR accepts a candidate (choosing the department they will join), declines, reopens, or re-runs the review.
 * Later, in order: record the accepted offer (after the evaluation), then assign the department (after training).
 * The department skill gaps are shown on the same page.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/screening.php';
require_once __DIR__ . '/../includes/hiring_progress.php';
require_once __DIR__ . '/../includes/intern_placement.php';
require_once __DIR__ . '/../includes/archive.php';
require_once __DIR__ . '/../includes/sample_applicants.php';

// Interns to place: interns whose evaluation is published, waiting for HR or an agent to assign their department.
if (mentora_is_post() && ($_POST['action'] ?? '') === 'place_intern') {
    $admin = mentora_post_user(['admin'], 'admin/screening.php?view=interns');
    $userId = (int) ($_POST['user_id'] ?? 0);
    [$saved, $message] = mentora_place_intern($pdo, $admin, $userId, (int) ($_POST['department_id'] ?? 0));
    mentora_flash($message, $saved ? 'success' : 'error');
    mentora_redirect('admin/screening.php?view=interns' . ($saved ? '' : '#i' . $userId));
}

if (mentora_is_post()) {
    $view = isset(MENTORA_SCREENING_VIEWS[$_POST['view'] ?? '']) ? $_POST['view'] : 'suitable';
    $admin = mentora_post_user(['admin'], 'admin/screening.php?view=' . $view);
    $action = (string) ($_POST['action'] ?? '');
    $userId = (int) ($_POST['user_id'] ?? 0);
    $back = 'admin/screening.php?view=' . $view;

    if ($action === 'screen_all') {
        $done = 0;
        foreach (mentora_unscreened_employees($pdo) as $person) {
            $done += mentora_ai_review_application($pdo, (int) $person['id']) ? 1 : 0;
        }
        mentora_flash($done ? 'Review finished for ' . $done . ' application(s).' : 'Nothing was waiting for a review.');
        mentora_redirect($back);
    }

    $person = mentora_person($pdo, $userId);
    $application = $pdo->prepare('SELECT id, status FROM applications WHERE user_id = ? ORDER BY id DESC LIMIT 1');
    $application->execute([$userId]);
    $application = $application->fetch();
    if (!$person || $person['pathway'] !== 'employee_va' || !$application) {
        mentora_flash('That application couldn’t be found.', 'error');
        mentora_redirect($back);
    }
    $name = trim($person['first_name'] . ' ' . $person['last_name']);
    $isSample = mentora_is_sample_email((string) $person['email']);

    if ($action === 'rerun') {
        $review = mentora_ai_review_application($pdo, $userId);
        mentora_flash($review ? $name . ': ' . MENTORA_AI_CATEGORIES[$review['category']][0] . ' · ' . $review['score'] . '/100.' : 'The review couldn’t run for ' . $name . '.', $review ? 'success' : 'error');
        mentora_redirect($back . '#r' . $userId);
    }
    if ($action === 'accept' && $application['status'] === 'pending') {
        $reviewed = $pdo->prepare('SELECT 1 FROM ai_reviews WHERE user_id = ? LIMIT 1');
        $reviewed->execute([$userId]);
        if (!$reviewed->fetchColumn()) {
            mentora_flash('Run the review for ' . $name . ' first.', 'error');
            mentora_redirect($back);
        }
        $departmentId = (int) ($_POST['department_id'] ?? 0);
        $department = array_values(array_filter(mentora_departments($pdo), static fn($d) => (int) $d['id'] === $departmentId))[0] ?? null;
        $full = $department ? mentora_department_full_error($pdo, $departmentId, $userId) : null; // includes/department_health.php
        if (!$department || $full !== null) {
            mentora_flash($full ?? 'Please choose a department.', 'error');
            mentora_redirect($back . '#r' . $userId);
        }
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE applications SET status = 'approved', reviewed_at = NOW(), planned_department_id = ? WHERE id = ?")->execute([$departmentId, $application['id']]);
        mentora_notify($pdo, $userId, 'Application accepted', 'Welcome aboard! Your evaluation is next.', 'applicant/employee/evaluation.php');
        // A sample applicant (includes/sample_applicants.php) is only practice: the agent isn't told.
        foreach ($isSample ? [] : mentora_department_agents($pdo, $departmentId) as $agentId) {
            mentora_notify($pdo, $agentId, 'Accepted: ' . $name, 'HR accepted ' . $name . ' for ' . $department['name'] . '. Their evaluation is next.', 'agent/evaluation_list.php?intern=' . $userId . '#create');
        }
        $pdo->commit();
        mentora_flash($name . ' was accepted for ' . $department['name'] . '. Next: their evaluation.');
        mentora_redirect('admin/screening.php?view=accepted#r' . $userId);
    }
    // After the evaluation: the interview is done and they accepted the offer, so training opens.
    if ($action === 'offer' && $application['status'] === 'approved' && empty($person['offer_accepted_at'])) {
        $blocked = mentora_step_blocked($pdo, $userId, 'employee_va', 'Interview & offer');
        if ($blocked === null) {
            $pdo->prepare('UPDATE applications SET offer_accepted_at = NOW() WHERE id = ? AND offer_accepted_at IS NULL')->execute([$application['id']]);
            mentora_notify($pdo, $userId, 'Offer accepted', 'Your interview and offer are complete. Start your employee training next.', 'applicant/employee/training.php');
        }
        mentora_flash($blocked ?? $name . '’s offer was recorded. Their training is now open.', $blocked === null ? 'success' : 'error');
        mentora_redirect('admin/screening.php?view=accepted#r' . $userId);
    }
    // After training: they join their department.
    if ($action === 'assign' && $application['status'] === 'approved' && empty($person['department_id'])) {
        $departmentId = (int) ($_POST['department_id'] ?? 0);
        $department = array_values(array_filter(mentora_departments($pdo), static fn($d) => (int) $d['id'] === $departmentId))[0] ?? null;
        $error = mentora_step_blocked($pdo, $userId, 'employee_va', 'Department')
            ?? ($department ? mentora_department_full_error($pdo, $departmentId, $userId) : 'Please choose a department.');
        if ($error === null) {
            $pdo->beginTransaction();
            $pdo->prepare('UPDATE users SET department_id = ? WHERE id = ?')->execute([$departmentId, $userId]);
            mentora_notify($pdo, $userId, 'You’re assigned to ' . $department['name'], 'You finished every step. Open your department page to see your team.', 'applicant/employee/department.php');
            foreach ($isSample ? [] : mentora_department_agents($pdo, $departmentId) as $agentId) {
                mentora_notify($pdo, $agentId, 'New team member: ' . $name, $name . ' joined ' . $department['name'] . '.', 'agent/candidates.php?view=accepted#r' . $userId);
            }
            $pdo->commit();
        }
        mentora_flash($error ?? $name . ' was assigned to ' . $department['name'] . '.', $error === null ? 'success' : 'error');
        mentora_redirect('admin/screening.php?view=accepted#r' . $userId);
    }
    if ($action === 'decline' && $application['status'] === 'pending') {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE applications SET status = 'rejected', reviewed_at = NOW() WHERE id = ?")->execute([$application['id']]);
        // Archive (admin/archive.php): restoring it puts the application back in screening, like Reopen.
        mentora_archive_status($pdo, 'screening', 'applications', (int) $application['id'], ['status' => 'rejected'], ['status' => 'pending', 'reviewed_at' => null, 'planned_department_id' => null], [
            'owner_id' => $userId,
            'category' => 'applicant',
            'title' => $name,
            'details' => 'Employee VA screening · ' . $person['email'],
            'reason' => 'declined',
            'snapshot' => ['Name' => $name, 'Email' => $person['email'], 'Pathway' => 'Employee VA', 'Step' => 'AI screening'],
        ]);
        $pdo->commit();
        mentora_notify($pdo, $userId, 'Application update', 'Thank you for applying. Your application wasn’t selected this time; we’ll keep your details on file.', 'applicant/employee/overview.php');
        mentora_flash($name . '’s application was declined.');
        mentora_redirect($back);
    }
    if ($action === 'reopen' && (!empty($person['offer_accepted_at']) || !empty($person['department_id']))) {
        mentora_flash($name . ' already passed this step, so the application can’t be reopened.', 'error');
        mentora_redirect('admin/screening.php?view=accepted#r' . $userId);
    }
    if ($action === 'reopen' && $application['status'] !== 'pending') {
        $pdo->prepare("UPDATE applications SET status = 'pending', reviewed_at = NULL, planned_department_id = NULL WHERE id = ?")->execute([$application['id']]);
        mentora_archive_mark_restored($pdo, 'screening', (int) $application['id']);
        mentora_flash($name . '’s application is back in screening.');
        mentora_redirect('admin/screening.php?view=review#r' . $userId);
    }
    mentora_flash('That action isn’t available for this application anymore.', 'error');
    mentora_redirect($back);
}

$pageTitle = 'Screening';
$activePage = 'dashboard.php'; // not in the sidebar; highlight the Dashboard it's opened from
require __DIR__ . '/../includes/admin_layout.php';

$view = ($_GET['view'] ?? '') === 'interns' ? 'interns' : (isset(MENTORA_SCREENING_VIEWS[$_GET['view'] ?? '']) ? $_GET['view'] : 'suitable');
$counts = mentora_screening_counts($pdo);
$interns = mentora_interns_to_place($pdo);
$rows = $view === 'interns' ? [] : mentora_screening_rows($pdo, $view);
$unscreened = mentora_unscreened_employees($pdo);
// Full departments can't be picked: full for VA employees (screening cards) or for interns (placement cards).
$departments = mentora_departments_with_room($pdo, 'employee_va');
$internDepartments = mentora_departments_with_room($pdo, 'internship');
$gaps = mentora_department_skill_map($pdo);
$lackingTotal = array_sum(array_map(static fn($d) => count($d['lacking']), $gaps));
?>
<div class="admin-heading">
    <div>
        <h1>Screening</h1>
        <p>Employee VA applications reviewed automatically and matched to the skills each department is lacking.</p>
    </div>
    <div class="admin-actions">
        <a class="admin-btn" href="export.php?type=screening"><?= mentora_icon('download') ?>Export screening</a>
        <a class="admin-btn" href="brain.php">Mentora Brain</a>
        <a class="admin-btn primary" href="department.php">Edit required skills</a>
    </div>
</div>
<?= mentora_flash_html() ?>
<div class="metric-grid">
    <a class="metric-card" href="?view=suitable"><small>Suitable</small><strong><?= $counts['suitable'] ?></strong><span>Fill lacking skills · waiting</span></a>
    <a class="metric-card" href="?view=review"><small>For review</small><strong><?= $counts['review'] ?></strong><span><?= $counts['flagged'] ?> flagged unsuitable</span></a>
    <a class="metric-card" href="?view=accepted"><small>Accepted</small><strong><?= $counts['accepted'] ?></strong><span>In evaluation, training or a team</span></a>
    <a class="metric-card" href="?view=interns"><small>Interns to place</small><strong><?= count($interns) ?></strong><span>Evaluated · waiting for a department</span></a>
    <div class="metric-card"><small>Lacking skills</small><strong><?= $lackingTotal ?></strong><span>Across <?= count($gaps) ?> departments</span></div>
</div>
<p class="notice">Review engine: <strong><?= mentora_h(mentora_ai_model_label()) ?></strong>. <?= mentora_ai_model_enabled()
    ? 'The writing model writes each summary; the rules engine checks it against the departments’ real skill gaps.'
    : 'No writing model is set up, so the built-in rules engine reviews applications. Add a model in ai/config.local.php for written summaries.' ?></p>
<?php if ($unscreened): ?>
    <section class="admin-panel">
        <h2>Waiting for a review <span class="badge warn"><?= count($unscreened) ?></span></h2>
        <p class="panel-subtitle">Applications submitted before screening was turned on, or whose review didn’t finish.</p>
        <?php foreach (array_slice($unscreened, 0, 5) as $person): ?>
            <div class="list-row"><span><?= mentora_h($person['first_name'] . ' ' . $person['last_name']) ?><br><small><?= mentora_h($person['email']) ?> · applied <?= date('d M Y', strtotime($person['applied_at'])) ?></small></span></div>
        <?php endforeach; ?>
        <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="action" value="screen_all"><input type="hidden" name="view" value="<?= mentora_h($view) ?>"><button class="admin-btn primary" type="submit">Run review for all</button></form>
    </section>
<?php endif; ?>
<nav class="application-tabs" aria-label="Screening results">
    <?php foreach (MENTORA_SCREENING_VIEWS as $key => [$label]): ?>
        <a href="?view=<?= $key ?>"<?= $key === $view ? ' aria-current="page"' : '' ?>><?= mentora_h($label) ?><b><?= $counts[$key] ?></b></a>
    <?php endforeach; ?>
    <a href="?view=interns"<?= $view === 'interns' ? ' aria-current="page"' : '' ?>>Interns to place<b><?= count($interns) ?></b></a>
</nav>
<?php if ($view === 'interns'): ?>
    <p class="panel-subtitle">Interns land here automatically once their evaluation is published. Review their profile and assign the department they belong to; a department is suggested from their skills. Agents see the same list in Department candidates.</p>
    <?php if (!$interns): ?>
        <section class="admin-panel"><p class="panel-subtitle">No interns waiting for a department. You’re notified when an intern’s evaluation is published.</p></section>
    <?php endif; ?>
    <?php foreach ($interns as $intern) { mentora_render_placement_card($intern, $internDepartments, null, '../agent/'); } ?>
<?php else: ?>
    <p class="panel-subtitle"><?= mentora_h(MENTORA_SCREENING_VIEWS[$view][1]) ?>.</p>
    <?php if (!$rows): ?>
        <section class="admin-panel"><p class="panel-subtitle">No candidates here yet. Applications appear as soon as they are reviewed.</p></section>
    <?php endif; ?>
    <?php foreach ($rows as $row) {
        // Accepted people: where they are now, for the next button (offer, then department).
        $steps = $row['application_status'] === 'approved' ? mentora_hiring_progress($pdo, ['id' => $row['user_id'], 'department_id' => $row['assigned_department_id']], 'employee') : null;
        mentora_render_screening_card($row, 'admin', $departments, $steps);
    } ?>
<?php endif; ?>
<?php mentora_render_skill_gaps($gaps, 'Department skill gaps', mentora_department_open_tasks($pdo)); ?>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
