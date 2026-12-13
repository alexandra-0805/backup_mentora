<?php

/**
 * Mentora Brain, part 3: training data. What each task learns from.
 *
 *   department  Which department an applicant fits.
 *               Learns from: each department's required skills (admin/department.php), the people
 *               actually placed in each department, and examples taught in the shell (teach).
 *   screening   How likely HR is to approve an Employee VA application.
 *               Learns from: HR's own approve / decline decisions only (admin/screening.php). It
 *               can't be taught by hand, and won't train until there are enough real decisions.
 *
 * The data comes from a source: the Mentora database (MentoraBrainDbSource), or a JSON fixture
 * (MentoraBrainFixtureSource) for tests and demos, chosen with MENTORA_BRAIN_FIXTURE.
 */

declare(strict_types=1);

require_once __DIR__ . '/features.php';
require_once __DIR__ . '/model.php';
require_once __DIR__ . '/network.php';
require_once __DIR__ . '/chat.php'; // the chat task's examples (it requires this file back; require_once handles that)

/**
 * Tasks that also try the embedding network (network.php); the better of it and Naive Bayes is kept. The chat
 * stays Naive Bayes: its answer / "Did you mean…?" thresholds (chat.php) are tuned to Naive Bayes percentages.
 */
const MENTORA_BRAIN_NETWORK_TASKS = ['department', 'screening'];

const MENTORA_BRAIN_TASKS = [
    'department' => 'Which department an applicant fits, from their skills and role',
    'screening' => 'How likely HR is to approve an Employee VA application (learns from HR decisions only)',
    'chat' => 'Which topic a visitor’s chatbot question is about (learns from ai/brain/knowledge.php)',
];

/** Fewest examples of each label a task needs before it trains. */
const MENTORA_BRAIN_MIN_PER_LABEL = ['department' => 1, 'screening' => 5, 'chat' => 1];

/** Labels the screening task predicts (applications.status after HR decides). */
const MENTORA_BRAIN_SCREENING_LABELS = ['approved', 'rejected'];

interface MentoraBrainSource
{
    /** Short description for `status`, e.g. "database backup_mentora_db". */
    public function describe(): string;

    /** [['name' => ..., 'required' => [skill, ...]], ...] */
    public function departments(): array;

    /** People placed in a department: [['department' => name, 'text' => their skills/role, 'ref' => 'applicant #12'], ...] */
    public function placements(): array;

    /** HR decisions: [['label' => 'approved'|'rejected', 'candidate' => mentora_ai_candidate() array, 'ref' => ...], ...] */
    public function decisions(): array;

    /** Just the labels of the HR decisions (quick: no resumes read), e.g. ['approved', 'rejected', ...]. */
    public function decisionLabels(): array;

    /** The application of one applicant (mentora_ai_candidate() keys), or null. */
    public function candidate(int $userId): ?array;
}

/** The live Mentora database. Needs ai/bootstrap.php loaded (it uses the onboarding helpers). */
final class MentoraBrainDbSource implements MentoraBrainSource
{
    private ?array $departments = null;

    public function __construct(private PDO $pdo)
    {
    }

