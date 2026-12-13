<?php

/**
 * One account (HR admins), opened from the people lists and Users & access.
 *   user_edit.php?id=12          view the person's records and edit name, email, role, pathway,
 *                                department, supervising agent and access (active / turned off)
 * New staff accounts are created in Staff accounts (admin/staff_accounts.php); applicants sign up themselves.
 * "Send a new link" here re-sends the one-time username/password link to an account that hasn't used it yet.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/db.php'; // $pdo (workflow.php loads it too; listed here so the editor sees it)
require_once __DIR__ . '/../includes/workflow.php';
require_once __DIR__ . '/../includes/hiring_progress.php';
require_once __DIR__ . '/../includes/account_invites.php';
require_once __DIR__ . '/../includes/invite_panel.php';
require_once __DIR__ . '/../includes/training_certificate.php';
require_once __DIR__ . '/../includes/archive.php';
require_once __DIR__ . '/../includes/department_health.php'; // full departments

$roles = ['applicant' => 'Intern / employee', 'agent' => 'Agent', 'admin' => 'HR administrator'];
$pathways = ['internship' => 'Internship', 'employee_va' => 'Employee VA'];

/** Send a fresh invite link to $user and keep the result for the panel. */
$sendInvite = static function (PDO $pdo, array $user, array $admin, bool $resent): void {
    $link = mentora_create_invite($pdo, (int) $user['id'], (int) $admin['id']);
    $fullName = trim($user['first_name'] . ' ' . $user['last_name']);
    $mail = mentora_mail_enabled()
        ? mentora_send_invite_email($user['email'], $fullName, $user['first_name'], $user['pathway'], $link, $admin['name'], $admin['email'], $user['role'])
        : ['ok' => false, 'error' => '', 'not_configured' => true];
    $_SESSION['user_invite'] = [
        'user_id' => (int) $user['id'], 'name' => $user['first_name'], 'full_name' => $fullName, 'email' => $user['email'], 'pathway' => $user['pathway'],
        'role' => $user['role'], 'link' => $link, 'resent' => $resent, 'emailed' => $mail['ok'],
        'mail_error' => $mail['error'], 'mail_not_configured' => !empty($mail['not_configured']),
    ];
};

