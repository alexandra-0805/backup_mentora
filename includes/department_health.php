<?php
/*
 * Department health: does each department have the people and the VA skills its work needs? Worked out
 * automatically from the team (ai/skills.php, mentora_department_skill_map()) and shown on Departments, Screening,
 * Department candidates and the agent dashboard.
 *
 * Team size (VA employees + interns; the agent isn't counted), against limits HR sets per department. VA employees
 * and interns each have their own maximum (default MENTORA_TEAM_MAX_EMPLOYEES and MENTORA_TEAM_MAX_INTERNS); the
 * team's maximum is the two together (10 + 10 = 20). The minimum counts everyone:
 *   Too low      fewer people than its minimum (default MENTORA_TEAM_MIN): the department needs to grow
 *   Enough       within its limits
 *   Overloaded   more VA employees or more interns than their maximum: place new people elsewhere, or raise the limit
 * Someone joining is checked against the maximum for their own kind: a department full of interns still takes employees.
 *
 * VA skills:
 *   covered      every required skill is covered by at least MENTORA_SKILL_TARGET people in the team
 *   lacking      some aren't
 *   not set      the department has no required skills yet (HR adds them in Departments)
 *
 * Status: Good (enough people, skills covered), Warning (too low, overloaded or lacking skills), or Not set.
 *
 * A person counts in one department only: the one they're in, or else the one HR accepted them for.
 * When a department's status, team size level or lacking skills change, HR and that department's agent are
 * notified ("Good: …" / "Warning: …"). Each agent hears only about their own department. The check runs when HR
 * or an agent opens a page (admin_layout.php, agent_layout.php); the first check of a department only remembers it.
 */

declare(strict_types=1);

require_once __DIR__ . '/workflow.php';
require_once __DIR__ . '/../ai/bootstrap.php';

/** Default team size limits, for departments HR hasn't set their own for. */
const MENTORA_TEAM_MIN = 2;
const MENTORA_TEAM_MAX_EMPLOYEES = 10;
const MENTORA_TEAM_MAX_INTERNS = 10;

/** status => [label, badge class] */
const MENTORA_HEALTH_STATUSES = [
    'good' => ['Good', ''],
    'warning' => ['Warning', 'warn'],
    'unset' => ['Not set', 'info'],
];

/** team size level => [label, badge class] */
const MENTORA_STAFFING_LEVELS = [
    'low' => ['Too low', 'warn'],
    'enough' => ['Enough', ''],
    'over' => ['Overloaded', 'warn'],
];

/** Saved statuses start with this; anything else (an older format) is only remembered, not notified about. */
const MENTORA_HEALTH_FORMAT = 'v2';

