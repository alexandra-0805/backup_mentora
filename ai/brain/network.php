<?php

/**
 * Mentora Brain: the embedding network, after "Build a Large Language Model (From Scratch)" (Sebastian
 * Raschka, https://github.com/rasbt/LLMs-from-scratch), in plain PHP: no GPU, no libraries, no internet.
 *
 *   tokens      the application's skills and words, plus their word pieces from the BPE tokenizer (ch. 2)
 *   embeddings  each token becomes a vector of MENTORA_NET_DIM numbers it learned (the token embedding
 *               layer of ch. 2 and 4)
 *   pooling     the vectors are averaged into one vector for the whole text. The book's GPT puts
 *               transformer blocks with attention (ch. 3-4) here; with tens of examples instead of
 *               millions they would only memorise, so Mentora averages instead
 *   output head a linear layer gives one score per label, and softmax turns the scores into
 *               probabilities: the classification head of ch. 6
 *   training    cross-entropy loss, mini-batches, AdamW, learning-rate warmup then cosine decay, gradient
 *               clipping (ch. 5 and appendix D), and a validation split to choose how many epochs to train
 *
 * Because there's no nonlinearity between the averaged embeddings and the head, every answer can be split
 * exactly into what each token added to it, so `explain` still works.
 *
 * data.php trains this network next to the Naive Bayes model (model.php), cross-checks both on examples
 * they didn't see, and keeps the one that is right more often.
 */

declare(strict_types=1);

require_once __DIR__ . '/model.php';
require_once __DIR__ . '/tokenizer.php';

/** Numbers per token embedding. */
const MENTORA_NET_DIM = 16;
/** Training settings (the book's names): peak learning rate, AdamW betas and weight decay, gradient clip. */
const MENTORA_NET_LR = 0.1;
const MENTORA_NET_MIN_LR = 0.01;
const MENTORA_NET_WARMUP = 0.1;     // share of the steps spent warming up the learning rate
const MENTORA_NET_BETA1 = 0.9;
const MENTORA_NET_BETA2 = 0.999;
const MENTORA_NET_WEIGHT_DECAY = 0.3;  // strong: with tens of examples it would otherwise memorise them and be too sure
const MENTORA_NET_CLIP = 1.0;       // largest gradient norm per step
const MENTORA_NET_BATCH = 8;
/** Epochs: the most tried on the validation split, and the number used when there's too little data to split. */
const MENTORA_NET_MAX_EPOCHS = 60;
const MENTORA_NET_DEFAULT_EPOCHS = 20;
/**
 * Fewest examples before a validation split chooses the epochs (a fifth of them is held back). Below this the
 * held-back part is too small to trust (tried on 64 department examples: it chose 7 epochs and lost to 20).
 */
const MENTORA_NET_MIN_FOR_VALIDATION = 100;
/** Word pieces are added for words this long or longer. */
const MENTORA_NET_PIECE_MIN_LENGTH = 5;
/**
 * Shortest word piece used (letters, without the start-of-word mark). Shorter pieces ("es", "op", "l") are in
 * almost every word, so they only add noise: on the test data, "shopify liquid themes" scored 96% Web
 * Development from those alone.
 */
const MENTORA_NET_PIECE_MIN_LETTERS = 4;

class MentoraBrainNetwork extends MentoraBrainModel
{
    /** token => float[MENTORA_NET_DIM] */
    public array $embeddings = [];
    /** label => float[MENTORA_NET_DIM] (the output head) */
    public array $head = [];
    /** label => float */
    public array $bias = [];
    public ?MentoraBrainTokenizer $tokenizer = null;
    /** Epochs trained, and what the validation split showed: ['epochs', 'chosen_by', 'validation_loss' => [...]] */
    public array $training = [];

    /** xorshift32 state: training is repeatable (the same data always gives the same model). */
    private int $random = 2463534242;

    public function algorithm(): string
    {
        return 'embedding network';
    }

