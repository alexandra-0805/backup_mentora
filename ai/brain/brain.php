<?php

/**
 * Mentora Brain, part 4: using it. Adds the trained brain's opinion to a resume review.
 *
 * The brain only advises. The rules engine (and the writing model, if one is set up) still decide
 * the score and category; the brain adds one or two sentences to the summary HR reads, e.g.
 *   "Mentora Brain (trained on 48 examples) also points to Arkiste (86%)."
 *   "Mentora Brain estimates a 71% chance HR approves, from 23 past HR decisions."
 * Nothing changes until a model is trained (php ai/shell.php -c "train all"), and if anything
 * goes wrong the review carries on without the brain.
 */

declare(strict_types=1);

require_once __DIR__ . '/data.php';

/** Below this confidence the brain stays quiet. */
const MENTORA_BRAIN_MIN_CONFIDENCE = 0.5;

/** The trained model of a task (cached per request), or null. */
function mentora_brain_model(string $task): ?MentoraBrainModel
{
    static $models = [];
    if (!array_key_exists($task, $models)) {
        $models[$task] = MentoraBrainModel::load(mentora_brain_model_file($task));
    }

    return $models[$task];
}

/**
 * Every task's state, for `status` in the shell and api/v1/brain.php:
 * [['task', 'description', 'trained' => bool, 'trained_at', 'examples', 'labels' => [...], 'check' => cross-check|null,
 *   'not_ready' => why it can't train yet, or null], ...]
 */
function mentora_brain_status_report(?MentoraBrainSource $source): array
{
    $report = [];
    foreach (MENTORA_BRAIN_TASKS as $task => $description) {
        $model = MentoraBrainModel::load(mentora_brain_model_file($task));
        $notReady = null;
        if ($source) {
            // Screening only needs the decision counts here, not every application's resume.
            $examples = $task === 'screening'
                ? array_map(static fn(string $label): array => ['label' => $label], $source->decisionLabels())
                : mentora_brain_examples($source, $task);
            $notReady = mentora_brain_not_ready($task, $examples) ?: null;
        }
        $report[] = [
            'task' => $task,
            'description' => $description,
            'trained' => $model !== null,
            'trained_at' => $model?->trainedAt,
            'examples' => $model?->examples ?? 0,
            'labels' => $model ? array_map('strval', array_keys($model->labels)) : [],
            'check' => $model?->check,
            'algorithm' => $model?->algorithm(),
            'compared' => $model?->compared,
            'not_ready' => $notReady,
        ];
    }

    return $report;
}

/**
 * The features of what to predict: free $text (department only) or an applicant's $candidate.
 * Skills the model learned are recognised even when $departments is empty (no database).
 */
function mentora_brain_input_features(MentoraBrainModel $model, array $departments, ?string $text, ?array $candidate): array
{
    if ($model->task === 'chat') {
        return mentora_brain_chat_features((string) $text);
    }
    $vocabulary = mentora_brain_vocabulary($departments);
    foreach (array_keys($model->vocabulary) as $feature) {
        $skill = str_starts_with((string) $feature, 'skill:') ? substr((string) $feature, 6) : '';
        if ($skill !== '' && !isset($vocabulary[$skill])) {
            $vocabulary[$skill] = [mb_strtolower($skill)];
        }
    }
    if ($candidate !== null) {
        return $model->task === 'screening'
            ? mentora_brain_screening_features($candidate, $vocabulary)
            : mentora_brain_text_features(mentora_brain_candidate_text($candidate), $vocabulary);
    }

    return mentora_brain_text_features((string) $text, $vocabulary);
}

/** Label for the engine column, e.g. "Mentora rules engine + Mentora Brain". */
function mentora_brain_engine_label(string $engine): string
{
    return str_contains($engine, 'Mentora Brain') ? $engine : $engine . ' + Mentora Brain';
}

/** Add the brain's opinion to a resume review result (ai/resume_review.php). */
function mentora_brain_annotate(PDO $pdo, array $candidate, array $result): array
{
    try {
        $department = mentora_brain_model('department');
        $screening = mentora_brain_model('screening');
        if (!$department && !$screening) {
            return $result;
        }
        $vocabulary = mentora_brain_vocabulary((new MentoraBrainDbSource($pdo))->departments());
        $notes = [];

        if ($department) {
            $features = mentora_brain_text_features(mentora_brain_candidate_text($candidate), $vocabulary);
            $guess = $department->knownFeatures($features) ? $department->predict($features) : [];
            $label = (string) array_key_first($guess);
            if ($guess && $guess[$label] >= MENTORA_BRAIN_MIN_CONFIDENCE) {
                $percent = mentora_brain_percent($guess[$label]);
                $notes[] = strcasecmp($label, (string) ($result['department_name'] ?? '')) === 0
                    ? "Mentora Brain (trained on {$department->examples} examples) also points to $label ($percent)."
                    : "Mentora Brain (trained on {$department->examples} examples) points to $label instead ($percent).";
            }
        }
        if ($screening) {
            $approve = $screening->predict(mentora_brain_screening_features($candidate, $vocabulary))['approved'] ?? null;
            if ($approve !== null) {
                $notes[] = 'Mentora Brain estimates a ' . mentora_brain_percent($approve) . ' chance HR approves, from '
                    . $screening->examples . ' past HR decisions.';
            }
        }
        if ($notes) {
            $result['summary'] = trim($result['summary'] . ' ' . implode(' ', $notes));
            $result['engine'] = mentora_brain_engine_label((string) $result['engine']);
        }
    } catch (Throwable $exception) {
        error_log('Mentora Brain: ' . $exception->getMessage());
    }

    return $result;
}
