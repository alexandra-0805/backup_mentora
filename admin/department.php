<?php
// Departments (HR): add, rename / describe, set required skills, delete (people in it become unassigned),
// and see who's in each and which skills the team is lacking (used by the AI screening, ai/skills.php).
declare(strict_types=1);
require_once __DIR__ . '/../includes/screening.php';
require_once __DIR__ . '/../includes/archive.php';

if (mentora_is_post()) {
    mentora_post_user(['admin'], 'admin/department.php');
    $action = (string) ($_POST['action'] ?? 'add');
    $name = mb_substr(trim((string) ($_POST['name'] ?? '')), 0, 120);
    $description = mb_substr(trim((string) ($_POST['description'] ?? '')), 0, 255);
    $requiredSkills = implode(', ', mentora_parse_skill_list((string) ($_POST['required_skills'] ?? '')));
    $id = (int) ($_POST['id'] ?? 0);
    // Team size limits (empty: the defaults, includes/department_health.php): a minimum for everyone, and a maximum
    // for VA employees and one for interns (the team's maximum is the two together).
    $limit = static fn(string $key): ?int => trim((string) ($_POST[$key] ?? '')) === '' ? null : (int) $_POST[$key];
    [$minPeople, $maxEmployees, $maxInterns] = [$limit('min_people'), $limit('max_employees'), $limit('max_interns')];
    $outside = static fn(?int $value, int $low): bool => $value !== null && ($value < $low || $value > 999);
    $limitsError = match (true) {
        $outside($minPeople, 0) || $outside($maxEmployees, 0) || $outside($maxInterns, 0)
            => 'Team size limits are whole numbers from 0 to 999.',
        ($maxEmployees ?? MENTORA_TEAM_MAX_EMPLOYEES) + ($maxInterns ?? MENTORA_TEAM_MAX_INTERNS) === 0
            => 'A department needs room for at least one VA employee or intern.',
        ($maxEmployees ?? MENTORA_TEAM_MAX_EMPLOYEES) + ($maxInterns ?? MENTORA_TEAM_MAX_INTERNS) < ($minPeople ?? MENTORA_TEAM_MIN)
            => 'The minimum team size can’t be more than the maximum VA employees and interns together.',
        default => null,
    };
    // The department's one agent (empty: none). Picking an agent who leads another department moves them here.
    $agentId = (int) ($_POST['agent_id'] ?? 0) ?: null;
    $agents = array_column($pdo->query("SELECT id, CONCAT(first_name, ' ', last_name) AS name, department_id FROM users WHERE role = 'agent' AND status <> 'disabled'")->fetchAll(), null, 'id');
    $setAgent = static function (PDO $pdo, int $departmentId, string $department) use ($agentId, $agents): string {
        $other = mentora_department_agent($pdo, $departmentId, (int) $agentId); // an agent there besides the one picked
        $alreadyHere = $agentId !== null && (int) $agents[$agentId]['department_id'] === $departmentId;
        if ($other === null && ($agentId === null || $alreadyHere)) {
            return ''; // nothing changes
        }
        $pdo->prepare("UPDATE users SET department_id = NULL WHERE role = 'agent' AND department_id = ? AND id <> ?")->execute([$departmentId, (int) $agentId]);
        if ($agentId === null) {
            return ' It has no agent now.';
        }
        if ($alreadyHere) {
            return ' ' . $agents[$agentId]['name'] . ' is its only agent now.';
        }
        $left = (int) $agents[$agentId]['department_id'];
        $pdo->prepare("UPDATE users SET department_id = ? WHERE id = ? AND role = 'agent'")->execute([$departmentId, $agentId]);
        mentora_notify($pdo, $agentId, 'You now lead ' . $department, 'Its interns and employees are your team.', 'agent/intern_directory.php?scope=mine');
        $leftName = $left ? (string) $pdo->query('SELECT name FROM departments WHERE id = ' . $left)->fetchColumn() : '';

        return ' ' . $agents[$agentId]['name'] . ' is its agent now.' . ($leftName !== '' ? ' ' . $leftName . ' has no agent until you pick one.' : '');
    };
    $taken = static function (PDO $pdo, string $name, int $exceptId): bool {
        $query = $pdo->prepare('SELECT COUNT(*) FROM departments WHERE name = ? AND id <> ?');
        $query->execute([$name, $exceptId]);
        return (int) $query->fetchColumn() > 0;
    };
    // Where to go next: back to the list, or the form again (after "Save & add another" or an error).
    $formAgain = $action === 'update' ? 'admin/department.php?edit=' . $id : 'admin/department.php?add=1';
    $next = 'admin/department.php';
    if (in_array($action, ['add', 'update'], true) && $name === '') {
        mentora_flash('Please enter a department name.', 'error');
        $next = $formAgain;
    } elseif (in_array($action, ['add', 'update'], true) && $taken($pdo, $name, $action === 'update' ? $id : 0)) {
        mentora_flash('A department called “' . $name . '” already exists.', 'error');
        $next = $formAgain;
    } elseif (in_array($action, ['add', 'update'], true) && $agentId !== null && !isset($agents[$agentId])) {
        mentora_flash('Please choose an agent from the list.', 'error');
        $next = $formAgain;
    } elseif (in_array($action, ['add', 'update'], true) && $limitsError !== null) {
        mentora_flash($limitsError, 'error');
        $next = $formAgain;
    } elseif ($action === 'add') {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO departments (name, description, required_skills, min_people, max_employees, max_interns) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$name, $description, $requiredSkills, $minPeople, $maxEmployees, $maxInterns]);
        $agentNote = $setAgent($pdo, (int) $pdo->lastInsertId(), $name);
        $pdo->commit();
        $another = ($_POST['then'] ?? '') === 'another';
        mentora_flash('“' . $name . '” was added.' . $agentNote . ($another ? ' Add the next one.' : ''));
        $next = $another ? 'admin/department.php?add=1' : 'admin/department.php';
    } elseif ($action === 'update') {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE departments SET name = ?, description = ?, required_skills = ?, min_people = ?, max_employees = ?, max_interns = ? WHERE id = ?')
            ->execute([$name, $description, $requiredSkills, $minPeople, $maxEmployees, $maxInterns, $id]);
        $agentNote = $setAgent($pdo, $id, $name);
        $pdo->commit();
        mentora_flash('“' . $name . '” was updated.' . $agentNote);
    } elseif ($action === 'delete' && ($department = mentora_archive_fetch($pdo, 'departments', $id))) {
        $pdo->beginTransaction();
        // Archive (admin/archive.php) first, with who and what was in it, so a restore puts them back in it.
        $links = [];
        foreach (['users', 'applications', 'clients', 'ai_reviews'] as $table) {
            array_push($links, ...mentora_archive_links($pdo, $table, $table === 'applications' ? 'planned_department_id' : 'department_id', $id));
        }
        $people = count(array_merge([], ...array_column(array_filter($links, static fn($l) => $l['table'] === 'users'), 'ids')));
        mentora_archive_row($pdo, 'department', 'departments', $department, [
            'category' => 'admin',
            'title' => (string) $department['name'],
            'details' => trim(($department['description'] ?? '') . ' · ' . $people . ' ' . ($people === 1 ? 'person' : 'people') . ' in it', ' ·'),
            'links' => $links,
        ]);
        $pdo->prepare('UPDATE users SET department_id = NULL WHERE department_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM departments WHERE id = ?')->execute([$id]);
        $pdo->commit();
        mentora_flash('Department deleted and saved in the Archive. Its people are now unassigned.');
    }
    mentora_redirect($next);
}

