<?php

/**
 * Interns waiting for their team (department). Once an intern's evaluation is published they reach the
 * "Team assignment" step and appear on their own in Department candidates (agent/candidates.php?view=interns),
 * where agents review their profile and assign the department they belong to.
 *
 * A department is suggested from the intern's application (skills, course, interests) against each department's
 * required skills (ai/skills.php), lacking skills counting double. It's only a suggestion: the agent picks.
 */

declare(strict_types=1);

require_once __DIR__ . '/workflow.php';
require_once __DIR__ . '/step_rules.php';
// The skill matching (ai/skills.php) is loaded only where a suggestion is made, so the sidebar count stays light.

/** SQL (alias u): an active intern who finished every step before Team assignment and has no department yet. */
function mentora_intern_placement_sql(): string
{
    return "u.role = 'applicant' AND u.status = 'active' AND u.pathway = 'internship' AND u.department_id IS NULL
        AND " . mentora_step_rule_sql('internship', 4, 'u.id');
}

/** How many interns are waiting for a team. */
function mentora_interns_to_place_count(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM users u WHERE ' . mentora_intern_placement_sql())->fetchColumn();
}

/**
 * The interns waiting for a team, oldest evaluation first, each with their profile, evaluation, assessment,
 * hours and 'suggested' (mentora_suggest_intern_department()).
 */
function mentora_interns_to_place(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT u.id, u.user_code, u.first_name, u.last_name, u.email, u.agent_id,
                CONCAT(ag.first_name, ' ', ag.last_name) AS agent_name,
                a.school, a.course, a.skills, a.interest, a.required_hours, a.created_at AS applied_at,
                COALESCE(t.hours_logged, 0) AS hours_logged,
                e.id AS evaluation_id, e.score AS evaluation_score, e.published_at,
                x.score AS assessment_score, x.tier AS assessment_tier
         FROM users u
         LEFT JOIN users ag ON ag.id = u.agent_id
         LEFT JOIN applications a ON a.id = (SELECT MAX(id) FROM applications WHERE user_id = u.id)
         LEFT JOIN training_records t ON t.user_id = u.id
         LEFT JOIN evaluations e ON e.id = (SELECT id FROM evaluations WHERE user_id = u.id AND status = 'published' ORDER BY published_at DESC, id DESC LIMIT 1)
         LEFT JOIN ai_assessments x ON x.id = (SELECT MAX(id) FROM ai_assessments WHERE user_id = u.id)
         WHERE " . mentora_intern_placement_sql() . '
         ORDER BY e.published_at, u.first_name, u.last_name'
    )->fetchAll();
    require_once __DIR__ . '/../ai/bootstrap.php';
    $map = mentora_department_skill_map($pdo);
    foreach ($rows as &$row) {
        $row['name'] = trim($row['first_name'] . ' ' . $row['last_name']);
        $row['skill_list'] = mentora_intern_skills($pdo, $row);
        $row['suggested'] = mentora_suggest_intern_department($row['skill_list'], $map);
    }
    unset($row);

    return $rows;
}

/** An intern's skills: the ones they listed, plus skills named in their course and interests. */
function mentora_intern_skills(PDO $pdo, array $person): array
{
    require_once __DIR__ . '/../ai/bootstrap.php';
    $vocabulary = mentora_skill_vocabulary($pdo);
    $listed = array_map(static fn(string $skill): string => mentora_canonical_skill($skill, $vocabulary), mentora_parse_skill_list($person['skills'] ?? ''));
    $detected = mentora_detect_skills(implode(' ', [$person['skills'] ?? '', $person['course'] ?? '', $person['interest'] ?? '']), $vocabulary);
    $skills = [];
    foreach (array_merge($listed, $detected) as $skill) {
        $skills[mb_strtolower($skill)] ??= $skill;
    }

    return array_values($skills);
}

/**
 * The department whose required skills the intern matches best (a lacking skill counts double), or null when
 * nothing matches: ['id', 'name', 'matched' => [...], 'lacking' => [...]].
 */
function mentora_suggest_intern_department(array $skills, array $map): ?array
{
    $best = null;
    $bestScore = 0;
    foreach ($map as $department) {
        $matched = mentora_skill_intersect($department['required'], $skills);
        $lacking = mentora_skill_intersect($department['lacking'], $skills);
        $score = count($matched) + count($lacking);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = ['id' => $department['id'], 'name' => $department['name'], 'matched' => $matched, 'lacking' => $lacking];
        }
    }

    return $best;
}