    /**
     * Train on $examples. $epochs: fixed (cross-check folds), or null to choose it on a validation split.
     * $tokenizer: word pieces to use (learned from the examples and Mentora's own text when null).
     */
    public static function train(string $task, array $examples, ?int $epochs = null, ?MentoraBrainTokenizer $tokenizer = null): self
    {
        $tokenizer ??= self::needsPieces($examples) ? MentoraBrainTokenizer::train(mentora_brain_tokenizer_words($examples)) : null;
        $validation = null;
        if ($epochs === null) {
            if (count($examples) >= MENTORA_NET_MIN_FOR_VALIDATION) {
                // Hold back every fifth example (in a fixed shuffle), watch its loss after each epoch, and
                // keep the epoch count where it was lowest: past that, the network starts memorising.
                [$train, $held] = self::split($examples);
                $trial = self::fit($task, $train, MENTORA_NET_MAX_EPOCHS, $tokenizer, $held);
                $losses = $trial->training['validation_loss'];
                $epochs = (int) array_search(min($losses), $losses, true) + 1;
                $validation = ['chosen_by' => 'validation split (' . count($held) . ' examples held back)', 'validation_loss' => $losses];
            } else {
                $epochs = MENTORA_NET_DEFAULT_EPOCHS;
                $validation = ['chosen_by' => 'default (too few examples to hold some back)', 'validation_loss' => []];
            }
        }
        $network = self::fit($task, $examples, $epochs, $tokenizer);
        if ($validation !== null) {
            $network->training = ['epochs' => $epochs] + $validation;
        }

        return $network;
    }

    /** One training run of $epochs on $examples; with $held, its loss is recorded after every epoch. */
    private static function fit(string $task, array $examples, int $epochs, ?MentoraBrainTokenizer $tokenizer, ?array $held = null): self
    {
        $network = new self($task);
        $network->tokenizer = $tokenizer;
        $network->trainedAt = date('Y-m-d H:i');
        $rows = [];
        foreach ($examples as $example) {
            $label = (string) $example['label'];
            $network->labels[$label] ??= ['docs' => 0];
            $network->labels[$label]['docs']++;
            $network->examples++;
            if (isset($example['source'])) {
                $network->sources[$example['source']] = ($network->sources[$example['source']] ?? 0) + 1;
            }
            $tokens = $network->tokens($example['features']);
            foreach ($tokens as $token) {
                $network->embeddings[$token] ??= self::initialVector($token);
            }
            $rows[] = [$tokens, $label];
        }
        ksort($network->labels);
        foreach (array_keys($network->labels) as $label) {
            $network->head[(string) $label] = array_fill(0, MENTORA_NET_DIM, 0.0);
            $network->bias[(string) $label] = log($network->labels[$label]['docs'] / max(1, $network->examples)); // start from the label shares
        }
        $network->vocabulary = array_fill_keys(array_keys($network->embeddings), true);

        $labels = array_map('strval', array_keys($network->labels));
        $steps = max(1, $epochs * (int) ceil(count($rows) / MENTORA_NET_BATCH));
        $warmup = max(1, (int) round($steps * MENTORA_NET_WARMUP));
        $moments = ['e' => [], 'h' => [], 'b' => []]; // AdamW's running averages [m, v], per parameter row
        $step = 0;
        $losses = [];
        for ($epoch = 0; $epoch < $epochs; $epoch++) {
            $order = range(0, count($rows) - 1);
            $network->shuffle($order);
            foreach (array_chunk($order, MENTORA_NET_BATCH) as $batch) {
                $step++;
                // Learning rate: linear warmup, then cosine decay to MENTORA_NET_MIN_LR (appendix D).
                $lr = $step <= $warmup
                    ? MENTORA_NET_LR * $step / $warmup
                    : MENTORA_NET_MIN_LR + 0.5 * (MENTORA_NET_LR - MENTORA_NET_MIN_LR) * (1 + cos(M_PI * ($step - $warmup) / max(1, $steps - $warmup)));
                $network->step($batch, $rows, $labels, $lr, $step, $moments);
            }
            if ($held !== null) {
                $losses[] = round($network->loss($held), 4);
            }
        }
        if ($held !== null) {
            $network->training = ['epochs' => $epochs, 'validation_loss' => $losses];
        }

        return $network;
    }

