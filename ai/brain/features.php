<?php

/**
 * Mentora Brain, part 1: features. What the brain "sees" in an application.
 *
 * A model never reads raw text. It reads a list of features:
 *   skill:QuickBooks   a skill Mentora's skill dictionary (ai/skills.php) or a department recognises
 *   payroll            a plain word of the text (lowercase, no filler words)
 *   edu:bachelor       an engineered fact about the application (screening task only)
 *
 * Screening features are job-relevant only (skills, education, experience, how complete the
 * application is). Names, location, school, age and contact details are never features, so the
 * brain can't learn to prefer or avoid them.
 */

declare(strict_types=1);

require_once __DIR__ . '/../engine.php';
require_once __DIR__ . '/../skills.php';

/** Words that carry no meaning for routing an application. */
const MENTORA_BRAIN_STOPWORDS = [
    'a', 'an', 'and', 'or', 'the', 'of', 'to', 'in', 'on', 'for', 'with', 'by', 'at', 'from', 'as', 'is', 'are', 'was',
    'were', 'be', 'been', 'am', 'it', 'its', 'this', 'that', 'these', 'those', 'i', 'me', 'my', 'we', 'our', 'you', 'your',
    'he', 'she', 'they', 'their', 'have', 'has', 'had', 'do', 'does', 'did', 'can', 'could', 'will', 'would', 'should',
    'also', 'very', 'so', 'not', 'no', 'but', 'if', 'than', 'then', 'into', 'about', 'over', 'such', 'other', 'etc',
    'using', 'use', 'used', 'well', 'good', 'great', 'some', 'any', 'all', 'more', 'most', 'just', 'like', 'who', 'what',
    'skills', 'skill', 'experience', 'experienced', 'knowledge', 'years', 'year', 'yrs', 'work', 'worked', 'working',
];

/** Lowercase words of a text, without filler words, numbers and 1-letter words ("node.js" and "c++" stay whole). */
function mentora_brain_words(string $text): array
{
    static $stop = null;
    $stop ??= array_flip(MENTORA_BRAIN_STOPWORDS);
    preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}+#.\-]*/u', mb_strtolower($text), $matches);
    $words = [];
    foreach ($matches[0] as $word) {
        $word = rtrim($word, '.-');
        if (mb_strlen($word) >= 2 && !isset($stop[$word]) && !preg_match('/^\d+$/', $word)) {
            $words[] = $word;
        }
    }

    return $words;
}

/** Every skill the brain recognises: the skill dictionary plus each department's own required skills. */
function mentora_brain_vocabulary(array $departments): array
{
    $vocabulary = mentora_skill_dictionary();
    $known = array_change_key_case(array_fill_keys(array_keys($vocabulary), true));
    foreach ($departments as $department) {
        foreach ($department['required'] as $skill) {
            if (!isset($known[mb_strtolower($skill)])) {
                $vocabulary[$skill] = [mb_strtolower($skill)];
                $known[mb_strtolower($skill)] = true;
            }
        }
    }

    return $vocabulary;
}

/**
 * Features of free text (department task): each recognised skill counts twice (a skill says more
 * than a word), plus the plain words, so the brain can also learn words the dictionary doesn't know.
 */
function mentora_brain_text_features(string $text, array $vocabulary): array
{
    $features = [];
    foreach (mentora_detect_skills($text, $vocabulary) as $skill) {
        array_push($features, 'skill:' . $skill, 'skill:' . $skill);
    }

    return array_merge($features, mentora_brain_words($text));
}

/** The text of an application the department task reads: role, skills and resume. */
function mentora_brain_candidate_text(array $candidate): string
{
    return trim(implode("\n", [$candidate['role'] ?? '', $candidate['skills_text'] ?? '', $candidate['resume_text'] ?? '']));
}

/**
 * Features of an Employee VA application for the screening task: job-relevant facts only.
 * $candidate has the keys of mentora_ai_candidate() (ai/resume_review.php); missing keys count as empty.
 */
function mentora_brain_screening_features(array $candidate, array $vocabulary): array
{
    $text = mentora_brain_candidate_text($candidate);
    $skills = mentora_detect_skills($text, $vocabulary);
    $features = array_map(static fn(string $skill): string => 'skill:' . $skill, $skills);

    $education = (string) ($candidate['education'] ?? '');
    if ($education === '' && function_exists('mentora_ai_education_in_text')) {
        $education = mentora_ai_education_in_text($text);
    }
    $years = $candidate['experience_years'] ?? (function_exists('mentora_ai_years_in_text') ? mentora_ai_years_in_text($text) : 0);
    $years = (int) $years;
    $detail = mb_strlen(($candidate['skills_text'] ?? '') . ($candidate['resume_text'] ?? ''));
    $count = count($skills);

    $features[] = 'edu:' . ($education !== '' ? $education : 'not_stated');
    $features[] = 'exp:' . match (true) { $years <= 0 => 'none', $years <= 2 => '1-2', $years <= 4 => '3-4', default => '5+' };
    $features[] = 'skills:' . match (true) { $count === 0 => 'none', $count <= 2 => '1-2', $count <= 5 => '3-5', default => '6+' };
    $features[] = 'detail:' . ($detail >= 300 ? 'long' : ($detail >= 120 ? 'medium' : 'short'));
    $features[] = 'mode:' . (($candidate['mode'] ?? '') ?: 'form');
    $features[] = 'role:' . (($candidate['role_department'] ?? '') !== '' ? $candidate['role_department'] : 'general');
    if (!empty($candidate['has_resume'])) {
        $features[] = 'has:resume';
    }
    if (($candidate['portfolio_url'] ?? '') !== '') {
        $features[] = 'has:portfolio';
    }

    return $features;
}

/** A feature as people read it: skill:QuickBooks -> "skill QuickBooks", payroll -> "word “payroll”". */
function mentora_brain_feature_label(string $feature): string
{
    if (!str_contains($feature, ':')) {
        return 'word “' . $feature . '”';
    }
    [$kind, $value] = explode(':', $feature, 2);

    return match ($kind) {
        'skill' => 'skill ' . $value,
        'edu' => 'education ' . str_replace('_', ' ', $value),
        'exp' => 'experience ' . ($value === 'none' ? 'none stated' : $value . ' years'),
        'skills' => 'skills found ' . $value,
        'detail' => 'description ' . $value,
        'mode' => 'applied by ' . $value,
        'role' => 'role in ' . $value,
        'has' => 'has ' . $value,
        // Word pieces from the network's tokenizer: "▁bookkeep" starts a word, "ing" is inside one.
        'sub' => str_starts_with($value, '▁') ? 'word starting “' . substr($value, strlen('▁')) . '…”' : 'word piece “…' . $value . '”',
        default => $feature,
    };
}
