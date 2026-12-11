<?php

/**
 * Mentora Brain (HR): Mentora's own AI model (ai/brain/README.md).
 *   See       what each task has learned, from how many examples, and how often it's right
 *   Train     retrain every task now (POST + CSRF). It's plain PHP, so this also works on the live
 *             site, which has no command line for the Brain shell.
 *   Ask       which department fits an applicant or a piece of text, how likely HR is to approve an
 *             applicant, and the skills and words behind each answer (read-only).
 * The brain only advises; the rules engine and HR decide. Opened from Screening.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/workflow.php';
require_once __DIR__ . '/../ai/bootstrap.php';

const MENTORA_BRAIN_PAGE_MAX_TEXT = 5000;

$source = new MentoraBrainDbSource($pdo);
$ask = null; // the question asked on this request and its answer (or problem)

if (mentora_is_post()) {
    mentora_post_user(['admin'], 'admin/brain.php');
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'train') {
        $lines = [];
        $trained = 0;
        foreach (array_keys(MENTORA_BRAIN_TASKS) as $task) {
            [$model, $problem] = mentora_brain_train($source, $task);
            if ($model) {
                $trained++;
                $lines[] = ucfirst($task) . ': trained on ' . $model->examples . ' examples, right ' . mentora_brain_percent($model->check['accuracy']) . ' of the time.';
            } else {
                $lines[] = ucfirst($task) . ': not trained, ' . $problem;
            }
        }
        mentora_flash(implode(' ', $lines), $trained ? 'success' : 'error');
        mentora_redirect('admin/brain.php');
    }

    if ($action === 'ask') {
        // Asked with POST so applicant text never ends up in web addresses or server logs; nothing is saved.
        $task = (string) ($_POST['task'] ?? '');
        $applicantId = (int) ($_POST['applicant_id'] ?? 0);
        $text = trim((string) ($_POST['text'] ?? ''));
        $ask = ['task' => $task, 'applicant_id' => $applicantId, 'text' => $text, 'problem' => null];
        // The chatbot trains itself in memory when needed, like on the home page.
        $model = isset(MENTORA_BRAIN_TASKS[$task]) ? ($task === 'chat' ? mentora_brain_chat_model() : mentora_brain_model($task)) : null;
        $candidate = null;
        if (!isset(MENTORA_BRAIN_TASKS[$task])) {
            $ask['problem'] = 'Choose what to ask.';
        } elseif (!$model) {
            $ask['problem'] = 'The ' . $task . ' brain isn’t trained yet. Press Train now.';
        } elseif ($task === 'chat') {
            $ask['problem'] = $text === '' || mb_strlen($text) > MENTORA_CHAT_MAX_QUESTION ? 'Type a visitor’s question (up to ' . MENTORA_CHAT_MAX_QUESTION . ' characters).' : null;
            $ask['chat'] = $ask['problem'] === null ? mentora_brain_chat_answer($text) : null;
        } elseif ($applicantId > 0) {
            $role = $pdo->prepare('SELECT role FROM users WHERE id = ?');
            $role->execute([$applicantId]);
            $candidate = $role->fetchColumn() === 'applicant' ? $source->candidate($applicantId) : null;
            $ask['problem'] = $candidate ? null : 'That applicant has no application yet.';
        } elseif ($task === 'screening') {
            $ask['problem'] = 'Screening reads a whole application: choose an applicant.';
        } elseif ($text === '' || mb_strlen($text) > MENTORA_BRAIN_PAGE_MAX_TEXT) {
            $ask['problem'] = 'Choose an applicant, or type skills or resume text (up to ' . MENTORA_BRAIN_PAGE_MAX_TEXT . ' characters).';
        }
        if ($ask['problem'] === null) {
            $features = mentora_brain_input_features($model, $task === 'chat' ? [] : $source->departments(), $candidate ? null : $text, $candidate);
            if (!$model->knownFeatures($features)) {
                $ask['problem'] = 'Nothing in this is familiar to the ' . $task . ' brain yet.';
            } else {
                $guess = $model->predict($features);
                $labels = array_map('strval', array_keys($guess));
                $ask['predictions'] = array_slice($guess, 0, 3, true);
                $ask['winner'] = $labels[0];
                $ask['runner_up'] = $labels[1] ?? null;
                $ask['because'] = $model->explain($features, $labels[0], $labels[1] ?? null, 6);
            }
        }
    }
}

$pageTitle = 'Mentora Brain';
$activePage = 'dashboard.php'; // not in the sidebar; opened from Screening (which opens from the Dashboard)
require __DIR__ . '/../includes/admin_layout.php';

$report = array_column(mentora_brain_status_report($source), null, 'task');
$decisions = array_count_values($source->decisionLabels()) + ['approved' => 0, 'rejected' => 0];
$departmentExamples = mentora_brain_examples($source, 'department');
$examplesPerDepartment = array_count_values(array_column($departmentExamples, 'label'));
ksort($examplesPerDepartment);
$examplesPerSource = array_count_values(array_column($departmentExamples, 'source'));
$applicants = $pdo->query(
    "SELECT u.id, u.first_name, u.last_name, u.pathway FROM users u
     WHERE u.role = 'applicant' AND EXISTS (SELECT 1 FROM applications a WHERE a.user_id = u.id)
     ORDER BY u.first_name, u.last_name LIMIT 500"
)->fetchAll();
$percent = static fn(?array $check): string => $check ? mentora_brain_percent((float) $check['accuracy']) : '—';
$taskTitles = ['department' => 'Department brain', 'screening' => 'Screening brain', 'chat' => 'Chatbot brain'];
$knowledge = mentora_brain_knowledge();
$missingFacts = mentora_brain_chat_missing_facts();
// How a prediction's label reads: chatbot topics by their title, screening outcomes in words, departments by name.
$labelText = static fn(string $task, string $label): string => match ($task) {
    'chat' => (string) ($knowledge['topics'][$label]['title'] ?? $label),
    'screening' => $label === 'approved' ? 'Approved' : 'Declined',
    default => $label,
};
?>
<div class="admin-heading">
    <div>
        <h1>Mentora Brain</h1>
        <p>Mentora’s own AI, trained on Mentora’s departments, placements and HR decisions.</p>
    </div>
    <div class="admin-actions">
        <a class="admin-btn" href="screening.php">Screening</a>
        <form method="post"><?= mentora_csrf_field() ?><input type="hidden" name="action" value="train"><button class="admin-btn primary" type="submit">Train now</button></form>
    </div>
</div>
<?= mentora_flash_html() ?>
<div class="metric-grid">
    <div class="metric-card"><small>Department brain</small><strong><?= $percent($report['department']['check']) ?></strong><span><?= $report['department']['trained'] ? 'Right on examples it didn’t see · guessing ' . mentora_brain_percent((float) $report['department']['check']['baseline']) : 'Not trained yet' ?></span></div>
    <div class="metric-card"><small>Screening brain</small><strong><?= $percent($report['screening']['check']) ?></strong><span><?= $report['screening']['trained'] ? 'Right on decisions it didn’t see · guessing ' . mentora_brain_percent((float) $report['screening']['check']['baseline']) : 'Needs ' . MENTORA_BRAIN_MIN_PER_LABEL['screening'] . ' approvals and ' . MENTORA_BRAIN_MIN_PER_LABEL['screening'] . ' declines' ?></span></div>
    <div class="metric-card"><small>Department examples</small><strong><?= count($departmentExamples) ?></strong><span><?= mentora_h(implode(' · ', array_map(static fn($name, $n) => $n . ' ' . $name, array_keys($examplesPerSource), $examplesPerSource))) ?: 'Add required skills in Departments' ?></span></div>
    <div class="metric-card"><small>HR decisions to learn from</small><strong><?= $decisions['approved'] + $decisions['rejected'] ?></strong><span><?= $decisions['approved'] ?> approved · <?= $decisions['rejected'] ?> declined</span></div>
</div>
<p class="notice">The Mentora Brain only advises. Its opinion is added to each resume review’s summary; the rules engine still sets the score and category, and HR decides. Press <strong>Train now</strong> after you change departments’ required skills or make more screening decisions.</p>

<div class="admin-grid">
    <section class="admin-panel">
        <h2>Ask the Brain</h2>
        <p class="panel-subtitle">Choose an applicant, or type skills or resume text (department only). Nothing you ask is saved.</p>
        <form method="post">
            <?= mentora_csrf_field() ?>
            <input type="hidden" name="action" value="ask">
            <div class="field">
                <label for="brain-task">Question</label>
                <select id="brain-task" name="task">
                    <option value="department"<?= ($ask['task'] ?? '') !== 'screening' ? ' selected' : '' ?>>Which department fits?</option>
                    <option value="screening"<?= ($ask['task'] ?? '') === 'screening' ? ' selected' : '' ?>>How likely is HR to approve? (Employee VA)</option>
                    <option value="chat"<?= ($ask['task'] ?? '') === 'chat' ? ' selected' : '' ?>>Chatbot: how would it answer this question? (text)</option>
                </select>
            </div>
            <div class="field">
                <label for="brain-applicant">Applicant</label>
                <select id="brain-applicant" name="applicant_id">
                    <option value="0">— Use the text below —</option>
                    <?php foreach ($applicants as $applicant): ?>
                        <option value="<?= (int) $applicant['id'] ?>"<?= (int) $applicant['id'] === ($ask['applicant_id'] ?? 0) ? ' selected' : '' ?>><?= mentora_h(trim($applicant['first_name'] . ' ' . $applicant['last_name']) . ' · ' . mentora_pathway_label((string) $applicant['pathway'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="brain-text">Or skills / resume text</label>
                <textarea id="brain-text" name="text" rows="4" maxlength="<?= MENTORA_BRAIN_PAGE_MAX_TEXT ?>" placeholder="e.g. QuickBooks bookkeeping, payroll and invoices"><?= mentora_h($ask['text'] ?? '') ?></textarea>
            </div>
            <button class="admin-btn primary" type="submit">Ask</button>
        </form>
    </section>
    <section class="admin-panel" id="answer">
        <h2>Answer</h2>
        <?php if ($ask === null): ?>
            <p class="panel-subtitle">Ask a question to see the Brain’s answer and the skills and words behind it.</p>
        <?php elseif ($ask['problem'] !== null): ?>
            <p class="panel-subtitle"><?= mentora_h($ask['problem']) ?></p>
        <?php else: ?>
            <?php if (!empty($ask['chat'])): ?>
                <p class="panel-subtitle">What a visitor would see in the home page chat</p>
                <div class="list-row"><span><strong><?= mentora_h($ask['chat']['title']) ?></strong><br><?= nl2br(mentora_h($ask['chat']['answer'])) ?></span></div>
            <?php endif; ?>
            <p class="panel-subtitle"><?= ['screening' => 'Chance HR approves, learned from past HR decisions', 'chat' => 'Topics it considered', 'department' => 'Best-fit department'][$ask['task']] ?> · advice only</p>
            <?php foreach ($ask['predictions'] as $label => $probability): ?>
                <div class="bar-row"><span><?= mentora_h($labelText($ask['task'], (string) $label)) ?></span><span class="bar"><i style="width: <?= round($probability * 100, 1) ?>%"></i></span><span><?= mentora_brain_percent($probability) ?></span></div>
            <?php endforeach; ?>
            <h2>Why</h2>
            <p class="panel-subtitle">What pulled most toward <?= mentora_h($labelText($ask['task'], $ask['winner'])) ?><?= $ask['runner_up'] !== null ? ' rather than ' . mentora_h($labelText($ask['task'], $ask['runner_up'])) : '' ?></p>
            <?php foreach ($ask['because'] as $feature => $weight): ?>
                <div class="list-row"><span><?= mentora_h(mentora_brain_feature_label((string) $feature)) ?></span><b class="badge<?= $weight > 0 ? '' : ' warn' ?>"><?= sprintf('%+.1f', $weight) ?></b></div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
</div>

<?php foreach (['department', 'screening', 'chat'] as $task): $row = $report[$task]; $check = $row['check']; ?>
    <?php if ($task === 'chat'): ?>
        <section class="admin-panel">
            <h2>Home page chatbot <span class="badge<?= $missingFacts ? ' warn' : '' ?>"><?= count($knowledge['topics']) ?> topics</span></h2>
            <p class="panel-subtitle">Visitors’ questions on the home page are answered from ai/brain/knowledge.php. It never makes answers up: unfamiliar questions get “I’m not sure” and hello@mentora.ph. Questions aren’t saved.</p>
            <?php if ($missingFacts): ?>
                <div class="list-row"><span>Not filled in yet, so the chatbot says it doesn’t know: <strong><?= mentora_h(implode(', ', $missingFacts)) ?></strong>. Add them to the company facts in ai/brain/knowledge.php.</span><b class="badge warn"><?= count($missingFacts) ?></b></div>
            <?php else: ?>
                <div class="list-row"><span>Every company fact is filled in.</span><b class="badge">Done</b></div>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <section class="admin-panel">
        <h2><?= $taskTitles[$task] ?> <span class="badge<?= $row['trained'] ? '' : ' warn' ?>"><?= $row['trained'] ? 'Trained' : 'Not trained' ?></span></h2>
        <p class="panel-subtitle"><?= mentora_h(MENTORA_BRAIN_TASKS[$task]) ?>.</p>
        <?php if ($row['trained']): ?>
            <div class="list-row"><span>Last trained</span><b><?= mentora_h((string) $row['trained_at']) ?></b></div>
            <div class="list-row"><span>Learned from</span><b><?= (int) $row['examples'] ?> examples · <?= count($row['labels']) ?> <?= $task === 'screening' ? 'outcomes' : 'departments' ?></b></div>
            <?php if ($check): ?>
                <p class="panel-subtitle">How often it was right on examples it didn’t train on (<?= (int) $check['correct'] ?> of <?= (int) $check['examples'] ?>), compared with always guessing the most common answer</p>
                <div class="bar-row"><span>Brain</span><span class="bar"><i style="width: <?= round((float) $check['accuracy'] * 100, 1) ?>%"></i></span><span><?= mentora_brain_percent((float) $check['accuracy']) ?></span></div>
                <div class="bar-row"><span>Just guessing</span><span class="bar"><i style="width: <?= round((float) $check['baseline'] * 100, 1) ?>%"></i></span><span><?= mentora_brain_percent((float) $check['baseline']) ?></span></div>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($row['not_ready'] !== null): ?>
            <div class="list-row"><span>Can’t train yet: <?= mentora_h($row['not_ready']) ?></span></div>
        <?php elseif (!$row['trained']): ?>
            <div class="list-row"><span>Ready to train. Press Train now.</span></div>
        <?php endif; ?>
    </section>
    <?php if ($task === 'department'): ?>
        <div class="admin-grid">
            <section class="admin-panel">
                <h2>Most common mistakes</h2>
                <p class="panel-subtitle">Actual department → the Brain’s guess. Departments that need the same skills are hard to tell apart; more placements help.</p>
                <?php foreach ($check['mistakes'] ?? [] as $mistake => $count): ?>
                    <div class="list-row"><span><?= mentora_h((string) $mistake) ?></span><b class="badge warn"><?= (int) $count ?></b></div>
                <?php endforeach; ?>
                <?php if (empty($check['mistakes'])): ?>
                    <p class="panel-subtitle"><?= $check ? 'No mistakes on the examples it was checked on.' : 'Shown after training.' ?></p>
                <?php endif; ?>
            </section>
            <section class="admin-panel">
                <h2>What it learns from</h2>
                <p class="panel-subtitle">Examples per department: each required skill, the skill list as a whole, people placed there, and examples taught in the Brain shell.</p>
                <?php foreach ($examplesPerDepartment as $name => $count): ?>
                    <div class="list-row"><span><?= mentora_h((string) $name) ?></span><b class="badge info"><?= (int) $count ?></b></div>
                <?php endforeach; ?>
                <?php if (!$examplesPerDepartment): ?>
                    <p class="panel-subtitle">No examples yet: add required skills to departments in Departments.</p>
                <?php endif; ?>
            </section>
        </div>
    <?php endif; ?>
<?php endforeach; ?>

<?php if ($ask !== null): ?>
    <script>document.getElementById('answer').scrollIntoView({ block: 'start' });</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
