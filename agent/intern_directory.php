<?php
// Directory (agents and HR): active interns with their team, agent and training; ?scope=employees: active employee
// VAs; ?scope=mine: your team, the interns and employees you supervise or who are in your department
// (mentora_agent_team_sql() in includes/workflow.php); HR admins get every team there instead.
// Assigned team also has "Add to team": agents add interns / employees ready for their team step to their own
// department, HR to any department (mentora_add_to_team()). A full department takes no one new.
declare(strict_types=1);
require_once __DIR__ . '/../config/db.php'; // $pdo (workflow.php loads it too; listed here so the editor sees it)
require_once __DIR__ . '/../includes/workflow.php';

if (mentora_is_post() && ($_POST['action'] ?? '') === 'add_to_team') {
    $me = mentora_post_user(['agent', 'admin'], 'agent/intern_directory.php?scope=mine');
    [$saved, $message] = mentora_add_to_team($pdo, $me, (int) ($_POST['user_id'] ?? 0), (int) ($_POST['department_id'] ?? 0));
    mentora_flash($message, $saved ? 'success' : 'error');
    mentora_redirect('agent/intern_directory.php?scope=mine');
}
// Remove from team (agents, Assigned team tab): mentora_remove_from_team().
if (mentora_is_post() && ($_POST['action'] ?? '') === 'remove_from_team') {
    $me = mentora_post_user(['agent'], 'agent/intern_directory.php?scope=mine');
    [$saved, $message] = mentora_remove_from_team($pdo, $me, (int) ($_POST['user_id'] ?? 0));
    mentora_flash($message, $saved ? 'success' : 'error');
    mentora_redirect('agent/intern_directory.php?scope=mine');
}

$pageTitle = 'Directory';
$activePage = 'intern_directory.php';
require __DIR__ . '/../includes/agent_layout.php';

$meId = (int) ($_SESSION['user']['id'] ?? 0);
$isAdmin = ($_SESSION['user']['role'] ?? '') === 'admin';
// Tabs: All interns (default), All employees (?scope=employees), Assigned team (?scope=mine).
$scope = in_array($_GET['scope'] ?? '', ['employees', 'mine'], true) ? (string) $_GET['scope'] : 'interns';
$mine = $scope === 'mine';
$employees = $scope === 'employees';
$interns = match ($scope) {
    // HR admins see every team: everyone with a supervising agent, a department, or a department they're joining.
    'mine' => $isAdmin
        ? array_values(array_filter(mentora_workspace_people($pdo, 'all'), static fn($p) => $p['agent_id'] || $p['department_id'] || $p['planned_department_id']))
        : mentora_workspace_people($pdo, 'all', $meId),
    'employees' => mentora_workspace_people($pdo, 'employee_va'),
    default => mentora_workspace_people($pdo),
};
$count = static fn(string $status): int => count(array_filter($interns, static fn($i) => $i['training_status'] === $status));
// Add to team (Assigned team tab): the agent's own department, or every department for HR.
$myDepartmentId = $isAdmin ? null : mentora_agent_department($pdo, $meId);
$teamCandidates = $mine && ($isAdmin || $myDepartmentId !== null) ? mentora_team_candidates($pdo, $myDepartmentId) : [];
// A department full for interns takes no new intern, and full for VA employees no new employee
// (includes/department_health.php, loaded by agent_layout.php), except people HR already accepted for it: they count there already.
$rooms = $teamCandidates ? array_column(mentora_departments_with_room($pdo), null, 'id') : [];
$myRoom = $myDepartmentId !== null ? ($rooms[$myDepartmentId] ?? null) : null;
$myFullFor = static fn(string $pathway): bool => !empty($myRoom['full_' . mentora_team_kind($pathway)]);
$myDepartmentFull = $myFullFor('internship') || $myFullFor('employee_va');
$canJoinMine = static fn(array $c): bool => !$myFullFor($c['pathway']) || (int) $c['planned_department_id'] === (int) $myDepartmentId;
?>
<div class="admin-heading">
    <div>
        <h1>Directory</h1>
        <p>Manage your interns, follow their progress, and support every next step.</p>
    </div>
    <div class="admin-actions">
        <a class="admin-btn primary" href="../auth/signup.php?pathway=internship">+ Add intern</a>
        <a class="admin-btn" href="export.php?type=interns"><?= mentora_icon('download') ?>Export list</a>
        <a class="admin-btn" href="export.php?type=social"><?= mentora_icon('download') ?>Export social profiles</a>
        <a class="admin-btn" href="intern_hours.php">Internship hours</a>
    </div>