    /** One mini-batch: forward pass, cross-entropy gradients, clipping, then an AdamW update. */
    private function step(array $batch, array $rows, array $labels, float $lr, int $step, array &$moments): void
    {
        $gradHead = [];
        $gradBias = [];
        $gradEmbed = [];
        $size = count($batch);
        foreach ($batch as $index) {
            [$tokens, $label] = $rows[$index];
            [$probabilities, $pooled] = $this->forward($tokens);
            $count = max(1, count($tokens));
            $back = array_fill(0, MENTORA_NET_DIM, 0.0); // gradient reaching the averaged embedding
            foreach ($labels as $name) {
                // Softmax + cross-entropy: the gradient of a label's score is (probability - 1 if it's the right label).
                $delta = ($probabilities[$name] - ($name === $label ? 1.0 : 0.0)) / $size;
                $gradBias[$name] = ($gradBias[$name] ?? 0.0) + $delta;
                $gradHead[$name] ??= array_fill(0, MENTORA_NET_DIM, 0.0);
                for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
                    $gradHead[$name][$d] += $delta * $pooled[$d];
                    $back[$d] += $delta * $this->head[$name][$d];
                }
            }
            foreach ($tokens as $token) {
                $gradEmbed[$token] ??= array_fill(0, MENTORA_NET_DIM, 0.0);
                for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
                    $gradEmbed[$token][$d] += $back[$d] / $count;
                }
            }
        }

        // Gradient clipping: scale the whole step down when its norm is over MENTORA_NET_CLIP.
        $norm = 0.0;
        foreach ([$gradHead, $gradEmbed] as $group) {
            foreach ($group as $row) {
                foreach ($row as $value) {
                    $norm += $value * $value;
                }
            }
        }
        foreach ($gradBias as $value) {
            $norm += $value * $value;
        }
        $scale = ($norm = sqrt($norm)) > MENTORA_NET_CLIP ? MENTORA_NET_CLIP / $norm : 1.0;

        // AdamW's bias corrections depend only on the step, so they're worked out once per step.
        $corrections = [1 - MENTORA_NET_BETA1 ** $step, 1 - MENTORA_NET_BETA2 ** $step];
        foreach ($gradHead as $name => $row) {
            $this->head[$name] = self::adamw($this->head[$name], $row, $scale, $lr, $corrections, $moments['h'][$name], true);
        }
        foreach ($gradBias as $name => $value) {
            $this->bias[$name] = self::adamw([$this->bias[$name]], [$value], $scale, $lr, $corrections, $moments['b'][$name], false)[0];
        }
        // Only the tokens in this batch are updated (like PyTorch's sparse embeddings), which keeps it fast.
        foreach ($gradEmbed as $token => $row) {
            $this->embeddings[$token] = self::adamw($this->embeddings[$token], $row, $scale, $lr, $corrections, $moments['e'][$token], true);
        }
    }

    /** AdamW (decoupled weight decay) on one row of parameters; $moment holds its running [m, v]. */
    private static function adamw(array $params, array $grads, float $scale, float $lr, array $corrections, ?array &$moment, bool $decay): array
    {
        $moment ??= [array_fill(0, count($params), 0.0), array_fill(0, count($params), 0.0)];
        [$m, $v] = $moment;
        [$correction1, $correction2] = $corrections;
        $decayRate = $decay ? MENTORA_NET_WEIGHT_DECAY : 0.0;
        [$beta1, $beta2] = [MENTORA_NET_BETA1, MENTORA_NET_BETA2];
        foreach ($params as $i => $value) {
            $grad = $grads[$i] * $scale;
            $m[$i] = $beta1 * $m[$i] + (1 - $beta1) * $grad;
            $v[$i] = $beta2 * $v[$i] + (1 - $beta2) * $grad * $grad;
            $params[$i] = $value - $lr * (($m[$i] / $correction1) / (sqrt($v[$i] / $correction2) + 1e-8) + $decayRate * $value);
        }
        $moment = [$m, $v];

        return $params;
    }

    /** [label => probability, averaged embedding] for known tokens. */
    private function forward(array $tokens): array
    {
        $pooled = array_fill(0, MENTORA_NET_DIM, 0.0);
        $count = count($tokens);
        foreach ($tokens as $token) {
            for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
                $pooled[$d] += $this->embeddings[$token][$d] / $count;
            }
        }
        $scores = [];
        foreach ($this->head as $label => $weights) {
            $score = $this->bias[$label];
            for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
                $score += $weights[$d] * $pooled[$d];
            }
            $scores[(string) $label] = $score;
        }

        return [self::softmax($scores), $pooled];
    }

    /** Average cross-entropy on examples (lower is better). */
    private function loss(array $examples): float
    {
        $total = 0.0;
        foreach ($examples as $example) {
            $total -= log(max(1e-9, $this->predict($example['features'])[(string) $example['label']] ?? 0.0));
        }

        return $examples ? $total / count($examples) : 0.0;
    }

    /** The tokens of a feature list: each feature, plus the word pieces of longer plain words. */
    public function tokens(array $features): array
    {
        $tokens = [];
        foreach ($features as $feature) {
            $feature = (string) $feature;
            $tokens[] = $feature;
            if ($this->tokenizer && !str_contains($feature, ':') && mb_strlen($feature) >= MENTORA_NET_PIECE_MIN_LENGTH) {
                $pieces = $this->tokenizer->pieces($feature);
                if (count($pieces) > 1) {
                    foreach ($pieces as $piece) {
                        $letters = str_starts_with($piece, MentoraBrainTokenizer::START) ? substr($piece, strlen(MentoraBrainTokenizer::START)) : $piece;
                        if (mb_strlen($letters) >= MENTORA_NET_PIECE_MIN_LETTERS) {
                            $tokens[] = 'sub:' . $piece;
                        }
                    }
                }
            }
        }

        return $tokens;
    }

    /** Tokens the network has an embedding for. */
    private function knownTokens(array $features): array
    {
        return array_values(array_filter($this->tokens($features), fn(string $token): bool => isset($this->embeddings[$token])));
    }

    /** A feature is familiar when the network knows it or one of its word pieces. */
    public function knownFeatures(array $features): array
    {
        return array_values(array_filter($features, fn($feature): bool => $this->knownTokens([(string) $feature]) !== []));
    }

    public function predict(array $features): array
    {
        if (!$this->head) {
            return [];
        }
        $tokens = $this->knownTokens($features);
        if (!$tokens) {
            $scores = $this->bias; // nothing familiar: only the label shares
            $probabilities = self::softmax(array_combine(array_map('strval', array_keys($scores)), array_values($scores)));
        } else {
            [$probabilities] = $this->forward($tokens);
        }
        arsort($probabilities);

        return $probabilities;
    }

    /**
     * Each token's exact share of $label's lead over $against: (its embedding · (head[label] - head[against]))
     * divided by the number of tokens. [token => weight], strongest first.
     */
    public function explain(array $features, string $label, ?string $against = null, int $limit = 8): array
    {
        $tokens = $this->knownTokens($features);
        if (!$tokens || !isset($this->head[$label])) {
            return [];
        }
        $against ??= array_values(array_diff(array_keys($this->predict($features)), [$label]))[0] ?? null;
        $direction = $this->head[$label];
        if ($against !== null && isset($this->head[$against])) {
            for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
                $direction[$d] -= $this->head[$against][$d];
            }
        }
        $weights = [];
        $count = count($tokens);
        foreach ($tokens as $token) {
            $share = 0.0;
            for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
                $share += $this->embeddings[$token][$d] * $direction[$d];
            }
            $weights[$token] = ($weights[$token] ?? 0.0) + $share / $count;
        }
        arsort($weights);

        return array_slice($weights, 0, $limit, true);
    }

    public function toArray(): array
    {
        $round = static fn(array $row): array => array_map(static fn(float $v): float => round($v, 5), $row);

        return [
            'format' => 'mentora-brain/2',
            'task' => $this->task,
            'algorithm' => $this->algorithm(),
            'dim' => MENTORA_NET_DIM,
            'trained_at' => $this->trainedAt,
            'examples' => $this->examples,
            'sources' => $this->sources,
            'check' => $this->check,
            'compared' => $this->compared,
            'training' => $this->training,
            'labels' => $this->labels,
            'bias' => array_map(static fn(float $v): float => round($v, 5), $this->bias),
            'head' => array_map($round, $this->head),
            'tokenizer' => $this->tokenizer?->toList(),
            'embeddings' => array_map($round, $this->embeddings),
        ];
    }

    public static function fromArray(array $data): ?self
    {
        if (($data['format'] ?? '') !== 'mentora-brain/2' || (int) ($data['dim'] ?? 0) !== MENTORA_NET_DIM || !is_array($data['head'] ?? null)) {
            return null;
        }
        $network = new self((string) $data['task']);
        $network->trainedAt = (string) ($data['trained_at'] ?? '');
        $network->examples = (int) ($data['examples'] ?? 0);
        $network->sources = (array) ($data['sources'] ?? []);
        $network->check = is_array($data['check'] ?? null) ? $data['check'] : null;
        $network->compared = is_array($data['compared'] ?? null) ? $data['compared'] : null;
        $network->training = (array) ($data['training'] ?? []);
        $network->labels = (array) ($data['labels'] ?? []);
        $toFloats = static fn(array $row): array => array_map('floatval', array_values($row));
        foreach ((array) $data['head'] as $label => $row) {
            $network->head[(string) $label] = $toFloats((array) $row);
            $network->bias[(string) $label] = (float) ($data['bias'][$label] ?? 0.0);
        }
        foreach ((array) ($data['embeddings'] ?? []) as $token => $row) {
            $network->embeddings[(string) $token] = $toFloats((array) $row);
        }
        $network->vocabulary = array_fill_keys(array_map('strval', array_keys($network->embeddings)), true);
        $network->tokenizer = is_array($data['tokenizer'] ?? null) ? MentoraBrainTokenizer::fromList($data['tokenizer']) : null;

        return $network;
    }

    /** Whether any example has plain words (word pieces only help with those; screening has none). */
    private static function needsPieces(array $examples): bool
    {
        foreach ($examples as $example) {
            foreach ($example['features'] as $feature) {
                if (!str_contains((string) $feature, ':')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** [training examples, held-back examples]: every fifth of a fixed shuffle is held back. */
    private static function split(array $examples): array
    {
        $order = array_keys($examples);
        usort($order, static fn(int $a, int $b): int => crc32('v' . $a) <=> crc32('v' . $b));
        $train = [];
        $held = [];
        foreach ($order as $position => $index) {
            if ($position % 5 === 4) {
                $held[] = $examples[$index];
            } else {
                $train[] = $examples[$index];
            }
        }

        return [$train, $held];
    }

    /** A token's starting vector: small random numbers, the same for the same token every time. */
    private static function initialVector(string $token): array
    {
        $state = crc32($token) ?: 1;
        $vector = [];
        for ($d = 0; $d < MENTORA_NET_DIM; $d++) {
            // Two uniform numbers -> one normal (Box-Muller), standard deviation 0.3.
            $state = self::xorshift($state);
            $u1 = ($state + 1) / 4294967297;
            $state = self::xorshift($state);
            $u2 = ($state + 1) / 4294967297;
            $vector[] = 0.3 * sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);
        }

        return $vector;
    }

    /** Fisher-Yates shuffle with the network's own repeatable random numbers. */
    private function shuffle(array &$items): void
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $this->random = self::xorshift($this->random);
            $j = $this->random % ($i + 1);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }
    }

    private static function xorshift(int $x): int
    {
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;

        return $x & 0xFFFFFFFF ?: 1;
    }

    /** Softmax, shifted by the top score so exp() never overflows. */
    private static function softmax(array $scores): array
    {
        $top = max($scores);
        $sum = 0.0;
        foreach ($scores as $label => $score) {
            $scores[$label] = exp($score - $top);
            $sum += $scores[$label];
        }
        foreach ($scores as $label => $score) {
            $scores[$label] = $score / $sum;
        }

        return $scores;
    }
}
