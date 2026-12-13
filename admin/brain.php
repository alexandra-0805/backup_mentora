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
require_once __DIR__ . '/../includes/sample_applicants.php';

const MENTORA_BRAIN_PAGE_MAX_TEXT = 5000;

$source = new MentoraBrainDbSource($pdo);
$ask = null; // the question asked on this request and its answer (or problem)

if (mentora_is_post()) {
    mentora_post_user(['admin'], 'admin/brain.php');
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'train') {
        // The embedding network (ai/brain/network.php) trains for several seconds per task: allow time for it
        // where the host lets a page change its time limit.
        @set_time_limit(120);
        $lines = [];
        $trained = 0;
        foreach (array_keys(MENTORA_BRAIN_TASKS) as $task) {
            [$model, $problem] = mentora_brain_train($source, $task);
            if ($model) {
                $trained++;
                $lines[] = ucfirst($task) . ': trained on ' . $model->examples . ' examples (' . $model->algorithm() . '), right '
                    . mentora_brain_percent($model->check['accuracy']) . ' of the time.';
            } else {
                $lines[] = ucfirst($task) . ': not trained, ' . $problem;
            }
        }
        mentora_flash(implode(' ', $lines), $trained ? 'success' : 'error');
        mentora_redirect('admin/brain.php');
    }

    // Practice data for the screening brain (includes/sample_applicants.php): works on the live site too.
    if ($action === 'samples_add') {
        $added = array_values(array_filter(mentora_add_sample_applicants($pdo), static fn(array $row): bool => $row['added']));
        mentora_flash($added
            ? count($added) . ' sample applicants were added to Screening. Accept the strong ones and decline the weak ones, then press Train now.'
            : 'The sample applicants are already in Screening.');
        mentora_redirect('admin/brain.php#samples');
    }
    if ($action === 'samples_remove') {
        $removed = mentora_remove_sample_applicants($pdo);
        mentora_flash($removed
            ? count($removed) . ' sample applicants were removed. Press Train now so the screening brain forgets them.'
            : 'There were no sample applicants to remove.');
        mentora_redirect('admin/brain.php#samples');
    }

    if ($action === 'ask') {
        // Asked with POST so applicant text never ends up in web addresses or server logs; nothing is saved.
        $task = (string) ($_POST['task'] ?? '');
        $applicantId = (int) ($_POST['applicant_id'] ?? 0);
        $text = trim((string) ($_POST['text'] ?? ''));
        // A ready-made question picked in the Question field carries its own task, text and applicant.
        if (str_starts_with($task, 'ask:')) {
            $preset = json_decode(substr($task, 4), true);
            $task = is_array($preset) ? (string) ($preset['task'] ?? '') : '';
            $applicantId = is_array($preset) ? (int) ($preset['applicant_id'] ?? 0) : 0;
            $text = is_array($preset) ? trim((string) ($preset['text'] ?? '')) : '';
        }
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

// The question picked in the form (department unless another one was just asked).
$currentTask = isset(MENTORA_BRAIN_TASKS[$ask['task'] ?? '']) ? $ask['task'] : 'department';
$questionTypes = [
    'department' => 'Which department fits?',
    'screening' => 'How likely is HR to approve? (Employee VA)',
    'chat' => 'How would the chatbot answer? (type a question)',
];
$textLabels = ['department' => 'Or skills / resume text', 'screening' => 'Or skills / resume text', 'chat' => 'Visitor’s question'];
$applicantNames = [];
foreach ($applicants as $applicant) {
    $applicantNames[(int) $applicant['id']] = ['name' => trim($applicant['first_name'] . ' ' . $applicant['last_name']), 'pathway' => (string) $applicant['pathway']];
}

// A department's first few required skills, A–Z ("CSS, HTML, JavaScript").
$skillList = static function (array $skills, int $count): string {
    $skills = array_slice($skills, 0, $count);
    natcasesort($skills);

    return implode(', ', $skills);
};

// Ready-made questions: one click asks them. Department ones come from each department's own required skills.
$tryQuestions = ['department' => [], 'screening' => [], 'chat' => []];
foreach ($source->departments() as $department) {
    if (count($department['required']) >= 2 && count($tryQuestions['department']) < 4) {
        $tryQuestions['department'][] = ['task' => 'department', 'text' => $skillList($department['required'], 3)];
    }
}
foreach (array_slice(array_filter($applicantNames, static fn(array $a): bool => $a['pathway'] === 'employee_va'), 0, 3, true) as $id => $applicant) {
    $tryQuestions['screening'][] = ['task' => 'screening', 'applicant_id' => $id, 'label' => $applicant['name']];
}
foreach (['bot', 'apply', 'va_journey', 'salary', 'hours', 'ceo'] as $topicId) {
    if (isset($knowledge['topics'][$topicId])) {
        $tryQuestions['chat'][] = ['task' => 'chat', 'text' => mentora_brain_chat_ask($topicId)];
    }
}

// "Ask more": follow-up questions for the answer just shown.
$moreQuestions = [];
if ($ask !== null && $ask['problem'] === null) {
    $askedApplicant = $applicantNames[$ask['applicant_id']] ?? null;
    if ($ask['task'] === 'chat') {
        foreach ($ask['chat']['suggestions'] ?? [] as $suggestion) {
            $moreQuestions[] = ['task' => 'chat', 'text' => $suggestion];
        }
        foreach ($tryQuestions['chat'] as $question) {
            if (mb_strtolower($question['text']) !== mb_strtolower($ask['text']) && count($moreQuestions) < 5) {
                $moreQuestions[] = $question;
            }
        }
    } elseif ($askedApplicant !== null) {
        $other = $ask['task'] === 'department' ? 'screening' : 'department';
        if ($other === 'department' || $askedApplicant['pathway'] === 'employee_va') {
            $moreQuestions[] = [
                'task' => $other,
                'applicant_id' => $ask['applicant_id'],
                'label' => ($other === 'department' ? 'Which department fits ' : 'How likely is HR to approve ') . $askedApplicant['name'] . '?',
            ];
        }
        foreach ($tryQuestions[$ask['task']] as $question) {
            if (($question['applicant_id'] ?? 0) !== $ask['applicant_id'] && count($moreQuestions) < 4) {
                $moreQuestions[] = $question;
            }
        }
    } else {
        foreach ($tryQuestions['department'] as $question) {
            if ($question['text'] !== $ask['text'] && count($moreQuestions) < 4) {
                $moreQuestions[] = $question;
            }
        }
    }
}

// A ready-made question as an option of the Question field: picking it asks it right away.
// Its value carries the whole question ("ask:" + JSON); the server checks it like a typed one.
$questionLabel = static function (array $question): string {
    $label = $question['label'] ?? $question['text'];
    if ($question['task'] === 'department' && !isset($question['label'])) {
        return 'Which department fits: ' . $question['text'] . '?';
    }
    if ($question['task'] === 'screening' && !str_ends_with($label, '?')) {
        return 'How likely is HR to approve ' . $label . '?';
    }

    return $question['task'] === 'chat' ? 'Chatbot: “' . $label . '”' : $label;
};
$questionOption = static function (array $question) use ($questionLabel): string {
    $value = 'ask:' . json_encode([
        'task' => $question['task'],
        'text' => $question['text'] ?? '',
        'applicant_id' => (int) ($question['applicant_id'] ?? 0),
    ], JSON_UNESCAPED_UNICODE);

    return '<option value="' . mentora_h($value) . '">' . mentora_h($questionLabel($question)) . '</option>';
};
// Every dropdown lists A–Z: its groups, and the choices in each group.
$byLabel = static function (array $questions) use ($questionLabel): array {
    usort($questions, static fn(array $a, array $b): int => strcasecmp($questionLabel($a), $questionLabel($b)));

    return $questions;
};
$questionGroups = ['Write your own' => array_map(
    static fn(string $type, string $title): string => '<option value="' . $type . '"' . ($type === $currentTask ? ' selected' : '') . '>' . mentora_h($title) . '</option>',
    array_keys($questionTypes),
    $questionTypes
)];
usort($questionGroups['Write your own'], static fn(string $a, string $b): int => strcasecmp(strip_tags($a), strip_tags($b)));
foreach (['Ask more about this answer' => $moreQuestions, 'Departments' => $tryQuestions['department'], 'HR approval' => $tryQuestions['screening'], 'Chatbot' => $tryQuestions['chat']] as $heading => $questions) {
    if ($questions) {
        $questionGroups[$heading] = array_map($questionOption, $byLabel($questions));
    }
}
uksort($questionGroups, 'strcasecmp');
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
        <p class="panel-subtitle">Click the Question field to pick a ready-made question (it’s asked right away), or choose a kind of question and write your own. Nothing you ask is saved.</p>
        <form method="post" id="brain-ask-form">
            <?= mentora_csrf_field() ?>
            <input type="hidden" name="action" value="ask">
            <div class="field">
                <label for="brain-task">Question</label>
                <select id="brain-task" name="task">
                    <?php foreach ($questionGroups as $heading => $options): ?>
                        <optgroup label="<?= mentora_h($heading) ?>"><?= implode('', $options) ?></optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field" data-brain-for="department screening"<?= $currentTask === 'chat' ? ' hidden' : '' ?>>
                <label for="brain-applicant">Applicant</label>
                <select id="brain-applicant" name="applicant_id">
                    <option value="0">— Use the text below —</option>
                    <?php foreach ($applicants as $applicant): ?>
                        <option value="<?= (int) $applicant['id'] ?>"<?= (int) $applicant['id'] === ($ask['applicant_id'] ?? 0) ? ' selected' : '' ?>><?= mentora_h(trim($applicant['first_name'] . ' ' . $applicant['last_name']) . ' · ' . mentora_pathway_label((string) $applicant['pathway'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field" data-brain-for="department chat"<?= $currentTask === 'screening' ? ' hidden' : '' ?>>
                <label for="brain-text"><?= mentora_h($textLabels[$currentTask]) ?></label>
                <textarea id="brain-text" name="text" rows="4" maxlength="<?= MENTORA_BRAIN_PAGE_MAX_TEXT ?>" placeholder="<?= $currentTask === 'chat' ? 'e.g. How do I apply?' : 'e.g. QuickBooks bookkeeping, payroll and invoices' ?>"><?= mentora_h($ask['text'] ?? '') ?></textarea>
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
        <?php if ($moreQuestions): ?>
            <p class="panel-subtitle">Want to ask more? Click the Question field: follow-up questions are at the top.</p>
        <?php endif; ?>
    </section>
</div>

<?php foreach (['department', 'screening', 'chat'] as $task): $row = $report[$task]; $check = $row['check']; ?>
    <?php if ($task === 'chat'): ?>
        <section class="admin-panel">
            <h2>Home page chatbot <span class="badge<?= $missingFacts ? ' warn' : '' ?>"><?= count($knowledge['topics']) ?> topics</span></h2>
            <p class="panel-subtitle">Visitors’ questions on the home page are answered from ai/brain/knowledge.php. It never makes answers up: unclear questions get “Did you mean…?”, and unfamiliar ones an honest “I didn’t catch that” with hello@mentora.ph. Questions aren’t saved.</p>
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
            <div class="list-row"><span>Learned from</span><b><?= (int) $row['examples'] ?> examples · <?= count($row['labels']) ?> <?= $task === 'screening' ? 'outcomes' : ($task === 'chat' ? 'topics' : 'departments') ?></b></div>
            <?php // Which method this task kept, and how the other one did on the same cross-check (ai/brain/network.php). ?>
            <div class="list-row"><span>Method</span><b><?= mentora_h(ucfirst((string) $row['algorithm'])) ?><?php
                foreach ((array) $row['compared'] as $method => $result) {
                    if ($method !== $row['algorithm']) {
                        echo mentora_h(' · ' . $method . ' was right ' . mentora_brain_percent((float) $result['accuracy']));
                    }
                } ?></b></div>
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
        <?php if ($task === 'screening'): $sampleCount = mentora_sample_applicant_count($pdo); ?>
            <div class="list-row" id="samples">
                <span><strong>Practice applicants</strong><br><?= $sampleCount
                    ? $sampleCount . ' fictional Employee VA applicants are in Screening. Decisions on them train this brain on made-up people, so remove them when you’re done practising.'
                    : 'Add ' . count(MENTORA_SAMPLE_APPLICANTS) . ' fictional Employee VA applicants (5 strong, 5 weak) to Screening to practise Accept and Decline. Their emails end in ' . MENTORA_SAMPLE_DOMAIN . ', so they can’t sign in or get mail.' ?></span>
                <form method="post"><?= mentora_csrf_field() ?>
                    <?php if ($sampleCount): ?>
                        <input type="hidden" name="action" value="samples_remove">
                        <button class="admin-btn" type="submit" data-confirm-tone="danger" data-confirm-title="Remove the sample applicants?"
                            data-confirm="All <?= $sampleCount ?> are deleted, with any decisions made on them. Press Train now afterwards so the screening brain forgets them.">Remove samples</button>
                    <?php else: ?>
                        <input type="hidden" name="action" value="samples_add">
                        <button class="admin-btn" type="submit">Add sample applicants</button>
                    <?php endif; ?>
                </form>
            </div>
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

<script>
    (() => {
        const form = document.getElementById('brain-ask-form');
        const question = document.getElementById('brain-task');
        const applicant = document.getElementById('brain-applicant');
        const text = document.getElementById('brain-text');
        const textLabel = form.querySelector('label[for="brain-text"]');
        const labels = <?= json_encode($textLabels, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
        const chevron = '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
        const norm = (value) => value.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();
        const task = () => question.value.startsWith('ask:') ? '' : question.value;

        // A dropdown like the employee form's: click the field (or its arrow) to open the list, type to filter,
        // arrow keys and Enter to pick. items() gives [{group, label, value, selected}].
        const makeCombo = ({ wrap, field, items, onChoose, filters }) => {
            wrap.classList.add('brain-combo');
            const list = document.createElement('ul');
            list.className = 'brain-combo-list';
            list.id = field.id + '-listbox';
            list.setAttribute('role', 'listbox');
            list.hidden = true;
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'brain-combo-toggle';
            toggle.tabIndex = -1;
            toggle.setAttribute('aria-label', 'Show all choices');
            toggle.innerHTML = chevron;
            wrap.append(toggle, list);
            field.setAttribute('role', 'combobox');
            field.setAttribute('aria-controls', list.id);
            field.setAttribute('aria-expanded', 'false');
            field.setAttribute('autocomplete', 'off');

            let shown = [];
            let active = -1;
            const options = () => [...list.querySelectorAll('.brain-combo-option')];
            const setActive = (index) => {
                active = index;
                options().forEach((item, i) => item.classList.toggle('is-active', i === index));
                const item = options()[index];
                if (item) {
                    item.scrollIntoView({ block: 'nearest' });
                    field.setAttribute('aria-activedescendant', item.id);
                } else {
                    field.removeAttribute('aria-activedescendant');
                }
            };
            const draw = (showAll) => {
                const query = showAll || !filters() ? '' : norm(field.value);
                shown = items().filter((item) => query === '' || norm(item.label).includes(query) || norm(item.group || '').includes(query));
                const rows = [];
                let group = null;
                shown.forEach((item, i) => {
                    if (item.group && item.group !== group) {
                        group = item.group;
                        const heading = document.createElement('li');
                        heading.className = 'brain-combo-group';
                        heading.setAttribute('role', 'presentation');
                        heading.textContent = group;
                        rows.push(heading);
                    }
                    const row = document.createElement('li');
                    row.className = 'brain-combo-option';
                    row.id = list.id + '-' + i;
                    row.dataset.index = String(i);
                    row.setAttribute('role', 'option');
                    row.setAttribute('aria-selected', String(Boolean(item.selected)));
                    row.textContent = item.label;
                    rows.push(row);
                });
                if (!shown.length) {
                    const empty = document.createElement('li');
                    empty.className = 'brain-combo-empty';
                    empty.textContent = 'Nothing matches. What you typed is kept.';
                    rows.push(empty);
                }
                list.replaceChildren(...rows);
                setActive(showAll ? shown.findIndex((item) => item.selected) : -1);
            };
            const open = (showAll) => {
                if (!items().length) {
                    return;
                }
                draw(showAll);
                list.hidden = false;
                wrap.classList.add('is-open');
                field.setAttribute('aria-expanded', 'true');
            };
            const close = () => {
                list.hidden = true;
                wrap.classList.remove('is-open');
                field.setAttribute('aria-expanded', 'false');
                field.removeAttribute('aria-activedescendant');
            };
            const choose = (index) => {
                const item = shown[index];
                if (item) {
                    close();
                    onChoose(item);
                }
            };
            field.addEventListener('focus', () => open(true));
            field.addEventListener('click', () => { if (list.hidden) { open(true); } });
            field.addEventListener('input', () => open(false));
            field.addEventListener('blur', () => setTimeout(close, 120));
            field.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    if (list.hidden) {
                        open(true);
                    } else if (shown.length) {
                        setActive((active + (event.key === 'ArrowDown' ? 1 : -1) + shown.length) % shown.length);
                    }
                } else if (event.key === 'Enter' && !list.hidden && active >= 0) {
                    event.preventDefault();
                    choose(active);
                } else if (event.key === 'Escape' && !list.hidden) {
                    event.preventDefault();
                    close();
                }
            });
            toggle.addEventListener('mousedown', (event) => event.preventDefault());
            toggle.addEventListener('click', () => {
                if (list.hidden) {
                    field.focus();
                    open(true);
                } else {
                    close();
                }
            });
            list.addEventListener('mousedown', (event) => event.preventDefault());
            list.addEventListener('click', (event) => {
                const row = event.target.closest('.brain-combo-option');
                if (row) {
                    choose(Number(row.dataset.index));
                }
            });
        };

        // Question and Applicant: the real <select> stays (hidden) and is what the form sends.
        const comboForSelect = (select, onPicked) => {
            const field = document.createElement('input');
            field.type = 'text';
            field.id = select.id + '-field';
            field.spellcheck = false;
            const wrap = document.createElement('div');
            select.after(wrap);
            wrap.append(field);
            form.querySelector('label[for="' + select.id + '"]').htmlFor = field.id;
            select.hidden = true;
            select.tabIndex = -1;
            select.setAttribute('aria-hidden', 'true');
            select.classList.add('brain-combo-source');
            const shownLabel = () => select.options[select.selectedIndex]?.textContent.trim() || '';
            field.value = shownLabel();
            field.addEventListener('focus', () => field.select());
            field.addEventListener('blur', () => setTimeout(() => { field.value = shownLabel(); }, 130));
            makeCombo({
                wrap,
                field,
                items: () => [...select.options].map((option) => ({
                    group: option.parentElement.tagName === 'OPTGROUP' ? option.parentElement.label : '',
                    label: option.textContent.trim(),
                    value: option.value,
                    selected: option.selected,
                })),
                filters: () => field.value !== shownLabel(),
                onChoose: (item) => {
                    select.value = item.value;
                    field.value = item.label;
                    onPicked(item);
                },
            });
        };

        // Picking a kind of question shows only the fields it uses: applicant (department, screening), text (department, chatbot).
        const update = () => {
            const current = task();
            form.querySelectorAll('[data-brain-for]').forEach((field) => {
                field.hidden = !field.dataset.brainFor.split(' ').includes(current);
            });
            textLabel.textContent = labels[current];
            text.placeholder = current === 'chat' ? 'e.g. How do I apply?' : 'e.g. QuickBooks bookkeeping, payroll and invoices';
        };

        // Question: a ready-made question is asked as soon as it's picked; a kind of question shows its fields.
        comboForSelect(question, (item) => (item.value.startsWith('ask:') ? form.requestSubmit() : update()));
        // Applicant: picking someone asks about them right away.
        comboForSelect(applicant, (item) => { if (item.value !== '0') { form.requestSubmit(); } });
        update();
    })();
</script>
<?php if ($ask !== null): ?>
    <script>document.getElementById('answer').scrollIntoView({ block: 'start' });</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