</div>
<?= mentora_flash_html() ?>
<div class="application-tabs"><a href="intern_directory.php"<?= $scope === 'interns' ? ' aria-current="page"' : '' ?>>All interns</a><a href="intern_directory.php?scope=employees"<?= $employees ? ' aria-current="page"' : '' ?>>All employees</a><a href="intern_directory.php?scope=mine"<?= $mine ? ' aria-current="page"' : '' ?>><?= $isAdmin ? 'All teams' : 'Assigned team' ?></a>
</div>
<div class="metric-grid">
    <div class="metric-card">
        <small><?= $mine ? ($isAdmin ? 'On a team' : 'Assigned team') : ($employees ? 'Total employees' : 'Total interns') ?></small><strong><?= count($interns) ?></strong><span><?= $mine ? ($isAdmin ? 'Interns and employees across every team' : 'Supervised by you or in your department') :($employees ? 'Active employee VAs' : 'Current cohort') ?></span>
    </div>
    <div class="metric-card">
        <small>In training</small><strong><?= $count('in_training') + $count('not_started') ?></strong><span>Across learning tracks</span>
    </div>
    <div class="metric-card">
        <small>Completed</small><strong><?= $count('completed') ?></strong><span>Ready for next pathway</span>
    </div>
    <div class="metric-card">
        <small>On hold</small><strong><?= $count('on_hold') ?></strong><span>Follow-up needed</span>
    </div>
</div>
<?php if ($mine): ?>
<section class="admin-panel" style="margin-bottom:16px">
    <h2>Add to team</h2>
    <?php if (!$isAdmin && $myDepartmentId === null): ?>
        <p class="panel-subtitle">HR hasn’t assigned you to a department yet. Once you lead a department, you can add interns and employees to its team here.</p>
    <?php elseif (!$teamCandidates): ?>
        <p class="panel-subtitle">No one is waiting for a team. Interns can be added once their evaluation is published, employees once they finish training.</p>
    <?php else: ?>
        <p class="panel-subtitle"><?= $isAdmin
            ? 'Interns and employees who reached their team step and have no department yet.'
            : 'Add interns and employees who reached their team step to ' . mentora_h($agentDepartment) . '. Interns you add get you as their supervising agent.' ?></p>
        <?php if ($myDepartmentFull):
            $fullKinds = array_filter([
                $myFullFor('internship') ? 'interns (' . (int) $myRoom['interns'] . ' of ' . (int) $myRoom['max_interns'] . ')' : null,
                $myFullFor('employee_va') ? 'VA employees (' . (int) $myRoom['employees'] . ' of ' . (int) $myRoom['max_employees'] . ')' : null,
            ]); ?>
            <p class="notice" id="team-full"><?= mentora_h($agentDepartment) ?> is full for <?= implode(' and ', $fullKinds) ?>, so you can only add those HR already accepted for it. Ask HR to raise its limit in Departments to add others.</p>
        <?php endif; ?>
        <form method="post" class="form-grid">
            <?= mentora_csrf_field() ?><input type="hidden" name="action" value="add_to_team">
            <div class="field">
                <label for="team-person">Person *</label><select id="team-person" name="user_id" required>
                    <option value="">Choose someone</option>
                    <?php foreach (['internship' => 'Interns', 'employee_va' => 'Employees'] as $pathway => $group):
                        $members = array_filter($teamCandidates, static fn($c) => $c['pathway'] === $pathway);
                        if (!$members) { continue; } ?>
                    <optgroup label="<?= $group ?>">
                        <?php foreach ($members as $candidate): ?>
                        <option value="<?= (int) $candidate['id'] ?>"<?= $canJoinMine($candidate) ? '' : ' disabled' ?>><?= mentora_h($candidate['name'] . ' · ' . $candidate['user_code']
                            . ($candidate['planned_department_name'] !== null ? ' · accepted for ' . $candidate['planned_department_name'] : '')
                            . ($canJoinMine($candidate) ? '' : ' · department full for ' . ($candidate['pathway'] === 'internship' ? 'interns' : 'employees'))) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?></select>
            </div>
            <?php if ($isAdmin): ?>
            <div class="field">
                <label for="team-department">Department *</label><select id="team-department" name="department_id" required>
                    <option value="">Choose a department</option>
                    <?php // Full ones are marked; adding someone new to one is refused (HR can still add people accepted for it). ?>
                    <?= mentora_department_options(array_values($rooms), null, null, false) ?></select>
            </div>
            <?php else: ?><input type="hidden" name="department_id" value="<?= (int) $myDepartmentId ?>"><?php endif; ?>
            <div class="field full form-actions">
                <button class="admin-btn primary" type="submit"
                    data-confirm-title="Add to the team?"
                    data-confirm="They’ll be notified and see their team in their workspace."><?= $isAdmin ? 'Add to department' : 'Add to ' . mentora_h($agentDepartment) ?></button>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php endif; ?>