/** Client tasks not done yet, per department: [department id => n]. */
function mentora_department_open_tasks(PDO $pdo): array
{
    return array_map('intval', $pdo->query(
        "SELECT c.department_id, COUNT(*) FROM client_tasks t JOIN clients c ON c.id = t.client_id
         WHERE t.status <> 'done' AND c.department_id IS NOT NULL GROUP BY c.department_id"
    )->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * [min people, max people, max VA employees, max interns] for a department (an entry of mentora_department_skill_map(),
 * or a departments row). Max people is the two maximums together.
 */
function mentora_department_limits(array $department): array
{
    $set = static fn(string $key, int $default): int => isset($department[$key]) && $department[$key] !== null ? (int) $department[$key] : $default;
    $maxEmployees = $set('max_employees', MENTORA_TEAM_MAX_EMPLOYEES);
    $maxInterns = $set('max_interns', MENTORA_TEAM_MAX_INTERNS);

    return [$set('min_people', MENTORA_TEAM_MIN), $maxEmployees + $maxInterns, $maxEmployees, $maxInterns];
}

/** "employees" or "interns": which maximum a person of this pathway counts against (also the skill map's count key). */
function mentora_team_kind(string $pathway): string
{
    return $pathway === 'internship' ? 'interns' : 'employees';
}

/** Is the department at its maximum for this kind ("employees" / "interns")? $department: a skill map entry. */
function mentora_department_kind_full(array $department, string $kind): bool
{
    [, , $maxEmployees, $maxInterns] = mentora_department_limits($department);

    return (int) ($department[$kind] ?? 0) >= ($kind === 'interns' ? $maxInterns : $maxEmployees);
}

/** "2–20 (10 employees, 10 interns)", plus " · interns full" / " · employees full" / " · full" when it's at a maximum. */
function mentora_department_limits_text(array $department): string
{
    [$min, $max, $maxEmployees, $maxInterns] = mentora_department_limits($department);
    $employeesFull = mentora_department_kind_full($department, 'employees');
    $internsFull = mentora_department_kind_full($department, 'interns');
    $full = match (true) {
        $employeesFull && $internsFull => ' · full',
        $employeesFull => ' · employees full',
        $internsFull => ' · interns full',
        default => '',
    };

    return $min . '–' . $max . ' (' . $maxEmployees . ' employee' . ($maxEmployees === 1 ? '' : 's') . ', '
        . $maxInterns . ' intern' . ($maxInterns === 1 ? '' : 's') . ')' . $full;
}

/**
 * The health of one department (an entry of mentora_department_skill_map()):
 * ['status' => good|warning|unset, 'label', 'badge', 'staffing' => low|enough|over, 'staffing_label', 'staffing_badge',
 *  'skills' => covered|lacking|unset, 'limits' => '2–20 (10 employees, 10 interns)' (with ' · interns full' and so on
 *  at a maximum), 'full' => bool (no employee and no intern can join), 'reason', 'team' => '2 VA employees · 1 intern'].
 */
function mentora_department_health(array $department, int $openTasks = 0): array
{
    $plural = static fn(int $n, string $word): string => $n . ' ' . $word . ($n === 1 ? '' : 's');
    $people = (int) $department['people'];
    [$min, , $maxEmployees, $maxInterns] = mentora_department_limits($department);
    $employees = (int) $department['employees'];
    $interns = (int) $department['interns'];
    $team = $plural($employees, 'VA employee') . ' · ' . $plural($interns, 'intern');
    $tasks = $openTasks > 0 ? ' for its ' . $plural($openTasks, 'open client task') : '';
    $limitsText = mentora_department_limits_text($department);

    // Over the maximum for VA employees, for interns, or both.
    $over = array_filter([
        $employees > $maxEmployees ? $plural($employees, 'VA employee') . ' (limit ' . $maxEmployees . ')' : null,
        $interns > $maxInterns ? $plural($interns, 'intern') . ' (limit ' . $maxInterns . ')' : null,
    ]);
    $staffing = $people < $min ? 'low' : ($over ? 'over' : 'enough');
    $skills = !$department['required'] ? 'unset' : ($department['lacking'] ? 'lacking' : 'covered');

    $reasons = [];
    if ($people === 0) {
        $reasons[] = 'No VA employee or intern yet' . $tasks . ' (it needs at least ' . $min . ').';
    } elseif ($staffing === 'low') {
        $reasons[] = 'Too few people' . $tasks . ': ' . $people . ' of at least ' . $min . '.';
    } elseif ($staffing === 'over') {
        $reasons[] = 'Overloaded: ' . implode(' and ', $over) . '. Place new people in another department, or raise the limit.';
    }
    if ($skills === 'unset') {
        $reasons[] = 'No required skills yet, so its skills can’t be checked. HR adds them in Departments.';
    } elseif ($skills === 'lacking') {
        $lacking = implode(', ', $department['lacking']) . ' (fewer than ' . MENTORA_SKILL_TARGET . ' in the team have each).';
        $reasons[] = match (true) {
            $people === 0 => 'It needs: ' . implode(', ', $department['lacking']) . '.',
            $staffing === 'enough' => 'Enough people (' . $people . ', limit ' . $limitsText . '), but it needs more with: ' . $lacking,
            default => 'Needs more people with: ' . $lacking,
        };
    }
    if (!$reasons) {
        $reasons[] = 'Enough people (' . $people . ', limit ' . $limitsText . ') and every required skill is covered by at least '
            . MENTORA_SKILL_TARGET . ' of them.';
    }

    $status = $staffing !== 'enough' || $skills === 'lacking' ? 'warning' : ($skills === 'covered' ? 'good' : 'unset');
    [$label, $badge] = MENTORA_HEALTH_STATUSES[$status];
    [$staffingLabel, $staffingBadge] = MENTORA_STAFFING_LEVELS[$staffing];

    return [
        'status' => $status, 'label' => $label, 'badge' => $badge,
        'staffing' => $staffing, 'staffing_label' => $staffingLabel, 'staffing_badge' => $staffingBadge,
        'skills' => $skills, 'limits' => $limitsText,
        'full' => mentora_department_kind_full($department, 'employees') && mentora_department_kind_full($department, 'interns'),
        'reason' => implode(' ', $reasons), 'team' => $team,
    ];
}

/* ---------- Full departments: Screening can't add people to them ----------
 * A department is full for VA employees when it has its maximum of them, and full for interns likewise: one more
 * would overload it. Accepting an Employee VA, assigning their department, placing an intern (admin/screening.php,
 * agent/candidates.php) and adding someone to a team (agent/intern_directory.php, mentora_add_to_team()) are refused
 * when it's full for their kind. Someone already counted there (accepted for it and now being assigned or added to
 * it) doesn't add to the team. */

/** The department a person counts in (ai/skills.php): the one they're in, or else the one HR accepted them for. */
function mentora_counted_department(PDO $pdo, int $userId): ?int
{
    $query = $pdo->prepare(
        "SELECT COALESCE(u.department_id, CASE WHEN a.status = 'approved' THEN a.planned_department_id END)
         FROM users u LEFT JOIN applications a ON a.id = (SELECT MAX(id) FROM applications WHERE user_id = u.id)
         WHERE u.id = ? AND u.role = 'applicant' AND u.status = 'active'"
    );
    $query->execute([$userId]);
    $departmentId = $query->fetchColumn();

    return $departmentId ? (int) $departmentId : null;
}

/**
 * Why $userId can't join $departmentId because it's full for their kind (VA employees or interns), or null when they can.
 * $pathway: the pathway they'll have (User details can change it in the same save); null = their current one.
 */
function mentora_department_full_error(PDO $pdo, int $departmentId, int $userId, ?string $pathway = null): ?string
{
    $department = mentora_department_skill_map($pdo, true)[$departmentId] ?? null;
    if ($department === null || mentora_counted_department($pdo, $userId) === $departmentId) {
        return null;
    }
    if ($pathway === null) {
        $query = $pdo->prepare('SELECT pathway FROM users WHERE id = ?');
        $query->execute([$userId]);
        $pathway = (string) $query->fetchColumn();
    }
    $kind = mentora_team_kind($pathway);
    if (!mentora_department_kind_full($department, $kind)) {
        return null;
    }
    [, , $maxEmployees, $maxInterns] = mentora_department_limits($department);
    [$max, $word, $one] = $kind === 'interns' ? [$maxInterns, 'interns', 'intern'] : [$maxEmployees, 'VA employees', 'VA employee'];

    return $department['name'] . ' is full for ' . $word . ' (' . (int) $department[$kind] . ' of ' . $max . '), so no other '
        . $one . ' can join it. Choose another department, or raise its ' . $one . ' limit in Departments.';
}

/**
 * mentora_departments() with each one's room: [['id', 'name', 'people', 'employees', 'interns', 'max', 'max_employees',
 * 'max_interns', 'full_employees', 'full_interns', 'full' => bool, 'full_label' => '10/10 interns' when full,
 * 'partly_full' => 'interns full (10/10)' or ''], ...].
 * $pathway: the kind of person being placed (full = no room for them); null when it's for anyone (full = no room for
 * either kind; partly_full says when only one kind is full).
 */
function mentora_departments_with_room(PDO $pdo, ?string $pathway = null): array
{
    $map = mentora_department_skill_map($pdo);
    $departments = [];
    foreach (mentora_departments($pdo) as $department) {
        $entry = ($map[(int) $department['id']] ?? null) ?? ['employees' => 0, 'interns' => 0, 'people' => 0];
        [, $max, $maxEmployees, $maxInterns] = mentora_department_limits($entry);
        $fullEmployees = mentora_department_kind_full($entry, 'employees');
        $fullInterns = mentora_department_kind_full($entry, 'interns');
        $employeesLabel = (int) $entry['employees'] . '/' . $maxEmployees . ' employees';
        $internsLabel = (int) $entry['interns'] . '/' . $maxInterns . ' interns';
        $partly = '';
        if ($pathway !== null) {
            [$full, $label] = mentora_team_kind($pathway) === 'interns' ? [$fullInterns, $internsLabel] : [$fullEmployees, $employeesLabel];
        } else {
            $full = $fullEmployees && $fullInterns;
            $label = $employeesLabel . ', ' . $internsLabel;
            $partly = $full ? '' : match (true) {
                $fullEmployees => 'employees full (' . (int) $entry['employees'] . '/' . $maxEmployees . ')',
                $fullInterns => 'interns full (' . (int) $entry['interns'] . '/' . $maxInterns . ')',
                default => '',
            };
        }
        $departments[] = $department + [
            'people' => (int) $entry['people'], 'employees' => (int) $entry['employees'], 'interns' => (int) $entry['interns'],
            'max' => $max, 'max_employees' => $maxEmployees, 'max_interns' => $maxInterns,
            'full_employees' => $fullEmployees, 'full_interns' => $fullInterns,
            'full' => $full, 'full_label' => $full ? $label : '', 'partly_full' => $partly,
        ];
    }

    return $departments;
}

/**
 * The <option>s of a department picker ($departments from mentora_departments_with_room()): full departments are shown
 * but can't be picked, unless $countedId (the department the person already counts in). $selectedId is preselected
 * only when it can be picked. $disableFull false: full ones are only marked, for pickers not tied to one person (the
 * server still checks); a department full for only one kind is marked with it too.
 */
function mentora_department_options(array $departments, ?int $selectedId, ?int $countedId = null, bool $disableFull = true): string
{
    $html = '';
    foreach ($departments as $department) {
        $id = (int) $department['id'];
        $full = !empty($department['full']) && $id !== $countedId;
        $blocked = $full && $disableFull;
        $partly = $id !== $countedId ? (string) ($department['partly_full'] ?? '') : '';
        $mark = $full ? ' · full (' . $department['full_label'] . ')' : ($partly !== '' ? ' · ' . $partly : '');
        $html .= '<option value="' . $id . '"' . ($blocked ? ' disabled' : ($id === $selectedId ? ' selected' : '')) . '>'
            . mentora_h($department['name'] . $mark)
            . '</option>';
    }

    return $html;
}

/** The status as saved in departments.health_status: "v2|warning|low|SEO, Git". */
function mentora_department_health_signature(array $department, array $health): string
{
    return mb_substr(implode('|', [MENTORA_HEALTH_FORMAT, $health['status'], $health['staffing'], implode(', ', $department['lacking'])]), 0, 600);
}

/**
 * Compare every department with its saved status, and notify HR and its agent about the ones that changed.
 * Runs once per request unless $again (tests that change the team and check again).
 */
function mentora_department_health_check(PDO $pdo, bool $again = false): void
{
    static $checked = false;
    if ($checked && !$again) {
        return;
    }
    $checked = true;

    try {
        $map = mentora_department_skill_map($pdo, true);
        $tasks = mentora_department_open_tasks($pdo);
        $saved = $pdo->query('SELECT id, health_status FROM departments')->fetchAll(PDO::FETCH_KEY_PAIR);
        $claim = $pdo->prepare('UPDATE departments SET health_status = ? WHERE id = ? AND health_status <=> ?');
        foreach ($map as $id => $department) {
            $health = mentora_department_health($department, $tasks[$id] ?? 0);
            $now = mentora_department_health_signature($department, $health);
            $before = $saved[$id] ?? null;
            if ($before === $now) {
                continue;
            }
            // Claim the change first, so two pages opened at the same moment don't both notify.
            $claim->execute([$now, $id, $before]);
            if ($claim->rowCount() === 1 && $before !== null && str_starts_with($before, MENTORA_HEALTH_FORMAT . '|')) {
                mentora_notify_department_health($pdo, $department, $health, $before);
            }
        }
    } catch (PDOException $error) {
        // Never stop a page over this; it's tried again on the next one.
        error_log('Mentora department health check: ' . $error->getMessage());
    }
}

/** "Good: …" or "Warning: …" to HR (all departments) and the department's agent (their own only). */
function mentora_notify_department_health(PDO $pdo, array $department, array $health, string $before): void
{
    [, $statusBefore, $staffingBefore, $lackingBefore] = array_pad(explode('|', $before, 4), 4, '');
    $lackedBefore = array_filter(array_map('trim', explode(',', $lackingBefore)));
    $name = $department['name'];
    $staffingChanged = $staffingBefore !== $health['staffing'];

    $title = match (true) {
        $health['status'] === 'good' => 'Good: ' . $name . ' has enough people and the VA skills it needs',
        $health['status'] === 'unset' && $staffingChanged => 'Good: ' . $name . ' has enough people (limit ' . $health['limits'] . ')',
        $health['status'] === 'unset' => null, // required skills were cleared: nothing to report
        $staffingChanged && $health['staffing'] === 'low' => 'Warning: ' . $name . ' has too few people',
        $staffingChanged && $health['staffing'] === 'over' => 'Warning: ' . $name . ' is overloaded',
        $staffingChanged && $health['skills'] === 'lacking' => 'Warning: ' . $name . ' has enough people, but still needs VA skills',
        // Same team size problem; only the skills changed.
        $health['skills'] === 'covered' => 'Warning: ' . $name . ' has its VA skills covered, but '
            . ($health['staffing'] === 'low' ? 'too few people' : 'is overloaded'),
        $health['skills'] === 'unset' => null,
        $statusBefore !== 'warning' || !$lackedBefore => 'Warning: ' . $name . ' needs VA skills',
        count($department['lacking']) < count($lackedBefore) => 'Warning: ' . $name . ' still needs VA skills',
        default => 'Warning: ' . $name . ' needs more VA skills',
    };
    if ($title === null) {
        return;
    }
    $body = $health['reason'] . ' Team: ' . $health['team'] . ' (limit ' . $health['limits'] . ').'
        . ($health['skills'] === 'lacking' && $health['staffing'] !== 'over' ? ' Screening marks applicants who have these skills as Suitable.' : '');

    mentora_notify_roles($pdo, ['admin'], $title, $body, 'admin/department.php#dept-' . (int) $department['id']);
    foreach (mentora_department_agents($pdo, (int) $department['id']) as $agentId) {
        mentora_notify($pdo, $agentId, $title, $body, 'agent/candidates.php#department-health');
    }
}
