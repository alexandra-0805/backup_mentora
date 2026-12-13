<?php

/**
 * Mentora Brain, part 2: the model. A multinomial Naive Bayes classifier in plain PHP.
 *
 * Training counts how often each feature appears with each label (department, HR decision).
 * Predicting adds up, for each label, how likely the application's features are under that label
 * (in logarithms, with +1 smoothing so an unseen feature never zeroes a label), and turns the
 * totals into percentages. It trains in milliseconds, needs no GPU or internet, and every answer
 * can be explained: the features that pushed the most toward the winning label.
 *
 * A trained model is saved as JSON in ai/models/<task>.brain.json (not web-reachable, not in git).
 */

declare(strict_types=1);

/**
 * Smoothing per task (default 1). The chat task has ~20 topics with only a few short example questions
 * each, so +1 for every known word would drown the few words that matter; a small value keeps them sharp.
 */
const MENTORA_BRAIN_ALPHA = ['chat' => 0.1];

class MentoraBrainModel
{
    /** label => ['docs' => examples, 'total' => feature count, 'counts' => [feature => count]] */
    public array $labels = [];
    /** feature => true: every feature seen in training */
    public array $vocabulary = [];
    public int $examples = 0;
    public string $trainedAt = '';
    /** Result of mentora_brain_cross_check() at training time, if run. */
    public ?array $check = null;
    /** Where the examples came from: source => count */
    public array $sources = [];
    /** Cross-checks of the methods tried when it was trained (data.php): method => [accuracy, log_loss], or null. */
    public ?array $compared = null;

    public function __construct(public string $task, public float $alpha = 1.0)
    {
    }

    /** The learning method, for people ("naive bayes" here; network.php is the other). */
    public function algorithm(): string
    {
        return "naive bayes";
    }

    /** @param array<int, array{label: string, features: string[]}> $examples */
    public static function train(string $task, array $examples): self
    {
        $model = new self($task, MENTORA_BRAIN_ALPHA[$task] ?? 1.0);
        foreach ($examples as $example) {
            $label = $example['label'];
            $model->labels[$label] ??= ['docs' => 0, 'total' => 0, 'counts' => []];
            $model->labels[$label]['docs']++;
            foreach ($example['features'] as $feature) {
                $model->labels[$label]['counts'][$feature] = ($model->labels[$label]['counts'][$feature] ?? 0) + 1;
                $model->labels[$label]['total']++;
                $model->vocabulary[$feature] = true;
            }
            $model->examples++;
            if (isset($example['source'])) {
                $model->sources[$example['source']] = ($model->sources[$example['source']] ?? 0) + 1;
            }
        }
        ksort($model->labels);
        $model->trainedAt = date('Y-m-d H:i');

        return $model;
    }

    /** log P(feature | label) with add-alpha smoothing. */
    private function logLikelihood(string $label, string $feature): float
    {
        $data = $this->labels[$label];

        return log((($data['counts'][$feature] ?? 0) + $this->alpha) / ($data['total'] + $this->alpha * max(1, count($this->vocabulary))));
    }

    /** Only the features the model has seen (unknown ones say nothing about any label). */
    public function knownFeatures(array $features): array
    {
        return array_values(array_filter($features, fn(string $feature): bool => isset($this->vocabulary[$feature])));
    }

    /** label => probability (0-1), most likely first. */
    public function predict(array $features): array
    {
        $scores = [];
        foreach ($this->labels as $label => $data) {
            $score = log($data['docs'] / max(1, $this->examples));
            foreach ($this->knownFeatures($features) as $feature) {
                $score += $this->logLikelihood((string) $label, $feature);
            }
            $scores[(string) $label] = $score;
        }
        if (!$scores) {
            return [];
        }
        // Softmax, shifted by the top score so exp() never overflows.
        $top = max($scores);
        $sum = 0.0;
        foreach ($scores as $label => $score) {
            $scores[$label] = exp($score - $top);
            $sum += $scores[$label];
        }
        foreach ($scores as $label => $score) {
            $scores[$label] = $score / $sum;
        }
        arsort($scores);

        return $scores;
    }

    /**
     * Why $label won: each known feature's pull toward it compared with the runner-up label
     * (log-likelihood ratio; positive = pushed toward $label). [feature => weight], strongest first.
     */
    public function explain(array $features, string $label, ?string $against = null, int $limit = 8): array
    {
        $against ??= array_values(array_diff(array_keys($this->predict($features)), [$label]))[0] ?? null;
        $weights = [];
        foreach (array_unique($this->knownFeatures($features)) as $feature) {
            $weights[$feature] = $this->logLikelihood($label, $feature) - ($against !== null ? $this->logLikelihood($against, $feature) : 0.0);
        }
        arsort($weights);

        return array_slice($weights, 0, $limit, true);
    }