if (mentora_is_post()) {
    $id = (int) ($_POST['id'] ?? 0);
    $back = $id > 0 ? 'admin/user_edit.php?id=' . $id : 'admin/user&access_management.php';
    $admin = mentora_post_user(['admin'], $back);
    $action = (string) ($_POST['action'] ?? '');

    $first = mb_substr(trim((string) ($_POST['first_name'] ?? '')), 0, 80);
    $last = mb_substr(trim((string) ($_POST['last_name'] ?? '')), 0, 80);
    $suffix = mentora_post_string('name_suffix'); // optional: Jr., Sr., II...
    $lastNameError = mentora_last_name_error($last, $suffix);
    $savedLast = mentora_last_name_with_suffix($last, $suffix); // "Dela Cruz Jr."
    $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
    $role = (string) ($_POST['role'] ?? 'applicant');
    $pathway = (string) ($_POST['pathway'] ?? 'employee_va');
    $departmentId = (int) ($_POST['department_id'] ?? 0) ?: null;
    $agentId = (int) ($_POST['agent_id'] ?? 0) ?: null;
    $validDepartment = $departmentId === null || in_array($departmentId, array_map('intval', array_column(mentora_departments($pdo), 'id')), true);
    $validAgent = $agentId === null || in_array($agentId, array_map('intval', array_column(mentora_active_agents($pdo), 'id')), true);
    // One account per email (Gmail lookalikes such as dots or "+tags" count as the same email).
    $emailTaken = static fn(PDO $pdo, string $email, int $exceptId): bool => mentora_find_account_by_email($pdo, $email, $exceptId) !== null;
    // Same name and email rules as creating an account (staff_accounts.php, sign-up).
    $formError = $action !== 'save' ? null
        : (($first === '' || $last === '' ? 'First and last name are required.' : null)
            ?? mentora_name_error($first, 'first name')
            ?? $lastNameError
            ?? mentora_email_error($email)
            ?? match (true) {
                $emailTaken($pdo, $email, $id) => 'Another account already uses that email.',
                !isset($roles[$role]) || !isset($pathways[$pathway]) => 'Please choose a role and pathway.',
                !$validDepartment || !$validAgent => 'Please choose a department and agent from the list.',
                // One agent per department.
                $role === 'agent' && $departmentId !== null && ($leader = mentora_department_agent($pdo, $departmentId, $id)) !== null
                    => $leader['name'] . ' is already that department’s agent. Each department has one agent: change it in Departments.',
                default => null,
            });
    if ($formError !== null) {
        mentora_flash($formError, 'error');
        mentora_redirect($back);
    }
    if ($role !== 'applicant' || $pathway !== 'internship') {
        $agentId = null; // only interns have a supervising agent
    }

    $user = $id > 0 ? mentora_person($pdo, $id) : null;
    if (!$user) {
        mentora_flash('That account couldn’t be found.', 'error');
        mentora_redirect('admin/user&access_management.php');
    }
    $isSelf = (int) $user['id'] === (int) $admin['id'];

    if ($action === 'save') {
        if ($isSelf && $role !== 'admin') {
            mentora_flash('You can’t remove your own HR admin role.', 'error');
            mentora_redirect($back);
        }
        // Steps go in order: a department (team) only after the steps before it.
        if ($role === 'applicant' && $departmentId !== null
            && (empty($user['department_id']) || $user['role'] !== 'applicant' || $user['pathway'] !== $pathway)) {
            $blocked = mentora_step_blocked($pdo, $id, $pathway, $pathway === 'internship' ? 'Team assignment' : 'Department');
            if ($blocked !== null) {
                mentora_flash('The department can’t be assigned yet. ' . $blocked, 'error');
                mentora_redirect($back);
            }
        }
        // A department full for their kind (its maximum of interns, or of VA employees, for the pathway being saved)
        // takes no new one. Only checked when the department changes, so other edits still save for someone already in
        // one. Agents don't count.
        if ($role === 'applicant' && $departmentId !== null && $departmentId !== (int) $user['department_id']
            && ($full = mentora_department_full_error($pdo, $departmentId, $id, $pathway)) !== null) {
            mentora_flash($full, 'error');
            mentora_redirect($back);
        }
        $pdo->prepare('UPDATE users SET first_name = ?, last_name = ?, email = ?, role = ?, pathway = ?, department_id = ?, agent_id = ? WHERE id = ?')
            ->execute([$first, $savedLast, $email, $role, $pathway, $departmentId, $agentId, $id]);
        // Name changed: the e-certificate (if Mentora made one) is rebuilt with the new name.
        $certificateRenamed = ($first !== $user['first_name'] || $savedLast !== $user['last_name'])
            && mentora_refresh_certificate_name($pdo, $id);
        if ($role === 'applicant' && $user['status'] === 'active' && ((int) $user['department_id'] !== (int) $departmentId || (int) $user['agent_id'] !== (int) $agentId)) {
            $folder = mentora_pathway_folder($pathway);
            mentora_notify(
                $pdo,
                $id,
                $folder === 'intern' ? 'Your team assignment was updated' : 'Your department was updated',
                'Open your workspace to see the details.',
                'applicant/' . $folder . ($folder === 'intern' ? '/team-agent.php' : '/department.php')
            );
        }
        if ($agentId !== null && $agentId !== (int) $user['agent_id']) {
            mentora_notify(
                $pdo,
                $agentId,
                'New intern assigned: ' . $first . ' ' . $savedLast,
                'You are now their supervising agent.',
                'agent/edit_intern.php?id=' . $id
            );
        }
        mentora_flash('Changes saved.' . ($certificateRenamed ? ' Their certificate now shows the new name.' : ''));
    } elseif ($action === 'disable' || $action === 'enable') {
        if ($isSelf) {
            mentora_flash('You can’t turn off your own account.', 'error');
        } elseif ($action === 'disable' && $user['status'] === 'active') {
            $fullName = trim($user['first_name'] . ' ' . $user['last_name']);
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE users SET status = 'disabled' WHERE id = ?")->execute([$id]);
            // Archive (admin/archive.php): restoring it turns the account back on, like Turn on here.
            mentora_archive_status($pdo, 'account', 'users', $id, ['status' => 'disabled'], ['status' => 'active'], [
                'owner_id' => $id,
                'category' => $user['role'],
                'title' => $fullName,
                'details' => $roles[$user['role']] . ' account · ' . $user['email'],
                'reason' => 'turned_off',
                'snapshot' => array_filter([
                    'Name' => $fullName, 'Email' => $user['email'], 'User ID' => $user['user_code'] ?? '', 'Role' => $roles[$user['role']],
                    'Pathway' => $user['role'] === 'applicant' ? $pathways[$user['pathway']] : '',
                ]),
            ]);
            $pdo->commit();
            mentora_flash($fullName . ' can no longer sign in. The account is listed in the Archive.');
        } elseif ($action === 'enable' && $user['status'] === 'disabled') {
            $pdo->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$id]);
            mentora_archive_mark_restored($pdo, 'account', $id);
            mentora_flash(trim($user['first_name'] . ' ' . $user['last_name']) . ' can sign in again.');
        }
    } elseif ($action === 'resend' && in_array($user['status'], ['pending', 'approved'], true)) {
        $sendInvite($pdo, $user, $admin, $user['status'] === 'approved');
    } elseif (in_array($action, ['upload_certificate', 'remove_certificate'], true) && $user['role'] === 'applicant') {
        [$ok, $message] = mentora_handle_certificate_post($pdo, $admin, $user, $action);
        mentora_flash($message, $ok ? 'success' : 'error');
        mentora_redirect($back . '#certificate');
    }
    mentora_redirect($back);
}

