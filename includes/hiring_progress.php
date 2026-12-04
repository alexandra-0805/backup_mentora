<?php

/**
 * Hiring progress for the signed-in applicant (applicant/employee/overview.php and
 * applicant/intern/overview.php), worked out from their own records:
 *
 *   Application       applications row (the qualifications form or resume)
 *   Screening         employees: the AI-supported review + HR's decision (applications.status "approved")
 *   Evaluation        any published evaluation = complete, otherwise in review
 *   Interview & offer applications.offer_accepted_at (HR records it in admin/screening.php)
 *   Training          training_records: modules completed / total, or status "completed"
 *   AI assessment     interns: ai_assessments after training (their agent handles them from here)
 *   Department/Team   users.department_id
 *   Task reporting    training_records.hours_logged against the required internship hours
 *
 * Interns: Application -> Core training -> AI assessment -> Evaluation -> Team assignment -> Task reporting.
 * Employees: Application -> Screening -> Evaluation -> Interview & offer -> Training -> Department.
 * Each step is "done", "current" (the first step not done yet) or "upcoming". The order is strict: a step is done
 * only when every step before it is done too, even if its own record already exists. Pages and saves for a later
 * step are stopped with mentora_step_blocked(); the database stops them too (includes/step_rules.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/workflow.php';

/**
 * @return array{steps: list<array{label: string, state: string, detail: string, href: string}>,
 *               done: int, total: int, current: ?array, appliedAt: ?string, percent: int, hasAccount: bool}
 */