    public function toArray(): array
    {
        return [
            'format' => 'mentora-brain/1',
            'task' => $this->task,
            'algorithm' => 'multinomial naive bayes',
            'alpha' => $this->alpha,
            'trained_at' => $this->trainedAt,
            'examples' => $this->examples,
            'sources' => $this->sources,
            'check' => $this->check,
            'compared' => $this->compared,
            'labels' => $this->labels,
        ];
    }

    public static function fromArray(array $data): ?self
    {
        if (($data['format'] ?? '') !== 'mentora-brain/1' || !is_array($data['labels'] ?? null)) {
            return null;
        }
        $model = new self((string) $data['task'], (float) ($data['alpha'] ?? 1.0));
        $model->labels = $data['labels'];
        $model->examples = (int) ($data['examples'] ?? 0);
        $model->trainedAt = (string) ($data['trained_at'] ?? '');
        $model->sources = (array) ($data['sources'] ?? []);
        $model->check = is_array($data['check'] ?? null) ? $data['check'] : null;
        $model->compared = is_array($data['compared'] ?? null) ? $data['compared'] : null;
        foreach ($model->labels as $labelData) {
            foreach (array_keys($labelData['counts'] ?? []) as $feature) {
                $model->vocabulary[(string) $feature] = true;
            }
        }

        return $model;
    }

    public function save(string $file): bool
    {
        $json = json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json !== false && file_put_contents($file, $json, LOCK_EX) !== false;
    }

    public static function load(string $file): ?self
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return null;
        }
        // mentora-brain/2 is the embedding network (network.php); /1 is Naive Bayes.
        if (($data['format'] ?? '') === 'mentora-brain/2') {
            require_once __DIR__ . '/network.php';

            return MentoraBrainNetwork::fromArray($data);
        }

        return self::fromArray($data);
    }
}

/**
 * A probability for people: "73%". Naive Bayes is overconfident, so it never claims certainty:
 * above 99% shows ">99%", below 1% shows "<1%".
 */
function mentora_brain_percent(float $probability): string
{
    return match (true) {
        $probability > 0.99 => '>99%',
        $probability < 0.01 => '<1%',
        default => round($probability * 100) . '%',
    };
}

/**
 * How well a task can be learned from these examples: train on all but a slice, predict the slice,
 * repeat until every example was predicted once (leave-one-out up to 10 examples, 10 slices above: the
 * embedding network is trained once per slice, so more slices would make training too slow).
 * Returns accuracy, the "always guess the most common label" baseline, the most common mistakes, and the log
 * loss: the average of -log(probability given to the right label). Lower is better; it punishes being sure and
 * wrong, so it shows which method's percentages can be trusted.
 * $trainer: how to train on a fold (default: Naive Bayes); data.php passes the embedding network's.
 */
/** Slices of a cross-check (leave-one-out below this many examples). */
const MENTORA_BRAIN_FOLDS = 10;

function mentora_brain_cross_check(string $task, array $examples, ?callable $trainer = null): array
{
    $trainer ??= static fn(string $task, array $examples): MentoraBrainModel => MentoraBrainModel::train($task, $examples);
    $count = count($examples);
    // A fixed shuffle (by position hash), so the same data always gives the same result.
    $order = range(0, $count - 1);
    usort($order, static fn(int $a, int $b): int => crc32('m' . $a) <=> crc32('m' . $b));
    $folds = min($count, MENTORA_BRAIN_FOLDS);

    $correct = 0;
    $loss = 0.0;
    $mistakes = [];
    for ($fold = 0; $fold < $folds; $fold++) {
        $train = [];
        $test = [];
        foreach ($order as $position => $index) {
            if ($position % $folds === $fold) {
                $test[] = $examples[$index];
            } else {
                $train[] = $examples[$index];
            }
        }
        $model = $trainer($task, $train);
        foreach ($test as $example) {
            $probabilities = $model->predict($example['features']);
            $loss -= log(max(1e-6, (float) ($probabilities[$example['label']] ?? 0.0)));
            $guess = (string) (array_key_first($probabilities) ?? '');
            if ($guess === $example['label']) {
                $correct++;
            } else {
                $key = $example['label'] . ' → ' . ($guess !== '' ? $guess : '(nothing)');
                $mistakes[$key] = ($mistakes[$key] ?? 0) + 1;
            }
        }
    }
    $perLabel = array_count_values(array_column($examples, 'label'));
    arsort($mistakes);

    return [
        'examples' => $count,
        'method' => $folds === $count ? 'leave-one-out' : $folds . '-fold',
        'correct' => $correct,
        'accuracy' => $count ? $correct / $count : 0.0,
        'baseline' => $count ? max($perLabel) / $count : 0.0,
        'log_loss' => $count ? round($loss / $count, 4) : 0.0,
        'mistakes' => array_slice($mistakes, 0, 5, true),
    ];
}