$user = mentora_person($pdo, (int) ($_GET['id'] ?? 0));
$pageTitle = 'User details';
$activePage = 'user&access_management.php';
require __DIR__ . '/../includes/admin_layout.php';

$invite = $_SESSION['user_invite'] ?? null;
unset($_SESSION['user_invite']);
$statusBadge = [
    'active' => ['', 'Active'],
    'pending' => ['warn', 'Waiting for confirmation'],
    'approved' => ['info', 'Link sent'],
    'rejected' => ['warn', 'Declined'],
    'disabled' => ['warn', 'Turned off']
];
?>
<div class="admin-heading keep-title">
    <div>
        <h1><?= $user ? mentora_h(trim($user['first_name'] . ' ' . $user['last_name'])) : 'User not found' ?></h1>
        <p>Account details, access and workspace records.</p>
    </div>
</div>
<?= mentora_flash_html() ?>
<?php if ($invite) { mentora_render_invite_panel($invite, $adminName); } ?>
<?php if (!$user): ?>
    <section class="admin-panel"><p>That account doesn’t exist anymore.</p></section>
<?php else:
    [$badgeClass, $badgeText] = $statusBadge[$user['status']] ?? ['info', ucfirst((string) $user['status'])];
    $isSelf = (int) $user['id'] === (int) ($_SESSION['user']['id'] ?? 0);