/**
 * Tell the agents an intern is ready for a team: the suggested department's agents, or every agent when there's
 * no suggestion (or the department has no agent yet). $exceptId: who triggered it (they already know).
 */
function mentora_notify_intern_ready_for_team(PDO $pdo, int $userId, int $exceptId = 0): void
{
    $person = mentora_person($pdo, $userId);
    if (!$person || $person['pathway'] !== 'internship' || !empty($person['department_id'])) {
        return;
    }
    $name = trim($person['first_name'] . ' ' . $person['last_name']);
    require_once __DIR__ . '/../ai/bootstrap.php';
    $suggested = mentora_suggest_intern_department(mentora_intern_skills($pdo, $person), mentora_department_skill_map($pdo));
    $title = 'Ready for team assignment: ' . $name;
    $body = 'Their evaluation is published. Review their profile and assign their department'
        . ($suggested ? ' (suggested: ' . $suggested['name'] . ').' : '.');
    $link = 'agent/candidates.php?view=interns#i' . $userId;
    $agents = [];
    if ($suggested) {
        $query = $pdo->prepare("SELECT id FROM users WHERE role = 'agent' AND status = 'active' AND department_id = ? AND id <> ?");
        $query->execute([$suggested['id'], $exceptId]);
        $agents = $query->fetchAll(PDO::FETCH_COLUMN);
    }
    if ($agents) {
        foreach ($agents as $agentId) {
            mentora_notify($pdo, (int) $agentId, $title, $body, $link);
        }
    } else {
        mentora_notify_roles($pdo, ['agent'], $title, $body, $link, $exceptId);
    }
    mentora_notify_roles($pdo, ['admin'], $title, $body, 'admin/screening.php?view=interns#i' . $userId, $exceptId); // HR sees them too
}

/**
 * Assign a waiting intern to a department (agents and HR). Notifies the intern and the department's agents.
 * @return array{0: bool, 1: string} [saved, message for the flash]
 */
function mentora_place_intern(PDO $pdo, array $me, int $userId, int $departmentId): array
{
    require_once __DIR__ . '/hiring_progress.php';
    require_once __DIR__ . '/department_health.php'; // full departments
    $departments = array_column(mentora_departments($pdo), 'name', 'id');
    $person = mentora_person($pdo, $userId);
    $isIntern = $person && $person['role'] === 'applicant' && $person['status'] === 'active' && $person['pathway'] === 'internship';
    $error = match (true) {
        !$isIntern => 'That intern couldn’t be found.',
        !isset($departments[$departmentId]) => 'Please choose a department from the list.',
        !empty($person['department_id']) => 'They already have a team. Change it from their profile.',
        ($blocked = mentora_step_blocked($pdo, $userId, 'internship', 'Team assignment')) !== null => 'The team can’t be assigned yet. ' . $blocked,
        // At its maximum team size (includes/department_health.php): one more would overload it.
        ($full = mentora_department_full_error($pdo, $departmentId, $userId)) !== null => $full,
        default => null,
    };
    if ($error !== null) {
        return [false, $error];
    }
    $department = $departments[$departmentId];
    $name = trim($person['first_name'] . ' ' . $person['last_name']);
    try {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE users SET department_id = ? WHERE id = ? AND department_id IS NULL')->execute([$departmentId, $userId]);
        mentora_notify($pdo, $userId, 'You’ve been assigned to ' . $department,
            'Your team is set. See your team and supervising agent in your workspace.', 'applicant/intern/team-agent.php');
        $agents = $pdo->prepare("SELECT id FROM users WHERE role = 'agent' AND status = 'active' AND department_id = ? AND id <> ?");
        $agents->execute([$departmentId, (int) $me['id']]);
        foreach ($agents->fetchAll(PDO::FETCH_COLUMN) as $agentId) {
            mentora_notify($pdo, (int) $agentId, 'New intern in ' . $department . ': ' . $name,
                $me['name'] . ' assigned them to your department.', 'agent/edit_intern.php?id=' . $userId);
        }
        $pdo->commit();

        return [true, $name . ' was assigned to ' . $department . '.'];
    } catch (Throwable $exception) {
        $pdo->rollBack();
        error_log('Mentora intern placement failed: ' . $exception->getMessage());

        return [false, 'The department couldn’t be assigned. Please try again.'];
    }
}