    public function describe(): string
    {
        return 'database ' . (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
    }

    public function departments(): array
    {
        return $this->departments ??= array_map(
            static fn(array $row): array => ['name' => $row['name'], 'required' => mentora_parse_skill_list($row['required_skills'])],
            $this->pdo->query('SELECT name, required_skills FROM departments ORDER BY name')->fetchAll()
        );
    }

    public function placements(): array
    {
        // Active applicants in a department, or accepted for one by HR (planned_department_id) before they join it.
        $rows = $this->pdo->query(
            "SELECT u.id, d.name AS department, CONCAT_WS(' ', a.desired_role, a.skills, a.course, a.interest) AS profile,
                    (SELECT r.skills FROM ai_reviews r WHERE r.user_id = u.id ORDER BY r.id DESC LIMIT 1) AS reviewed_skills
             FROM users u
             LEFT JOIN applications a ON a.id = (SELECT MAX(id) FROM applications WHERE user_id = u.id)
             JOIN departments d ON d.id = COALESCE(u.department_id, CASE WHEN a.status = 'approved' THEN a.planned_department_id END)
             WHERE u.role = 'applicant' AND u.status = 'active'"
        )->fetchAll();

        return array_map(static fn(array $row): array => [
            'department' => $row['department'],
            'text' => trim($row['profile'] . ' ' . implode(', ', array_filter(mentora_ai_decode($row['reviewed_skills']), 'is_string'))),
            'ref' => 'applicant #' . $row['id'],
        ], $rows);
    }

    public function decisions(): array
    {
        $rows = $this->pdo->query(
            "SELECT a.*, u.id AS person_id FROM applications a JOIN users u ON u.id = a.user_id
             WHERE u.pathway = 'employee_va' AND a.status IN ('approved', 'rejected') ORDER BY a.id"
        )->fetchAll();
        $decisions = [];
        foreach ($rows as $application) {
            $person = mentora_person($this->pdo, (int) $application['person_id']);
            if ($person) {
                $decisions[] = [
                    'label' => $application['status'],
                    'candidate' => mentora_ai_candidate($this->pdo, $person, $application),
                    'ref' => 'applicant #' . $application['person_id'],
                ];
            }
        }

        return $decisions;
    }

    public function decisionLabels(): array
    {
        return $this->pdo->query(
            "SELECT a.status FROM applications a JOIN users u ON u.id = a.user_id
             WHERE u.pathway = 'employee_va' AND a.status IN ('approved', 'rejected')"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    public function candidate(int $userId): ?array
    {
        $person = mentora_person($this->pdo, $userId);
        $application = $this->pdo->prepare('SELECT * FROM applications WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $application->execute([$userId]);
        $application = $application->fetch();

        return $person && $application ? mentora_ai_candidate($this->pdo, $person, $application) : null;
    }
}

/**
 * A JSON file with the same data, for tests and demos (no database needed):
 * {"departments": [{"name", "required_skills"}], "placements": [{"department", "text"}],
 *  "decisions": [{"label", "candidate": {...}}], "candidates": {"<user id>": {...}}}
 */
final class MentoraBrainFixtureSource implements MentoraBrainSource
{
    private array $data;

    public function __construct(private string $file)
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($data)) {
            throw new RuntimeException('Fixture not found or not valid JSON: ' . $file);
        }
        $this->data = $data;
    }

    public function describe(): string
    {
        return 'fixture ' . basename($this->file);
    }

    public function departments(): array
    {
        return array_map(
            static fn(array $row): array => ['name' => (string) $row['name'], 'required' => mentora_parse_skill_list($row['required_skills'] ?? '')],
            $this->data['departments'] ?? []
        );
    }

    public function placements(): array
    {
        return array_map(
            static fn(array $row, int $i): array => ['department' => (string) $row['department'], 'text' => (string) $row['text'], 'ref' => 'placement #' . ($i + 1)],
            $this->data['placements'] ?? [],
            array_keys($this->data['placements'] ?? [])
        );
    }

    public function decisions(): array
    {
        return array_map(
            static fn(array $row, int $i): array => ['label' => (string) $row['label'], 'candidate' => (array) $row['candidate'], 'ref' => 'decision #' . ($i + 1)],
            $this->data['decisions'] ?? [],
            array_keys($this->data['decisions'] ?? [])
        );
    }

    public function decisionLabels(): array
    {
        return array_map('strval', array_column($this->data['decisions'] ?? [], 'label'));
    }

    public function candidate(int $userId): ?array
    {
        $candidate = $this->data['candidates'][(string) $userId] ?? null;

        return is_array($candidate) ? $candidate : null;
    }
}

/** Folder of trained models and taught examples: ai/models, or MENTORA_BRAIN_DIR. */
function mentora_brain_dir(): string
{
    $dir = getenv('MENTORA_BRAIN_DIR') ?: __DIR__ . '/../models';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }

    return rtrim(str_replace('\\', '/', realpath($dir) ?: $dir), '/');
}

function mentora_brain_model_file(string $task): string
{
    return mentora_brain_dir() . '/' . $task . '.brain.json';
}

/** Examples taught by hand in the shell: [['id' => 't1', 'task', 'label', 'text', 'at'], ...] */
function mentora_brain_taught(?string $task = null): array
{
    $file = mentora_brain_dir() . '/taught.jsonl';
    $examples = [];
    foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        $example = json_decode($line, true);
        if (is_array($example) && isset($example['task'], $example['label'], $example['text'])) {
            $example['id'] = 't' . (count($examples) + 1);
            $examples[] = $example;
        }
    }

