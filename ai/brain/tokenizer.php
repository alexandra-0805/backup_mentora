<?php

/**
 * Mentora Brain: a byte-pair encoding (BPE) tokenizer, after chapter 2 of "Build a Large Language Model
 * (From Scratch)" (Sebastian Raschka, https://github.com/rasbt/LLMs-from-scratch).
 *
 * It learns word pieces from Mentora's own text: it starts from single letters and repeatedly glues the most
 * frequent neighbouring pair into one piece ("e"+"r" -> "er", "▁m"+"ark" -> "▁mark", ...). A word is then
 * split into the pieces it learned, so related words share pieces. Learned from Mentora's text:
 *   marketing   -> ▁market ing           bookkeeping -> ▁b ook k eep ing
 *   scheduling  -> ▁sch ed ul ing        bookkeeper  -> ▁b ook k eep er
 * ("▁" marks the start of a word.) The embedding network (network.php) reads these pieces next to whole
 * words, so a word it never saw in training can still mean something through its pieces.
 *
 * GPT-2 works on bytes and learns 50,000 merges from web text; Mentora's works on letters (UTF-8 safe) and
 * learns a few hundred from its own lessons, chatbot answers, skill dictionary and training examples.
 */

declare(strict_types=1);

final class MentoraBrainTokenizer
{
    /** The start-of-word marker, as in SentencePiece. */
    public const START = '▁';
    /** Pieces glued together in one pair key: "left\x1Fright". */
    private const JOIN = "\x1F";

    /** "left\x1Fright" => rank (the order they were learned; lower merges first). */
    public array $merges = [];
    /** word => pieces, so repeated words are split once. */
    private array $cache = [];

    /**
     * Learn up to $maxMerges merges from word counts (word => how often it appears). A pair seen fewer than
     * $minCount times isn't merged: it would only memorise rare words.
     */
    public static function train(array $wordCounts, int $maxMerges = 400, int $minCount = 3): self
    {
        $tokenizer = new self();
        $words = [];
        foreach ($wordCounts as $word => $count) {
            $word = (string) $word;
            if (mb_strlen($word) >= 2 && $count > 0) {
                $words[] = [self::letters($word), (int) $count];
            }
        }
        for ($rank = 0; $rank < $maxMerges; $rank++) {
            $pairs = [];
            foreach ($words as [$symbols, $count]) {
                for ($i = 0, $last = count($symbols) - 1; $i < $last; $i++) {
                    $key = $symbols[$i] . self::JOIN . $symbols[$i + 1];
                    $pairs[$key] = ($pairs[$key] ?? 0) + $count;
                }
            }
            // The most frequent pair; ties go to the alphabetically first, so training is repeatable.
            $best = null;
            $bestCount = 0;
            foreach ($pairs as $key => $count) {
                if ($count > $bestCount || ($count === $bestCount && strcmp((string) $key, (string) $best) < 0)) {
                    [$best, $bestCount] = [(string) $key, $count];
                }
            }
            if ($best === null || $bestCount < $minCount) {
                break;
            }
            $tokenizer->merges[$best] = $rank;
            [$left, $right] = explode(self::JOIN, $best, 2);
            foreach ($words as $index => [$symbols, $count]) {
                $words[$index][0] = self::glue($symbols, $left, $right);
            }
        }

        return $tokenizer;
    }

    /** The word's pieces, e.g. "bookkeeping" -> ["▁bookkeep", "ing"]. */
    public function pieces(string $word): array
    {
        if (isset($this->cache[$word])) {
            return $this->cache[$word];
        }
        $symbols = self::letters($word);
        // Apply the learned merges in the order they were learned (lowest rank first), as GPT-2's BPE does.
        while (count($symbols) > 1) {
            $bestRank = null;
            $bestPair = null;
            for ($i = 0, $last = count($symbols) - 1; $i < $last; $i++) {
                $rank = $this->merges[$symbols[$i] . self::JOIN . $symbols[$i + 1]] ?? null;
                if ($rank !== null && ($bestRank === null || $rank < $bestRank)) {
                    [$bestRank, $bestPair] = [$rank, [$symbols[$i], $symbols[$i + 1]]];
                }
            }
            if ($bestPair === null) {
                break;
            }
            $symbols = self::glue($symbols, $bestPair[0], $bestPair[1]);
        }
        if (count($this->cache) < 5000) {
            $this->cache[$word] = $symbols;
        }

        return $symbols;
    }