?>
    <div class="admin-grid">
        <section class="admin-panel">
            <h2>Account <span class="badge <?= $badgeClass ?>"><?= $badgeText ?></span>
            </h2>
            <p class="panel-subtitle"><?= mentora_h($user['user_code'] . ($user['username'] ? ' · @' . $user['username'] : '') . ' · created ' . date('d M Y', strtotime($user['created_at']))) ?></p>
            <form method="post" class="form-grid" data-role-form>
                <?= mentora_csrf_field() ?><input type="hidden"
                    name="id"
                    value="<?= (int) $user['id'] ?>"><input type="hidden" name="action" value="save">
                <div class="field">
                    <label for="first_name">First name *</label><input id="first_name" name="first_name" required maxlength="80" value="<?= mentora_h($user['first_name']) ?>"></div>
                <div class="field">
                    <?php [$lastNameOnly, $nameSuffix] = mentora_split_name_suffix((string) $user['last_name']); ?>
                    <label for="last_name">Last name *</label><input id="last_name" name="last_name" required maxlength="80" value="<?= mentora_h($lastNameOnly) ?>"></div>
                <div class="field">
                    <label for="name_suffix">Suffix (optional)</label><?= mentora_name_suffix_select($nameSuffix) ?></div>
                <div class="field full">
                    <label for="email">Email *</label><input id="email"
                        name="email"
                        type="email"
                        required
                        maxlength="190"
                        value="<?= mentora_h($user['email']) ?>"></div>
                <div class="field">
                    <label for="role">Role *</label><select id="role" name="role"<?= $isSelf ? ' disabled' : '' ?>><?php foreach ($roles as $key => $label): ?>
                        <option value="<?= $key ?>"<?= $user['role'] === $key ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?></select><?php if ($isSelf): ?><input type="hidden" name="role" value="admin"><small>You can’t change your own role.</small><?php endif; ?>
                </div>
                <div class="field" data-for-role="applicant">
                    <label for="pathway">Pathway *</label><select id="pathway" name="pathway"><?php foreach ($pathways as $key => $label): ?>
                        <option value="<?= $key ?>"<?= $user['pathway'] === $key ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?></select>
                </div>
                <div class="field">
                    <label for="department_id">Department</label><select id="department_id" name="department_id">
                        <option value="">Not assigned</option>
                        <?php // For an intern or employee, departments full for their kind (interns or VA employees) are marked
                        // (not the one they already count in). They stay selectable, since the role can be changed here too;
                        // saving them into one is refused. Agents and HR don't count toward team size, so nothing is marked for them. ?>
                        <?php $isMember = $user['role'] === 'applicant'; ?>
                        <?= mentora_department_options($isMember ? mentora_departments_with_room($pdo, (string) $user['pathway']) : mentora_departments($pdo),
                            (int) $user['department_id'] ?: null, $isMember ? mentora_counted_department($pdo, (int) $user['id']) : null, false) ?></select>
                    <?php if ($isMember): ?><small>A department marked full has its maximum of <?= $user['pathway'] === 'internship' ? 'interns' : 'VA employees' ?> and takes no new one. Raise its limit in Departments first.</small><?php endif; ?>
                </div>
                <div class="field" data-for-role="intern">
                    <label for="agent_id">Supervising agent</label><select id="agent_id" name="agent_id">
                        <option value="">Not assigned</option>
                        <?php foreach (mentora_active_agents($pdo) as $agent): ?>
                        <option value="<?= (int) $agent['id'] ?>"<?= (int) $user['agent_id'] === (int) $agent['id'] ? ' selected' : '' ?>><?= mentora_h($agent['first_name'] . ' ' . $agent['last_name']) ?></option>
                        <?php endforeach; ?></select>
                </div>
                <div class="field full form-actions">
                    <button class="admin-btn primary"
                        type="submit"
                        data-confirm-title="Save these changes?"
                        data-confirm="The account details will be updated.">Save changes</button>
                </div>
            </form>
        </section>
            <section class="admin-panel">
                <h2>Access</h2>
                <?php if (in_array($user['status'], ['pending', 'approved'], true)): ?>
                    <p class="panel-subtitle"><?= $user['status'] === 'pending'
                        ? 'Waiting for an HR decision.'
                        : 'They haven’t created their username and password yet.' ?></p>
                    <?php if ($user['role'] === 'applicant' && $user['status'] === 'pending'): ?><a class="admin-btn primary" href="applications.php?view=pending">Review in Applications</a><?php else: ?>
                    <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="id" value="<?= (int) $user['id'] ?>"><button class="admin-btn primary" type="submit" name="action" value="resend" data-confirm-title="Send a new link?" data-confirm="A new link replaces the old one, which stops working.">Send a new link</button>
                    </form>
                    <?php endif; ?>
                <?php elseif ($user['status'] === 'active'): ?>
                    <p class="panel-subtitle">Can sign in<?= $user['username'] ? ' as @' . mentora_h($user['username']) . ' or' : ' with' ?> their email.</p>
                    <?php if (!$isSelf): ?>
                    <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="id" value="<?= (int) $user['id'] ?>"><button class="admin-btn danger" type="submit" name="action" value="disable" data-confirm-title="Turn off this account?" data-confirm="<?= mentora_h($user['first_name']) ?> will be signed out and can’t sign in until you turn it back on. Their records are kept." data-confirm-tone="danger" data-confirm-action="Turn off">Turn off access</button>
                    </form>
                    <?php endif; ?>
                <?php elseif ($user['status'] === 'disabled'): ?>
                    <p class="panel-subtitle">Turned off: they can’t sign in. Their records are kept.</p>
                    <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="id" value="<?= (int) $user['id'] ?>"><button class="admin-btn primary" type="submit" name="action" value="enable" data-confirm-title="Turn this account back on?" data-confirm="<?= mentora_h($user['first_name']) ?> will be able to sign in again.">Turn access back on</button>
                    </form>
                <?php else: ?>
                    <p class="panel-subtitle">The application was declined. Reopen it in Applications.</p>
                    <a class="admin-btn" href="applications.php?view=rejected">Open Applications</a>
                <?php endif; ?>
                <?php if ($user['status'] === 'active' && !$isSelf): ?>
                <p><a class="admin-btn" href="../account/messages.php?to=<?= (int) $user['id'] ?>">Message <?= mentora_h($user['first_name']) ?></a>
                </p>
                <?php endif; ?>
                <?php if ($user['role'] === 'applicant'):
                    $records = $pdo->prepare("SELECT
                        (SELECT COALESCE(SUM(hours), 0) FROM work_reports WHERE user_id = ? AND status = 'approved') AS hours,
                        (SELECT hours_logged FROM training_records WHERE user_id = ?) AS internship_hours,
                        (SELECT COUNT(*) FROM work_reports WHERE user_id = ? AND status = 'submitted') AS waiting,
                        (SELECT COUNT(*) FROM training_progress WHERE user_id = ?) AS modules,
                        (SELECT score FROM evaluations WHERE user_id = ? AND status = 'published' ORDER BY published_at DESC LIMIT 1) AS score,
                        (SELECT COUNT(*) FROM attendance WHERE user_id = ? AND work_date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) AND time_in IS NOT NULL) AS days");
                    $records->execute(array_fill(0, 6, $user['id']));
                    $r = $records->fetch(); ?>
                    <h2 style="margin-top:18px">Workspace records</h2>
                    <div class="notice-row">
                        <span>Application</span><strong><?= $user['applied_at']
                            ? 'Submitted ' . date('d M Y', strtotime($user['applied_at']))
                            : 'Not submitted' ?></strong>
                    </div>
                    <?php // Connected by department (mentora_person_agents()): their own agent, or else their department's.
                    $plannedName = null;
                    if (empty($user['department_name']) && !empty($user['planned_department_id'])) {
                        $planned = $pdo->prepare('SELECT name FROM departments WHERE id = ?');
                        $planned->execute([(int) $user['planned_department_id']]);
                        $plannedName = $planned->fetchColumn() ?: null;
                    }
                    $personAgents = mentora_person_agents($pdo, $user); ?>
                    <div class="notice-row">
                        <span>Department</span><strong><?= mentora_h($user['department_name'] ?? ($plannedName !== null ? $plannedName . ' (joining)' : 'Not assigned')) ?></strong>
                    </div>
                    <div class="notice-row">
                        <span>Agent</span><strong><?= $personAgents
                            ? implode(', ', array_map(static fn(array $a): string => '<a class="person-link" href="user_edit.php?id=' . (int) $a['id'] . '">' . mentora_h($a['first_name'] . ' ' . $a['last_name']) . '</a>', $personAgents))
                            : 'No agent yet' ?></strong>
                    </div>
                    <?php if ($user['school']): ?>
                    <div class="notice-row">
                        <span>School</span><strong><?= mentora_h($user['school']) ?></strong>
                    </div>
                    <?php endif; ?>
                    <div class="notice-row">
                        <span>Training modules</span><strong><?= (int) $r['modules'] ?> / <?= count(mentora_training_modules($user['pathway'])) ?></strong>
                    </div>
                    <?php if ($user['pathway'] === 'internship'): ?>
                    <div class="notice-row">
                        <span>Internship hours (tracked)</span><strong><?= mentora_hours($r['internship_hours'] ?? 0) ?> / <?= mentora_required_hours($user) ?></strong>
                    </div>
                    <div class="notice-row"><span>Approved report hours</span><strong><?= mentora_hours($r['hours']) ?></strong></div>
                    <?php else: ?>
                    <div class="notice-row"><span>Approved hours</span><strong><?= mentora_hours($r['hours']) ?></strong></div>
                    <?php endif; ?>
                    <div class="notice-row"><span>Reports waiting</span><strong><?= (int) $r['waiting'] ?></strong></div>
                    <div class="notice-row">
                        <span>Latest evaluation</span><strong><?= $r['score'] !== null ? mentora_hours($r['score']) . ' / 5' : '—' ?></strong>
                    </div>
                    <div class="notice-row"><span>Days present (30 days)</span><strong><?= (int) $r['days'] ?></strong></div>
                    <?php if ($user['pathway'] === 'internship'): ?>
                    <p><a class="admin-btn" href="../agent/edit_intern.php?id=<?= (int) $user['id'] ?>">Open training record</a>
                    </p>
                    <?php endif; ?>
                <?php elseif ($user['role'] === 'agent'):
                    // Their team: the people they supervise plus everyone in (or joining) their department.
                    $team = mentora_workspace_people($pdo, 'all', (int) $user['id']); ?>
                    <h2 style="margin-top:18px">Team (<?= count($team) ?>)</h2>
                    <p class="panel-subtitle"><?= $user['department_id']
                        ? 'Everyone in ' . mentora_h($user['department_name']) . ', plus anyone picked for them by hand.'
                        : 'No department yet: only people picked for them by hand. Choose a department above to connect their team.' ?></p>
                    <?php if (!$team): ?><p class="panel-subtitle">No one on their team yet.</p><?php endif; ?>
                    <?php foreach ($team as $member): ?>
                        <div class="notice-row">
                            <span><a class="person-link" href="user_edit.php?id=<?= (int) $member['id'] ?>"><?= mentora_h($member['name']) ?></a><br><small><?= mentora_h(mentora_pathway_label($member['pathway']) . ' · ' . ($member['team'] ?? 'Not assigned')) ?></small></span>
                            <strong><?= (int) $member['completed'] ?>/<?= (int) $member['total'] ?> modules</strong>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
    </div>
    <?php if ($user['role'] === 'applicant' && $user['status'] === 'active') { mentora_render_certificate_panel($pdo, $user, 'user_edit.php?id=' . (int) $user['id'], '../'); } ?>
    <script>
        // Pathway only matters for interns/employees, and the agent only for interns.
        (() => {
            const form = document.querySelector('[data-role-form]');
            const role = form.querySelector('#role');
            const pathway = form.querySelector('#pathway');
            const sync = () => {
                const isApplicant = role.value === 'applicant';
                form.querySelector('[data-for-role="applicant"]').hidden = !isApplicant;
                form.querySelector('[data-for-role="intern"]').hidden = !(isApplicant && pathway.value === 'internship');
            };
            role.addEventListener('change', sync);
            pathway.addEventListener('change', sync);
            sync();
        })();
    </script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