<section class="admin-panel data-panel">
    <div class="table-toolbar" data-table-filter="intern-table">
        <input type="search" data-filter="search" placeholder="Search name, email or ID" aria-label="Search people">
        <select data-filter="status" aria-label="Training status">
            <option value="all">All statuses</option>
            <?php foreach (MENTORA_TRAINING_STATUS as $key => [, $label]): ?>
            <option value="<?= $key ?>"><?= $label ?></option>
            <?php endforeach; ?></select>
        <select data-filter="team" aria-label="Team">
            <option value="all">All teams</option>
            <option value="none">Not assigned</option>
            <?php foreach (mentora_departments($pdo) as $department): ?>
            <option value="<?= mentora_h(mb_strtolower($department['name'])) ?>"><?= mentora_h($department['name']) ?></option>
            <?php endforeach; ?></select>
    </div>
    <table class="admin-table" id="intern-table">
        <thead>
            <tr>
                <th><?= $mine ? 'Person' : ($employees ? 'Employee' : 'Intern') ?></th>
                <th>Team / agent</th>
                <th>Training</th>
                <th>Social profiles</th>
                <th>Status</th>
                <th>Joined</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($interns as $intern): [$badgeClass, $badgeText] = MENTORA_TRAINING_STATUS[$intern['training_status']] ?? ['info', $intern['training_status']]; ?>
            <tr data-status="<?= $intern['training_status'] ?>" data-team="<?= mentora_h(mb_strtolower($intern['department_name'] ?? $intern['planned_department_name'] ?? 'none')) ?>">
                <td><?= mentora_h($intern['name']) ?><?= $intern['pathway'] === 'internship' || $employees ? '' : ' <span class="badge info">Employee</span>' ?><br><small><?= mentora_h($intern['user_code'] . ' · ' . $intern['email']) ?></small></td>
                <td><?= mentora_h($intern['team'] ?? 'Not assigned') ?><br><small><?= mentora_h($intern['agent_name'] ?? 'No agent yet') ?></small>
                </td>
                <td><span class="progress"><i style="width:<?= $intern['percent'] ?>%"></i></span> <?= $intern['completed'] ?>/<?= $intern['total'] ?></td>
                <?php $socialPercent = (int) round((int) $intern['social_added'] / 7 * 100); ?>
                <td>
                    <span class="progress"><i style="width:<?= $socialPercent ?>%"></i></span> <?= (int) $intern['social_added'] ?>/7<br><small><?= $socialPercent ?>% complete</small>
                </td>
                <td><span class="badge <?= $badgeClass ?>"><?= $badgeText ?></span><?= $intern['reports_waiting']
                    ? '<br><small>' . (int) $intern['reports_waiting'] . ' report(s) to review</small>'
                    : '' ?></td>
                <td><?= date('d M Y', strtotime($intern['created_at'])) ?></td>
                <td class="row-actions"><?php if ($intern['pathway'] === 'internship'): // employees are edited by HR ?><a class="admin-btn"
                    href="edit_intern.php?id=<?= (int) $intern['id'] ?>">Edit</a> <?php endif; ?><a class="admin-btn" href="../account/messages.php?to=<?= (int) $intern['id'] ?>">Message</a>
                    <?php if ($mine && !$isAdmin && mentora_can_remove_from_team($intern, $meId, $myDepartmentId)): ?>
                    <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="action" value="remove_from_team"><input type="hidden" name="user_id" value="<?= (int) $intern['id'] ?>"><button class="admin-btn" type="submit"
                        data-confirm-title="Remove <?= mentora_h($intern['name']) ?> from your team?"
                        data-confirm="They’ll leave your department<?= (int) $intern['agent_id'] === $meId ? ' and you’ll no longer supervise them' : '' ?>. HR is told so they can assign a new team. You can add them again later."
                        data-confirm-tone="danger"
                        data-confirm-action="Remove">Remove from team</button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
    <div class="table-note">Showing <span data-filter-count="intern-table"><?= count($interns) ?></span> <?= $mine ? 'person(s)' : ($employees ? 'employee(s)' : 'intern(s)') ?>.<?= $mine && !$interns
        ? ($isAdmin
            ? ' No one is on a team yet. Assign a department or supervising agent in User details or Screening.'
            : ' No one is on your team yet. Your team is the interns you supervise (set in Edit intern) and the interns and employees in your department.')
        : '' ?></div>
</section>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