function mentora_hiring_progress(PDO $pdo, array $user, string $pathway): array
{
    $userId = (int) ($user['id'] ?? 0);
    $isIntern = $pathway === 'intern';

    $application = $evaluation = $training = $department = $assessment = null;
    $screened = false;
    if ($userId > 0) {
        $query = $pdo->prepare('SELECT required_hours, status, offer_accepted_at, created_at FROM applications WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $query->execute([$userId]);
        $application = $query->fetch() ?: null;

        $query = $pdo->prepare('SELECT EXISTS (SELECT 1 FROM ai_reviews WHERE user_id = ?)');
        $query->execute([$userId]);
        $screened = (bool) $query->fetchColumn();

        $query = $pdo->prepare('SELECT tier, ready FROM ai_assessments WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $query->execute([$userId]);
        $assessment = $query->fetch() ?: null;

        $query = $pdo->prepare('SELECT score, status, updated_at FROM evaluations WHERE user_id = ? ORDER BY status = "published" DESC, updated_at DESC, id DESC LIMIT 1');
        $query->execute([$userId]);
        $evaluation = $query->fetch() ?: null;

        $query = $pdo->prepare('SELECT modules_completed, modules_total, hours_logged, status FROM training_records WHERE user_id = ?');
        $query->execute([$userId]);
        $training = $query->fetch() ?: null;

        if (!empty($user['department_id'])) {
            $query = $pdo->prepare('SELECT name FROM departments WHERE id = ?');
            $query->execute([(int) $user['department_id']]);
            $department = $query->fetchColumn() ?: null;
        }
    }

    $date = static fn(?string $value): string => $value ? date('d M Y', strtotime($value)) : '';

    // Application
    $applicationDone = $application !== null;
    $applicationDetail = $applicationDone ? 'Submitted ' . $date($application['created_at']) : 'Complete your application form';

    // Evaluation
    $evaluationStatus = (string) ($evaluation['status'] ?? '');
    $evaluationDone = $evaluationStatus === 'published';
    $evaluationDetail = match (true) {
        $evaluationDone && $evaluation['score'] !== null => 'Score ' . rtrim(rtrim((string) $evaluation['score'], '0'), '.') . ' / 5',
        $evaluationDone => 'Results published',
        $evaluation !== null => 'In review',
        default => 'Awaiting evaluator',
    };

    // Training
    $modulesDone = (int) ($training['modules_completed'] ?? 0);
    $modulesTotal = count(mentora_training_modules($pathway));
    $trainingStarted = $training !== null;
    // Same rule as the database (includes/step_rules.php).
    $recordTotal = (int) ($training['modules_total'] ?? 0);
    $trainingDone = $trainingStarted && (($training['status'] ?? '') === 'completed' || ($recordTotal > 0 && $modulesDone >= $recordTotal));
    $trainingDetail = match (true) {
        $trainingDone => 'All ' . $modulesTotal . ' modules done',
        ($training['status'] ?? '') === 'on_hold' => 'On hold · ' . $modulesDone . ' of ' . $modulesTotal,
        $trainingStarted => $modulesDone . ' of ' . $modulesTotal . ' modules',
        default => 'Not started',
    };

    // Department / team
    $departmentDone = $department !== null;
    $departmentDetail = $departmentDone ? (string) $department : 'Awaiting assignment';

    $steps = [];
    $steps[] = ['label' => 'Application', 'done' => $applicationDone, 'detail' => $applicationDetail, 'href' => $applicationDone ? 'profile.php' : 'form.php'];

    if ($isIntern) {
        // Interns go straight from the form to training; the AI assessment follows, then the agent takes over.
        $requiredHours = max(1, (int) ($application['required_hours'] ?? 480));
        $hours = (float) ($training['hours_logged'] ?? 0);
        $hoursText = rtrim(rtrim(number_format($hours, 1, '.', ''), '0'), '.');
        $steps[] = ['label' => 'Core training', 'done' => $trainingDone, 'detail' => $trainingDetail, 'href' => 'training.php'];
        $steps[] = [
            'label' => 'AI assessment',
            'done' => $assessment !== null,
            'detail' => $assessment !== null ? 'Reviewed with your agent' : ($trainingDone ? 'Being prepared' : 'After training'),
            'href' => 'training.php',
        ];
        $steps[] = ['label' => 'Evaluation', 'done' => $evaluationDone, 'detail' => $evaluationDetail, 'href' => 'evaluation.php'];
        $steps[] = ['label' => 'Team assignment', 'done' => $departmentDone, 'detail' => $departmentDetail, 'href' => 'team-agent.php'];
        $steps[] = [
            'label' => 'Task reporting',
            'done' => $hours >= $requiredHours,
            'detail' => $hours > 0 ? $hoursText . ' / ' . $requiredHours . ' hrs' : 'No hours yet',
            'href' => 'reporting.php',
        ];
    } else {
        $decision = (string) ($application['status'] ?? '');
        $steps[] = [
            'label' => 'Screening',
            'done' => $decision === 'approved' && $screened,
            'detail' => match (true) {
                $decision === 'approved' && $screened => 'Accepted by HR',
                $decision === 'rejected' => 'Not selected this time',
                $screened => 'Reviewed · with HR',
                $applicationDone => 'AI review in progress',
                default => 'After your application',
            },
            'href' => 'overview.php',
        ];
        $steps[] = ['label' => 'Evaluation', 'done' => $evaluationDone, 'detail' => $evaluationDetail, 'href' => 'evaluation.php'];
        $offerDone = !empty($application['offer_accepted_at']);
        $steps[] = [
            'label' => 'Interview & offer',
            'done' => $offerDone,
            'detail' => $offerDone ? 'Offer accepted' : ($evaluationDone ? 'HR will contact you' : 'After evaluation'),
            'href' => 'evaluation.php',
        ];
        $steps[] = ['label' => 'Training', 'done' => $trainingDone, 'detail' => $trainingDetail, 'href' => 'training.php'];
        $steps[] = ['label' => 'Department', 'done' => $departmentDone, 'detail' => $departmentDetail, 'href' => 'department.php'];
    }

    // The first step that isn't done is the current one; everything after it is upcoming, whatever its own record says.
    $doneCount = 0;
    $current = null;
    foreach ($steps as $index => $step) {
        if ($step['done'] && $current === null) {
            $steps[$index]['state'] = 'done';
            $doneCount++;
        } elseif ($current === null) {
            $steps[$index]['state'] = 'current';
            $current = $steps[$index] + ['number' => $index + 1];
        } else {
            $steps[$index]['state'] = 'upcoming';
            $steps[$index]['detail'] = 'After ' . $steps[$index - 1]['label'];
        }
        unset($steps[$index]['done']);
    }

    return [
        'steps' => $steps,
        'done' => $doneCount,
        'total' => count($steps),
        'current' => $current,
        'appliedAt' => $application['created_at'] ?? ($user['created_at'] ?? null),
        'percent' => (int) round($doneCount / count($steps) * 100),
        'hasAccount' => $userId > 0,
    ];
}

/**
 * Why $step can't happen yet for this person ("Finish Evaluation first."), or null when they have reached it.
 * $afterStep: the step itself must be done too, not only reached.
 */
function mentora_step_blocked(PDO $pdo, int $userId, string $pathway, string $step, bool $afterStep = false): ?string
{
    $query = $pdo->prepare('SELECT id, department_id, created_at FROM users WHERE id = ?');
    $query->execute([$userId]);
    $progress = mentora_hiring_progress($pdo, $query->fetch() ?: ['id' => $userId], mentora_pathway_folder($pathway));

    return mentora_progress_blocked($progress, $step, $afterStep);
}

/** The same, from progress that was already worked out. */
function mentora_progress_blocked(array $progress, string $step, bool $afterStep = false): ?string
{
    $state = array_column($progress['steps'], 'state', 'label')[$step] ?? 'upcoming';

    return $state === 'done' || ($state === 'current' && !$afterStep)
        ? null
        : 'Steps go in order. Finish “' . ($progress['current']['label'] ?? $step) . '” first.';
}

/**
 * Workspace pages that open only at their step: page => [step, the step must be done].
 * The end-of-day report (reporting.php) opens with training and stays open every day after that.
 */
const MENTORA_PAGE_STEPS = [
    'intern' => [
        'training.php' => ['Core training', false],
        'reporting.php' => ['Core training', false],
        'evaluation.php' => ['Evaluation', false],
        'team-agent.php' => ['Team assignment', false],
    ],
    'employee' => [
        'evaluation.php' => ['Evaluation', false],
        'training.php' => ['Training', false],
        'reporting.php' => ['Training', false],
        'department.php' => ['Department', false],
    ],
];

/** The step that opens the end-of-day report for this pathway folder (intern or employee). */
function mentora_report_step(string $folder): string
{
    return MENTORA_PAGE_STEPS[$folder === 'intern' ? 'intern' : 'employee']['reporting.php'][0];
}

/** Why this workspace page is still locked, or null when it's open. */
function mentora_page_locked(array $progress, string $folder, string $page): ?string
{
    $rule = MENTORA_PAGE_STEPS[$folder][$page] ?? null;

    return $rule ? mentora_progress_blocked($progress, $rule[0], $rule[1]) : null;
}

/** Print the progress card (the timeline). Steps link to the page each one is about. */
function mentora_render_hiring_progress(array $progress, string $title): void
{
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $current = $progress['current'];
    $summary = $current
        ? 'Step ' . $current['number'] . ' of ' . $progress['total'] . ': ' . $current['label']
        : 'All steps complete';
    $applied = $progress['appliedAt'] ? 'Applied ' . date('d M Y', strtotime($progress['appliedAt'])) . ' · ' : '';
    ?>
    <section class="pathway-card hiring-progress" aria-labelledby="hiring-progress-title">
        <div class="hiring-progress-head">
            <div>
                <h2 id="hiring-progress-title"><?= $e($title) ?></h2>
                <p><?= $e($applied . $summary) ?></p>
            </div>
            <span class="badge<?= $current ? ' info' : '' ?>"><?= $progress['percent'] ?>% complete</span>
        </div>
        <ol class="timeline" aria-label="<?= $e($title) ?>">
            <?php foreach ($progress['steps'] as $index => $step):
                $state = $step['state'];
                $stateText = ['done' => 'Complete', 'current' => 'In progress', 'upcoming' => 'Upcoming'][$state];
            ?>
                <li class="timeline-step is-<?= $state ?><?= $state === 'done' ? '' : ' pending' ?>">
                    <?php // Only steps the applicant has reached (done or current) open their page; upcoming ones are plain text. ?>
                    <?php if ($state === 'upcoming'): ?>
                        <span class="timeline-link is-locked" title="Opens when you reach this step">
                    <?php else: ?>
                        <a class="timeline-link" href="<?= $e($step['href']) ?>"<?= $state === 'current' ? ' aria-current="step"' : '' ?>>
                    <?php endif; ?>
                        <span class="timeline-dot" aria-hidden="true"><?= $state === 'done' ? '✓' : $index + 1 ?></span>
                        <strong><?= $e($step['label']) ?></strong>
                        <small><span class="sr-only"><?= $e($stateText) ?>: </span><?= $e($step['detail']) ?></small>
                    <?= $state === 'upcoming' ? '</span>' : '</a>' ?>
                </li>
            <?php endforeach; ?>
        </ol>
    </section>
    <?php
}

/**
 * "Your department & agent" card on the applicant overview pages. Shows their department (or the one HR accepted
 * them for, marked "joining"), how many people are in it, and their agents with a Message button: the agent picked
 * for them, or else their department's agents (mentora_person_agents() in includes/workflow.php).
 * $folder: 'intern' or 'employee'. $lockedPages: from includes/applicant_layout.php, to link the detail page only once it opens.
 */
function mentora_render_connection_card(PDO $pdo, int $userId, string $folder, array $lockedPages): void
{
    $person = $userId > 0 ? mentora_person($pdo, $userId) : null;
    if ($person === null) {
        return; // guest preview: nothing to connect yet
    }
    $departmentId = (int) ($person['department_id'] ?? 0) ?: ((int) ($person['planned_department_id'] ?? 0) ?: null);
    $department = null;
    $size = 0;
    if ($departmentId !== null) {
        $query = $pdo->prepare("SELECT d.name,
                (SELECT COUNT(*) FROM users u WHERE u.department_id = d.id AND u.status = 'active' AND u.role <> 'admin') AS size
            FROM departments d WHERE d.id = ?");
        $query->execute([$departmentId]);
        $department = $query->fetch() ?: null;
        $size = (int) ($department['size'] ?? 0);
    }
    $joining = $department !== null && empty($person['department_id']);
    $agents = mentora_person_agents($pdo, $person);
    $isIntern = $folder === 'intern';
    $detailPage = $isIntern ? 'team-agent.php' : 'department.php';
    $e = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <section class="pathway-card connection-card">
        <h3>Your <?= $isIntern ? 'team' : 'department' ?> &amp; agent</h3>
        <div class="notice-row">
            <span><?= $isIntern ? 'Team' : 'Department' ?></span>
            <strong><?php if ($department === null): ?>Not assigned yet<?php else: ?><?= $e($department['name']) ?><?= $joining ? ' (joining)' : '' ?><?php endif; ?></strong>
        </div>
        <?php if ($department !== null): ?>
        <div class="notice-row">
            <span>People there now</span><strong><?= $size ?></strong>
        </div>
        <?php endif; ?>
        <?php foreach ($agents as $agent): $name = trim($agent['first_name'] . ' ' . $agent['last_name']); ?>
        <div class="notice-row">
            <span><?= (int) $agent['id'] === (int) ($person['agent_id'] ?? 0) ? 'Your agent' : $e(($agent['department_name'] ?? 'Department') . ' agent') ?><br><small><?= $e($name) ?></small></span>
            <a class="admin-btn" href="../../account/messages.php?to=<?= (int) $agent['id'] ?>">Message <?= $e($agent['first_name']) ?></a>
        </div>
        <?php endforeach; ?>
        <?php if (!$agents): ?>
        <div class="notice-row"><span>Agent</span><strong>No agent yet</strong></div>
        <?php endif; ?>
        <p class="panel-subtitle"><?= match (true) {
            $department === null => $isIntern
                ? ($agents ? 'Your team is set after your evaluation.' : 'Your team and agent are set after your evaluation.') . ' You’ll get a notification.'
                : 'HR picks your department when they accept you. You’ll get a notification.',
            $joining => 'HR accepted you for this department. You join it at the Department step.',
            default => $agents ? 'Your agent reviews your end-of-day reports and helps with your work.' : 'HR will let you know who your agent is.',
        } ?></p>
        <?php if (!isset($lockedPages[$detailPage]) && $department !== null && !$joining): ?>
        <a class="admin-btn" href="<?= $detailPage ?>">See your <?= $isIntern ? 'team' : 'department' ?></a>
        <?php endif; ?>
    </section>
    <?php
}