    return $task === null ? $examples : array_values(array_filter($examples, static fn(array $e): bool => $e['task'] === $task));
}

/** Save the taught examples (all tasks), replacing the file. */
function mentora_brain_save_taught(array $examples): bool
{
    $lines = array_map(static fn(array $e): string => (string) json_encode(
        ['task' => $e['task'], 'label' => $e['label'], 'text' => $e['text'], 'at' => $e['at'] ?? date('Y-m-d H:i')],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    ), $examples);

    return file_put_contents(mentora_brain_dir() . '/taught.jsonl', $lines ? implode("\n", $lines) . "\n" : '', LOCK_EX) !== false;
}

/** The department whose name matches (ignoring case), or null. */
function mentora_brain_find_department(array $departments, string $name): ?array
{
    foreach ($departments as $department) {
        if (strcasecmp($department['name'], trim($name)) === 0) {
            return $department;
        }
    }

    return null;
}

/**
 * Every training example of a task:
 * [['label', 'features' => [...], 'source' => 'skill list'|'placement'|'taught'|'hr decision', 'ref', 'text'], ...]
 */
function mentora_brain_examples(MentoraBrainSource $source, string $task): array
{
    $departments = $source->departments();
    $vocabulary = mentora_brain_vocabulary($departments);
    $examples = [];

    if ($task === 'department') {
        foreach ($departments as $department) {
            // Each required skill is one example, and the whole list together is another.
            $skills = array_map(static fn(string $skill): string => mentora_canonical_skill($skill, $vocabulary), $department['required']);
            foreach (count($skills) > 1 ? [...$skills, implode(', ', $skills)] : $skills as $text) {
                $examples[] = ['label' => $department['name'], 'text' => $text, 'source' => 'skill list', 'ref' => $department['name']];
            }
        }
        foreach ($source->placements() as $placement) {
            if (mentora_brain_find_department($departments, $placement['department']) && trim($placement['text']) !== '') {
                $examples[] = ['label' => $placement['department'], 'text' => $placement['text'], 'source' => 'placement', 'ref' => $placement['ref']];
            }
        }
        foreach (mentora_brain_taught('department') as $taught) {
            // Taught for a department that was renamed or removed since: skipped (shown by `data`).
            $department = mentora_brain_find_department($departments, $taught['label']);
            if ($department) {
                $examples[] = ['label' => $department['name'], 'text' => $taught['text'], 'source' => 'taught', 'ref' => $taught['id']];
            }
        }
        foreach ($examples as &$example) {
            $example['features'] = mentora_brain_text_features($example['text'], $vocabulary);
        }
        unset($example);
    } elseif ($task === 'chat') {
        $examples = mentora_brain_chat_examples(); // ai/brain/knowledge.php, not the database
    } elseif ($task === 'screening') {
        foreach ($source->decisions() as $decision) {
            if (in_array($decision['label'], MENTORA_BRAIN_SCREENING_LABELS, true)) {
                $examples[] = [
                    'label' => $decision['label'],
                    'features' => mentora_brain_screening_features($decision['candidate'], $vocabulary),
                    'text' => mb_substr(mentora_brain_candidate_text($decision['candidate']), 0, 200),
                    'source' => 'hr decision',
                    'ref' => $decision['ref'],
                ];
            }
        }
    }

    return array_values(array_filter($examples, static fn(array $e): bool => $e['features'] !== []));
}

