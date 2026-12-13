<?php

/**
 * GET api/v1/brain.php: the Mentora Brain (Mentora's own trained model, ai/brain/README.md). HR admins only.
 *
 *   brain.php                                        what's trained: each task, its data and how often it's right
 *   brain.php?task=department&text=QuickBooks+payroll which department fits this text
 *   brain.php?task=department&applicant=12           which department fits applicant 12's application
 *   brain.php?task=screening&applicant=12            how likely HR is to approve applicant 12
 *   ...&explain=1                                    also the skills and words behind the answer
 *
 * Read-only, like the rest of the API: training, teaching and forgetting happen in the Mentora Brain shell
 * (php ai/shell.php). The brain advises; the rules engine and HR decide.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/api.php';

const MENTORA_BRAIN_API_MAX_TEXT = 1000;

$pdo = mentora_api_start();
mentora_api_user(['admin']);

require_once __DIR__ . '/../../ai/bootstrap.php';
$source = new MentoraBrainDbSource($pdo);

$task = $_GET['task'] ?? null;
if ($task === null) {
    mentora_api_data([
        'engine' => 'Mentora Brain',
        // Per task now: each task keeps whichever method was right more often (tasks[].algorithm).
        'algorithm' => 'naive bayes or embedding network, per task',
        'tasks' => array_map(static fn(array $row): array => [
            'task' => $row['task'],
            'description' => $row['description'],
            'trained' => $row['trained'],
            'algorithm' => $row['algorithm'],
            // Cross-check of each method tried at training: {"naive bayes": {"accuracy", "log_loss"}, "embedding network": {...}}
            'compared' => $row['compared'],
            'trained_at' => $row['trained_at'],
            'examples' => $row['examples'],
            'labels' => $row['labels'],
            // How often it was right on examples it didn't train on, and the score of always guessing the most common label.
            'accuracy' => $row['check'] ? round((float) $row['check']['accuracy'], 3) : null,
            'baseline' => $row['check'] ? round((float) $row['check']['baseline'], 3) : null,
            'not_ready' => $row['not_ready'],
        ], mentora_brain_status_report($source)),
    ]);
}

if (!is_string($task) || !isset(MENTORA_BRAIN_TASKS[$task])) {
    mentora_api_error(400, 'bad_task', 'task must be one of: ' . implode(', ', array_keys(MENTORA_BRAIN_TASKS)) . '.');
}
$text = $_GET['text'] ?? null;
$applicant = $_GET['applicant'] ?? null;
if (($text === null) === ($applicant === null)) {
    mentora_api_error(400, 'bad_input', 'Give either text or applicant (an applicant’s user id), not both.');
}
if ($text !== null) {
    if ($task === 'screening') {
        mentora_api_error(400, 'bad_input', 'screening reads a whole application: give applicant (an applicant’s user id) instead of text.');
    }
    if (!is_string($text) || trim($text) === '' || mb_strlen($text) > MENTORA_BRAIN_API_MAX_TEXT) {
        mentora_api_error(400, 'bad_text', 'text must be 1 to ' . MENTORA_BRAIN_API_MAX_TEXT . ' characters.');
    }
}
if ($applicant !== null && $task === 'chat') {
    mentora_api_error(400, 'bad_input', 'chat reads a question: give text instead of applicant.');
}
$candidate = null;
if ($applicant !== null) {
    $applicantId = filter_var($applicant, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($applicantId === false) {
        mentora_api_error(400, 'bad_applicant', 'applicant must be an applicant’s user id (a whole number).');
    }
    $role = $pdo->prepare('SELECT role FROM users WHERE id = ?');
    $role->execute([$applicantId]);
    $candidate = $role->fetchColumn() === 'applicant' ? $source->candidate($applicantId) : null;
    if ($candidate === null) {
        mentora_api_error(404, 'no_application', 'No applicant with that id has an application.');
    }
}

$model = mentora_brain_model($task);
if ($model === null) {
    mentora_api_error(409, 'not_trained', "The $task brain isn’t trained yet. Train it in the Mentora Brain shell: php ai/shell.php -c \"train $task\".");
}
$departments = $source->departments();
$features = mentora_brain_input_features($model, $departments, $text, $candidate);
if (!$model->knownFeatures($features)) {
    mentora_api_error(422, 'nothing_familiar', "Nothing in this is familiar to the $task brain yet.");
}

$departmentIds = array_column($pdo->query('SELECT id, name FROM departments')->fetchAll(), 'id', 'name');
$guess = $model->predict($features);
$answer = [
    'task' => $task,
    'input' => $candidate !== null ? 'applicant' : 'text',
    'applicant_id' => $candidate !== null ? $applicantId : null,
    'predictions' => array_map(static fn(string $label, float $probability): array => [
        'label' => $label,
        'department_id' => $task === 'department' && isset($departmentIds[$label]) ? (int) $departmentIds[$label] : null,
        // Never exactly 0 or 1: the brain is never certain (as 'percent' shows "<1%" and ">99%").
        'probability' => max(0.001, min(0.999, round($probability, 3))),
        'percent' => mentora_brain_percent($probability),
    ], array_map('strval', array_keys(array_slice($guess, 0, 3, true))), array_values(array_slice($guess, 0, 3, true))),
    'model' => [
        'trained_at' => $model->trainedAt,
        'algorithm' => $model->algorithm(),
        'examples' => $model->examples,
        'accuracy' => $model->check ? round((float) $model->check['accuracy'], 3) : null,
    ],
    'advice_only' => true,
];
if (filter_var($_GET['explain'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
    $labels = array_map('strval', array_keys($guess));
    $answer['because'] = [];
    foreach ($model->explain($features, $labels[0], $labels[1] ?? null) as $feature => $weight) {
        $answer['because'][] = ['feature' => (string) $feature, 'meaning' => mentora_brain_feature_label((string) $feature), 'weight' => round($weight, 2)];
    }
}

mentora_api_data($answer);