/**
 * One intern waiting for a team: profile summary and the department picker. Posts to the current page.
 * $agentBase: path to the agent pages from the current page ('' on agent pages, '../agent/' on admin pages).
 */
function mentora_render_placement_card(array $row, array $departments, ?int $myDepartmentId, string $agentBase = ''): void
{
    $userId = (int) $row['id'];
    $suggested = $row['suggested'];
    $forMe = $suggested && $myDepartmentId !== null && (int) $suggested['id'] === $myDepartmentId;
    $details = array_filter([
        $row['email'],
        $row['school'] ? $row['school'] . ($row['course'] ? ' · ' . $row['course'] : '') : $row['course'],
        $row['published_at'] ? 'Evaluated ' . date('d M Y', strtotime($row['published_at'])) : null,
        $row['agent_name'] ? 'Agent: ' . $row['agent_name'] : null,
    ]);
    ?>
    <article class="admin-panel screening-card" id="i<?= $userId ?>">
        <header class="screening-head">
            <div>
                <h2><?= mentora_h($row['name']) ?> <small><?= mentora_h($row['user_code']) ?></small></h2>
                <p class="panel-subtitle"><?= mentora_h(implode(' · ', $details)) ?></p>
            </div>
            <?php if ($row['evaluation_score'] !== null): ?>
            <div class="screening-score" aria-label="Evaluation score <?= mentora_hours($row['evaluation_score']) ?> out of 5">
                <strong><?= mentora_hours($row['evaluation_score']) ?></strong><small>/5</small>
                <span class="badge info">Evaluation</span>
            </div>
            <?php endif; ?>
        </header>
        <div class="screening-grid">
            <div>
                <h3>Suggested: <?= mentora_h($suggested['name'] ?? 'No department match') ?></h3>
                <?= mentora_skill_chips($row['skill_list'], $suggested['lacking'] ?? [], 'No skills listed') ?>
                <?php if (!empty($suggested['lacking'])): ?><small class="screening-note">Highlighted: skills <?= mentora_h($suggested['name']) ?> is lacking.</small><?php endif; ?>
                <?php if ($forMe): ?><p><span class="badge">Suggested for your department</span></p><?php endif; ?>
            </div>
            <div>
                <h3>Assessment</h3>
                <p class="panel-subtitle"><?= $row['assessment_score'] !== null
                    ? (int) $row['assessment_score'] . '/100' . ($row['assessment_tier'] ? ' · ' . mentora_h($row['assessment_tier']) : '')
                    : 'No assessment yet' ?></p>
            </div>
            <div>
                <h3>Internship hours</h3>
                <p class="panel-subtitle"><?= mentora_hours($row['hours_logged']) ?> / <?= mentora_required_hours($row) ?> hrs</p>
            </div>
        </div>
        <footer class="screening-actions">
            <a class="admin-btn" href="<?= $agentBase ?>edit_intern.php?id=<?= $userId ?>">Profile</a>
            <?php if ($row['evaluation_id']): ?><a class="admin-btn" href="<?= $agentBase ?>individual_evaluation.php?id=<?= (int) $row['evaluation_id'] ?>">Evaluation</a><?php endif; ?>
            <a class="admin-btn" href="../account/messages.php?to=<?= $userId ?>">Message</a>
            <form method="post" class="screening-accept">
                <?= mentora_csrf_field() ?>
                <input type="hidden" name="action" value="place_intern">
                <input type="hidden" name="user_id" value="<?= $userId ?>">
                <select name="department_id" aria-label="Department for <?= mentora_h($row['name']) ?>" required>
                    <option value="">Assign to department…</option>
                    <?php // Full departments are listed but can't be picked (includes/department_health.php). ?>
                    <?= mentora_department_options($departments, (int) ($suggested['id'] ?? 0)) ?>
                </select>
                <button class="admin-btn primary" type="submit"
                    data-confirm-title="Assign <?= mentora_h($row['name']) ?>?"
                    data-confirm="They join the chosen department as their team, and they and the department’s agents are notified."
                    data-confirm-action="Assign">Assign department</button>
            </form>
        </footer>
    </article>
    <?php
}