    /** The merges as a list of [left, right] pairs in the order learned (how they're saved). */
    public function toList(): array
    {
        $list = [];
        foreach ($this->merges as $key => $rank) {
            $list[$rank] = explode(self::JOIN, (string) $key, 2);
        }
        ksort($list);

        return array_values($list);
    }

    public static function fromList(array $list): self
    {
        $tokenizer = new self();
        foreach (array_values($list) as $rank => $pair) {
            if (is_array($pair) && count($pair) === 2) {
                $tokenizer->merges[$pair[0] . self::JOIN . $pair[1]] = $rank;
            }
        }

        return $tokenizer;
    }

    /** A word as single letters, the first one marked as the start of a word. */
    private static function letters(string $word): array
    {
        $letters = mb_str_split($word);
        $letters[0] = self::START . $letters[0];

        return $letters;
    }

    /** Every left+right neighbour pair in $symbols glued into one piece. */
    private static function glue(array $symbols, string $left, string $right): array
    {
        $out = [];
        for ($i = 0, $count = count($symbols); $i < $count; $i++) {
            if ($i + 1 < $count && $symbols[$i] === $left && $symbols[$i + 1] === $right) {
                $out[] = $left . $right;
                $i++;
            } else {
                $out[] = $symbols[$i];
            }
        }

        return $out;
    }
}

/**
 * Word counts the tokenizer learns from: Mentora's own public text (training lessons, chatbot answers and
 * questions, the skill dictionary) plus the words of the task's training examples. No applicant's name or
 * contact details are features, so none end up here either.
 */
function mentora_brain_tokenizer_words(array $examples): array
{
    $texts = [];
    foreach ($examples as $example) {
        $texts[] = (string) ($example['text'] ?? '');
    }
    foreach (mentora_skill_dictionary() as $skill => $aliases) {
        $texts[] = $skill . ' ' . implode(' ', (array) $aliases);
    }
    $knowledge = mentora_brain_knowledge();
    foreach ($knowledge['topics'] as $topic) {
        $texts[] = $topic['title'] . ' ' . implode(' ', $topic['questions']) . ' ' . ($topic['answer'] ?? '');
    }
    $content = __DIR__ . '/../../includes/training_content.php';
    if (is_file($content)) {
        require_once $content;
        // Every module of both pathways (includes/workflow.php); this list only when that isn't loaded (tests).
        $keys = function_exists('mentora_training_modules')
            ? array_unique([...array_keys(mentora_training_modules('internship')), ...array_keys(mentora_training_modules('employee_va'))])
            : ['welcome', 'remote_work', 'account_optimization', 'linkedin_profile', 'workspace_files', 'client_basics', 'data_privacy',
                'support_simulation', 'policies', 'va_workflow', 'client_standards', 'security', 'handoff'];
        foreach ($keys as $key) {
            $module = function_exists('mentora_module_content') ? mentora_module_content($key) : null;
            foreach ($module['lessons'] ?? [] as [$title, $intro, $points, $tip]) {
                $texts[] = $title . ' ' . $intro . ' ' . implode(' ', $points) . ' ' . $tip;
            }
        }
    }
    $counts = [];
    foreach ($texts as $text) {
        foreach (mentora_brain_words($text) as $word) {
            $counts[$word] = ($counts[$word] ?? 0) + 1;
        }
    }

    return $counts;
}