/** Why a task can't train yet ('' when it can): too few examples of a label. */
function mentora_brain_not_ready(string $task, array $examples): string
{
    $counts = array_count_values(array_column($examples, 'label'));
    $minimum = MENTORA_BRAIN_MIN_PER_LABEL[$task] ?? 1;
    if ($task === 'screening') {
        $counts += array_fill_keys(MENTORA_BRAIN_SCREENING_LABELS, 0);
        $short = array_filter($counts, static fn(int $n): bool => $n < $minimum);
        if ($short) {
            $have = implode(', ', array_map(static fn($label, $n): string => $label . ' ' . $n, array_keys($counts), $counts));

            return "needs at least $minimum HR decisions of each kind (has $have). Every approve or decline in Screening teaches it.";
        }
    }
    if (count($counts) < 2) {
        return 'needs examples of at least 2 different labels (has ' . count($counts) . ').';
    }

    return '';
}

/**
 * Both methods trained and cross-checked on the same examples: [naive bayes model, network model or null].
 * Each model's ->check holds its cross-check. The network's epochs and word pieces are chosen once on all
 * examples and reused in every cross-check fold (training them again per fold would take far longer).
 */
function mentora_brain_candidates(string $task, array $examples): array
{
    $bayes = MentoraBrainModel::train($task, $examples);
    $bayes->check = mentora_brain_cross_check($task, $examples);
    if (!in_array($task, MENTORA_BRAIN_NETWORK_TASKS, true)) {
        return [$bayes, null];
    }
    $network = MentoraBrainNetwork::train($task, $examples);
    $epochs = (int) $network->training['epochs'];
    $tokenizer = $network->tokenizer;
    $network->check = mentora_brain_cross_check(
        $task,
        $examples,
        static fn(string $task, array $fold): MentoraBrainModel => MentoraBrainNetwork::train($task, $fold, $epochs, $tokenizer)
    );

    return [$bayes, $network];
}

/**
 * The model to keep: the one right more often on examples it didn't see; on a tie, the one with the lower log
 * loss (its percentages are more trustworthy). Both results are recorded in ->compared.
 */
function mentora_brain_pick(MentoraBrainModel $bayes, ?MentoraBrainModel $network): MentoraBrainModel
{
    if ($network === null) {
        return $bayes;
    }
    [$a, $b] = [$bayes->check, $network->check];
    $better = $b['correct'] > $a['correct'] || ($b['correct'] === $a['correct'] && $b['log_loss'] < $a['log_loss']);
    $kept = $better ? $network : $bayes;
    $kept->compared = [];
    foreach ([$bayes, $network] as $model) {
        $kept->compared[$model->algorithm()] = ['accuracy' => round((float) $model->check['accuracy'], 4), 'log_loss' => $model->check['log_loss']];
    }

    return $kept;
}

/** Train a task from its source, check it, and save it. Returns [model or null, message]. */
function mentora_brain_train(MentoraBrainSource $source, string $task): array
{
    $examples = mentora_brain_examples($source, $task);
    $problem = mentora_brain_not_ready($task, $examples);
    if ($problem !== '') {
        return [null, $problem];
    }
    $model = mentora_brain_pick(...mentora_brain_candidates($task, $examples));
    if (!$model->save(mentora_brain_model_file($task))) {
        return [null, 'could not write ' . mentora_brain_model_file($task) . '.'];
    }

    return [$model, ''];
}