$pageTitle = 'Departments';
$activePage = 'department.php';
require __DIR__ . '/../includes/admin_layout.php';

$departments = $pdo->query("SELECT d.id,
        d.name,
        d.description,
        d.required_skills,
        d.min_people,
        d.max_employees,
        d.max_interns,
        COUNT(u.id) AS people,
        SUM(u.role = 'agent') AS agents,
        SUM(u.role = 'applicant' AND u.pathway = 'internship') AS interns,
        SUM(u.role = 'applicant' AND u.pathway = 'employee_va') AS employees,
        -- Its agents: they see everyone in the department on their pages (mentora_agent_team_sql()).
        GROUP_CONCAT(CASE WHEN u.role = 'agent' THEN CONCAT(u.first_name, ' ', u.last_name) END ORDER BY u.first_name SEPARATOR ', ') AS agent_names,
        -- Its one agent, picked in the dialog (includes an agent who hasn't signed in yet).
        (SELECT MIN(ag.id) FROM users ag WHERE ag.role = 'agent' AND ag.status <> 'disabled' AND ag.department_id = d.id) AS agent_id,
        -- Accepted by HR for this department, joining at their Department step (applications.planned_department_id).
        (SELECT COUNT(*) FROM applications pa JOIN users pu ON pu.id = pa.user_id AND pu.status = 'active' AND pu.department_id IS NULL
         WHERE pa.planned_department_id = d.id) AS joining
    FROM departments d
    LEFT JOIN users u ON u.department_id = d.id AND u.status = 'active'
    GROUP BY d.id
    ORDER BY d.name")
    ->fetchAll();
$unassigned = $pdo->query("SELECT u.id, u.first_name, u.last_name, u.role, u.pathway, pd.name AS joining
    FROM users u
    LEFT JOIN applications a ON a.id = (SELECT MAX(id) FROM applications WHERE user_id = u.id)
    LEFT JOIN departments pd ON pd.id = a.planned_department_id
    WHERE u.department_id IS NULL AND u.status = 'active' AND u.role <> 'admin'
    ORDER BY u.first_name")
    ->fetchAll();
// Reopen the form after "Save & add another" (?add=1) or after an error (?add=1 / ?edit=ID).
$reopen = isset($_GET['add']) ? 'add' : ((int) ($_GET['edit'] ?? 0) > 0 ? 'edit-' . (int) $_GET['edit'] : '');
$skillMap = mentora_department_skill_map($pdo);
$openTasks = mentora_department_open_tasks($pdo); // includes/department_health.php (loaded by admin_layout.php)
$agentOptions = $pdo->query("SELECT u.id, u.first_name, u.last_name, d.name AS department_name
    FROM users u LEFT JOIN departments d ON d.id = u.department_id
    WHERE u.role = 'agent' AND u.status <> 'disabled' ORDER BY u.first_name, u.last_name")->fetchAll();
$lackingCount = count(array_filter($skillMap, static fn($d) => $d['lacking']));
?>
<div class="admin-heading">
    <div>
        <h1>Departments</h1>
        <p>Organize your workforce, assign people to teams, and keep staffing balanced.</p>
    </div>
    <div class="admin-actions">
        <button class="admin-btn primary"
            type="button"
            data-bs-toggle="dialog"
            data-bs-target="#department-dialog"
            data-dept-open="add">+ Add department</button>
        <a class="admin-btn" href="agent_list.php">Agent list</a>
        <a class="admin-btn" href="clients.php">Clients</a>
    </div>
</div>
<?= mentora_flash_html() ?>
<div class="metric-grid">
    <div class="metric-card">
        <small>Departments</small><strong><?= count($departments) ?></strong><span>Active workspace teams</span>
    </div>
    <div class="metric-card">
        <small>Total people</small><strong><?= array_sum(array_column($departments, 'people')) ?></strong><span>Employees, interns and agents</span>
    </div>
    <div class="metric-card">
        <small>Teams lacking skills</small><strong><?= $lackingCount ?></strong><span>Of <?= count($departments) ?> departments · see Screening</span>
    </div>
    <div class="metric-card">
        <small>Unassigned people</small><strong><?= count($unassigned) ?></strong><span><?= $unassigned ? 'Assign them below' : 'Every person has a team' ?></span>
    </div>
</div>
<section class="admin-panel data-panel">
    <table class="admin-table">
        <thead>
            <tr>
                <th>Department</th>
                <th>Description</th>
                <th>People assigned</th>
                <th>Agent</th>
                <th>VA skills</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
    <?php foreach ($departments as $department): $skills = $skillMap[(int) $department['id']] ?? ['required' => [], 'lacking' => [], 'people' => 0, 'employees' => 0, 'interns' => 0];
        $health = mentora_department_health($skills, $openTasks[(int) $department['id']] ?? 0); ?>
        <tr id="dept-<?= (int) $department['id'] ?>"><td><?= mentora_h($department['name']) ?></td><td><?= mentora_h($department['description']) ?></td>
            <td><?= (int) $department['people'] ?><br><small><?= (int) $department['employees'] ?> employees · <?= (int) $department['interns'] ?> interns · <?= (int) $department['agents'] ?> agents<?= (int) $department['joining']
                ? ' · ' . (int) $department['joining'] . ' joining'
                : '' ?></small>
                <br><span class="badge <?= $health['staffing_badge'] ?>" title="VA employees and interns, limit <?= $health['limits'] ?>"><?= $health['staffing_label'] ?></span>
                <small>limit <?= $health['limits'] ?></small>
            </td>
            <td><?= $department['agent_names'] !== null
                ? mentora_h($department['agent_names']) . ((int) $department['agents'] > 1 ? '<br><small class="badge warn">One agent per department: pick one in Edit</small>' : '')
                : '<small class="panel-subtitle">No agent yet · pick one in Edit</small>' ?></td>
            <td><span class="badge <?= $health['badge'] ?>" title="<?= mentora_h($health['reason']) ?>"><?= $health['label'] ?></span><br><?= $skills['required']
                ? mentora_skill_chips($skills['lacking'], $skills['lacking'], 'No gaps') . '<br><small>' . count($skills['required']) . ' required skills</small>'
                : '<small class="panel-subtitle">Add required skills to find gaps</small>' ?></td>
            <td class="row-actions">
                <button class="admin-btn"
                    type="button"
                    data-bs-toggle="dialog"
                    data-bs-target="#department-dialog"
                    data-dept-open="edit-<?= (int) $department['id'] ?>"
                    data-dept-id="<?= (int) $department['id'] ?>"
                    data-dept-name="<?= mentora_h($department['name']) ?>"
                    data-dept-description="<?= mentora_h($department['description']) ?>"
                    data-dept-skills="<?= mentora_h($department['required_skills'] ?? '') ?>"
                    data-dept-min="<?= $department['min_people'] !== null ? (int) $department['min_people'] : '' ?>"
                    data-dept-max-employees="<?= $department['max_employees'] !== null ? (int) $department['max_employees'] : '' ?>"
                    data-dept-max-interns="<?= $department['max_interns'] !== null ? (int) $department['max_interns'] : '' ?>"
                    data-dept-agent="<?= (int) $department['agent_id'] ?: '' ?>">Edit</button>
                <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $department['id'] ?>"><button class="admin-btn" type="submit" data-confirm-title="Delete <?= mentora_h($department['name']) ?>?" data-confirm="<?= (int) $department['people'] ?> people will become unassigned. You can assign them to another department." data-confirm-tone="danger" data-confirm-action="Delete">Delete</button>
                </form>
            </td></tr>
    <?php endforeach; ?>
</tbody></table>
<div class="table-note">
    <button class="admin-btn" type="button" data-bs-toggle="dialog" data-bs-target="#department-dialog" data-dept-open="add">+ Add another department</button>
</div>
</section>
<?php mentora_render_skill_gaps($skillMap, 'Department skill gaps', $openTasks); ?>
<section class="admin-panel" style="margin-top:16px"><h2>Unassigned people</h2><p class="panel-subtitle">Open someone to choose their department.</p>
    <?php if (!$unassigned): ?><p class="panel-subtitle">Everyone has a department.</p><?php endif; ?>
    <?php foreach (array_slice($unassigned, 0, 8) as $person): ?>
        <div class="list-row">
            <span><?= mentora_h($person['first_name'] . ' ' . $person['last_name']) ?><br><small><?= $person['role'] === 'agent' ? 'Agent · add a department to connect their team' : mentora_pathway_label($person['pathway']) . ($person['joining'] !== null ? ' · joining ' . mentora_h($person['joining']) : '') ?></small></span><a class="admin-btn" href="user_edit.php?id=<?= (int) $person['id'] ?>">Assign</a>
        </div>
    <?php endforeach; ?>
</section>

<dialog class="dialog dialog-slide-down department-dialog" id="department-dialog" aria-labelledby="department-dialog-title">
    <form method="post">
        <?= mentora_csrf_field() ?>
        <input type="hidden" name="action" value="add" data-dept-field="action">
        <input type="hidden" name="id" value="" data-dept-field="id">
        <div class="dialog-header">
            <h1 class="dialog-title" id="department-dialog-title">Add a department</h1>
            <button type="button" class="btn-close" data-bs-dismiss="dialog" aria-label="Close"></button>
        </div>
        <div class="dialog-body">
            <div class="field">
                <label for="dept-name">Department name *</label><input id="dept-name" name="name" required maxlength="120" data-dept-field="name">
            </div>
            <div class="field">
                <label for="dept-description">Description</label><textarea id="dept-description" name="description" rows="3" maxlength="255" placeholder="What this department does for clients" data-dept-field="description"></textarea>
            </div>
            <div class="field">
                <label for="dept-skills">Required skills</label><textarea id="dept-skills" name="required_skills" rows="3" maxlength="2000" placeholder="Separate with commas" data-dept-field="required_skills"></textarea>
                <small>Separate with commas. Screening finds which of these the team is lacking and notifies you and the department when an applicant has them.</small>
            </div>
            <div class="field">
                <span class="field-label" id="dept-limits-label">Team size (VA employees and interns)</span>
                <div class="dept-limits" role="group" aria-labelledby="dept-limits-label">
                    <label for="dept-min">Minimum people <input id="dept-min" name="min_people" type="number" min="0" max="999" step="1" inputmode="numeric" placeholder="<?= MENTORA_TEAM_MIN ?>" data-dept-field="min_people"></label>
                    <label for="dept-max-employees">Maximum VA employees <input id="dept-max-employees" name="max_employees" type="number" min="0" max="999" step="1" inputmode="numeric" placeholder="<?= MENTORA_TEAM_MAX_EMPLOYEES ?>" data-dept-field="max_employees"></label>
                    <label for="dept-max-interns">Maximum interns <input id="dept-max-interns" name="max_interns" type="number" min="0" max="999" step="1" inputmode="numeric" placeholder="<?= MENTORA_TEAM_MAX_INTERNS ?>" data-dept-field="max_interns"></label>
                </div>
                <small>Below the minimum it’s “Too low” (the department needs to grow); more VA employees or interns than their maximum is “Overloaded”, and no more of them can join. You and the department’s agent are notified when it changes. Leave empty for the defaults: at least <?= MENTORA_TEAM_MIN ?> people, at most <?= MENTORA_TEAM_MAX_EMPLOYEES ?> VA employees and <?= MENTORA_TEAM_MAX_INTERNS ?> interns (<?= MENTORA_TEAM_MAX_EMPLOYEES + MENTORA_TEAM_MAX_INTERNS ?> in all).</small>
            </div>
            <div class="field">
                <label for="dept-agent">Department agent</label><select id="dept-agent" name="agent_id" data-dept-field="agent_id">
                    <option value="">No agent yet</option>
                    <?php foreach ($agentOptions as $agent): ?>
                    <option value="<?= (int) $agent['id'] ?>"><?= mentora_h($agent['first_name'] . ' ' . $agent['last_name'] . ($agent['department_name'] !== null ? ' · leads ' . $agent['department_name'] : '')) ?></option>
                    <?php endforeach; ?></select>
                <small>Each department has one agent. They see its interns and employees as their team and can add people to it. Picking an agent who leads another department moves them here.</small>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn-solid theme-secondary" data-bs-dismiss="dialog">Cancel</button>
            <button type="submit" class="btn-solid theme-secondary" name="then" value="another" data-dept-another>Save &amp; add another</button>
            <button type="submit" class="btn-solid theme-primary" data-dept-save>Add department</button>
        </div>
    </form>
</dialog>
<script>
    // One form for adding and editing: the button that opens the dialog fills it in.
    (() => {
        const dialog = document.getElementById('department-dialog');
        const field = (name) => dialog.querySelector('[data-dept-field="' + name + '"]');
        const title = dialog.querySelector('#department-dialog-title');
        const save = dialog.querySelector('[data-dept-save]');
        const another = dialog.querySelector('[data-dept-another]');
        const openers = document.querySelectorAll('[data-dept-open]');
        openers.forEach((button) => button.addEventListener('click', () => {
            const editing = button.dataset.deptId !== undefined;
            field('action').value = editing ? 'update' : 'add';
            field('id').value = editing ? button.dataset.deptId : '';
            field('name').value = editing ? button.dataset.deptName : '';
            field('description').value = editing ? button.dataset.deptDescription : '';
            field('required_skills').value = editing ? button.dataset.deptSkills : '';
            field('min_people').value = editing ? button.dataset.deptMin : '';
            field('max_employees').value = editing ? button.dataset.deptMaxEmployees : '';
            field('max_interns').value = editing ? button.dataset.deptMaxInterns : '';
            field('agent_id').value = editing ? button.dataset.deptAgent : '';
            title.textContent = editing ? 'Edit ' + button.dataset.deptName : 'Add a department';
            save.textContent = editing ? 'Save changes' : 'Add department';
            another.hidden = editing;
            setTimeout(() => field('name').focus(), 80);
        }));
        // After "Save & add another" (or an error), open the form again.
        const reopen = <?= json_encode($reopen) ?>;
        if (reopen) {
            const opener = document.querySelector('[data-dept-open="' + reopen + '"]');
            if (opener) {
                window.addEventListener('load', () => opener.click());
            }
        }
    })();
</script>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
