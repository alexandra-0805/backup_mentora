<?php

/**
 * Mentora Brain shell: train, check and question Mentora's own AI from the command line.
 *
 *   php ai/shell.php                      interactive (prompt, history, Tab completion)
 *   php ai/shell.php -c "train all"       run one command line and exit (e.g. from a scheduled task)
 *   php ai/shell.php script.msh           run a script file
 *
 * Structured after the stages of build-your-own-shell (github.com/tokenrove/build-your-own-shell):
 *   1  read-eval loop, builtins, exit status, ; && || !, line continuation
 *   2  pipes and redirection: train all > report.txt, ask department < resume.txt, data department --list | grep Arkiste
 *   3  the brain's own commands (in place of the guide's job control): data, teach, train, eval, ask, explain
 *   4  variables and quoting: task=department; train $task; echo "last status $?"; PS1
 *   5  interactivity: history, !!, !N, Tab completion
 * Every command runs inside this PHP process (there are no outside programs), so a "pipe" hands one
 * command's output to the next as text. Tests: tests/ai_shell (php tests/ai_shell/validate.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/brain.php';
require_once __DIR__ . '/shell_syntax.php';

final class MentoraShell
{
    /** name => [method, usage, what it does] */
    private const BUILTINS = [
        'status' => ['status', 'status', 'what the brain has learned: each task, its data and how often it’s right'],
        'tasks' => ['tasks', 'tasks', 'the tasks the brain can learn'],
        'data' => ['data', 'data TASK [--list]', 'the training examples of a task (--list shows each one)'],
        'teach' => ['teach', 'teach department LABEL [TEXT]', 'add an example: TEXT (or piped input) belongs to department LABEL'],
        'forget' => ['forget', 'forget ID', 'remove a taught example (IDs like t3, from data department --list)'],
        'train' => ['train', 'train TASK|all', 'learn a task from its examples, cross-check it and save it'],
        'eval' => ['evaluate', 'eval TASK', 'cross-check a task without saving: how often it’s right on examples it didn’t see'],
        'ask' => ['ask', 'ask TASK TEXT|@ID', 'predict from TEXT (or piped input), or from applicant ID’s application'],
        'explain' => ['explain', 'explain TASK TEXT|@ID', 'the skills and words behind a prediction'],
        'echo' => ['echo', 'echo [WORD...]', 'print the words'],
        'true' => ['true', 'true', 'do nothing, successfully (exit status 0)'],
        'false' => ['false', 'false', 'do nothing, unsuccessfully (exit status 1)'],
        'set' => ['set', 'set [NAME=VALUE...]', 'set variables, or list them (NAME=VALUE alone works too)'],
        'unset' => ['unset', 'unset NAME...', 'remove variables'],
        'history' => ['history', 'history', 'the lines typed so far (!! repeats the last, !N line N)'],
        'source' => ['source', 'source FILE', 'run the commands in FILE'],
        'grep' => ['grep', 'grep [-v] [-i] TEXT', 'keep the input lines containing TEXT (-v: not containing, -i: any case)'],
        'head' => ['head', 'head [N]', 'keep the first N input lines (10)'],
        'help' => ['help', 'help [COMMAND]', 'this list, or how to use one command'],
        'exit' => ['exit', 'exit [N]', 'leave the shell (exit status N, or the last status)'],
    ];

    private array $vars = ['PS1' => 'mentora> ', 'PS2' => '> '];
    private int $status = 0;
    private array $history = [];
    private ?int $exitCode = null;
    private int $depth = 0;

    public function __construct(private ?MentoraBrainSource $source, private string $sourceProblem = '', private bool $interactive = false)
    {
    }

    // ---- Stage 1: the read-eval loop ---------------------------------------------------------

    /** Interactive or piped input: read, run, repeat until EOF or exit. Returns the exit status. */
    public function repl(): int
    {
        if ($this->interactive) {
            $this->out("Mentora Brain shell · data: " . ($this->source ? $this->source->describe() : 'unavailable') . " · type help, or exit to leave\n");
            if (function_exists('readline_completion_function')) {
                readline_completion_function(fn(string $input): array => $this->complete($input));
            }
        }

        return $this->runLines(fn(string $prompt): ?string => $this->readLine($prompt), true);
    }

    /** Run one command line (php ai/shell.php -c "..."). */
    public function runString(string $text): int
    {
        $lines = preg_split('/\r?\n/', $text) ?: [];

        return $this->runLines(static function () use (&$lines): ?string {
            return $lines ? array_shift($lines) : null;
        }, false);
    }

    /** Run a script file (php ai/shell.php FILE, or `source FILE`). */
    public function runFile(string $file): int
    {
        if (!is_file($file) || !is_readable($file)) {
            $this->error("$file: no such file");

            return $this->status = 1;
        }
        if ($this->depth >= 10) {
            $this->error('source: too deeply nested');

            return $this->status = 1;
        }
        $this->depth++;
        $status = $this->runString((string) file_get_contents($file));
        $this->depth--;

        return $status;
    }

    /**
     * Read lines with $read (null = end of input), join continued lines (open quote, trailing \,
     * && / || / |), and run each complete command line.
     */
    private function runLines(callable $read, bool $useHistory): int
    {
        while ($this->exitCode === null) {
            $buffer = null;
            $prompt = $this->vars['PS1'] ?? 'mentora> ';
            while (true) {
                $line = $read($prompt);
                if ($line === null) {
                    if ($buffer !== null) {
                        $this->error('unexpected end of input (an open quote or a line ending in \\, &&, || or |)');
                        $this->status = 2;
                    }
                    break 2;
                }
                $line = $this->expandHistory($line);
                if ($line === null) {
                    continue 2; // !N not found: the line is dropped, as bash does
                }
                $buffer = $buffer === null ? $line : $buffer . $line;
                try {
                    $tokens = mentora_shell_lex($buffer);
                    break;
                } catch (MentoraShellIncomplete $incomplete) {
                    // A trailing \ joins the lines directly; anything else keeps the line break.
                    $buffer = $incomplete->reason === 'backslash' ? substr($buffer, 0, -1) : $buffer . "\n";
                    $prompt = $this->vars['PS2'] ?? '> ';
                } catch (MentoraShellSyntaxError $error) {
                    $tokens = null;
                    $this->error($error->getMessage());
                    $this->status = 2;
                    break;
                }
            }
            if ($useHistory && trim($buffer) !== '') {
                $this->history[] = $buffer;
                if ($this->interactive && function_exists('readline_add_history')) {
                    readline_add_history($buffer);
                }
            }
            if ($tokens !== null) {
                $this->runTokens($tokens);
            }
        }

        return $this->exitCode ?? $this->status;
    }

    private function readLine(string $prompt): ?string
    {
        if ($this->interactive && function_exists('readline')) {
            $line = readline($prompt);

            return $line === false ? null : $line;
        }
        if ($this->interactive) {
            $this->out($prompt);
        }
        $line = fgets(STDIN);

        return $line === false ? null : rtrim($line, "\r\n");
    }

    private function runTokens(array $tokens): void
    {
        try {
            $list = mentora_shell_parse($tokens);
        } catch (MentoraShellSyntaxError $error) {
            $this->error($error->getMessage());
            $this->status = 2;

            return;
        }
        foreach ($list as $item) {
            if ($this->exitCode !== null) {
                return;
            }
            if (($item['connector'] === '&&' && $this->status !== 0) || ($item['connector'] === '||' && $this->status === 0)) {
                continue;
            }
            $this->status = $this->runPipeline($item['pipeline']);
        }
    }

    // ---- Stage 2: pipes and redirection --------------------------------------------------------

    private function runPipeline(array $pipeline): int
    {
        $input = null;
        $status = 0;
        $last = count($pipeline['commands']) - 1;
        foreach ($pipeline['commands'] as $index => $command) {
            [$status, $output] = $this->runCommand($command, $input);
            if ($index === $last) {
                $this->out($output);
            }
            $input = $output;
            if ($this->exitCode !== null) {
                break;
            }
        }

        return $pipeline['negate'] ? (int) ($status === 0) : $status;
    }

    /** Run one command: [exit status, output]. Output goes to the next command, a file, or the screen. */
    private function runCommand(array $command, ?string $input): array
    {
        $words = [];
        foreach ($command['words'] as $token) {
            $value = $this->expand($token);
            // An unquoted word that expands to nothing ($unset) disappears, as in other shells.
            if ($value !== '' || $token[2]) {
                $words[] = $value;
            }
        }

        // Stage 4: NAME=VALUE on its own sets a variable.
        $assignments = array_filter($command['words'], static fn(array $token): bool => (bool) preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', (string) ($token[1][0][1] ?? '')) && $token[1][0][0] === 'lit');
        if ($words && count($assignments) === count($command['words']) && !$command['redirects']) {
            return $this->set($words, null);
        }

        $writeTo = null;
        foreach ($command['redirects'] as [$op, $target]) {
            $file = $this->expand($target);
            if ($op === '<') {
                if (!is_file($file) || !is_readable($file)) {
                    $this->error("$file: no such file");

                    return [1, ''];
                }
                $input = (string) file_get_contents($file);
            } else {
                $writeTo = [$file, $op === '>>'];
            }
        }
        if (!$words) {
            $result = [0, ''];
        } elseif (!isset(self::BUILTINS[$words[0]])) {
            $this->error($words[0] . ': command not found (type help for the list)');
            $result = [127, ''];
        } else {
            $method = self::BUILTINS[$words[0]][0];
            $result = $this->$method(array_slice($words, 1), $input);
        }
        if ($writeTo !== null) {
            if (file_put_contents($writeTo[0], $result[1], $writeTo[1] ? FILE_APPEND : 0) === false) {
                $this->error($writeTo[0] . ': can’t write to this file');

                return [1, ''];
            }
            $result[1] = '';
        }

        return $result;
    }

    // ---- Stage 4: variables ---------------------------------------------------------------------

    private function expand(array $token): string
    {
        $value = '';
        foreach ($token[1] as [$kind, $text]) {
            if ($kind === 'lit') {
                $value .= $text;
            } elseif ($text === '?') {
                $value .= (string) $this->status;
            } else {
                // Shell variables first, then the environment (e.g. $MENTORA_BRAIN_DIR).
                $value .= (string) ($this->vars[$text] ?? (getenv($text) !== false ? getenv($text) : ''));
            }
        }

        return $value;
    }

    // ---- Stage 5: history and completion --------------------------------------------------------

    /** Replace !! and !N (outside single quotes) with earlier lines; null when one doesn't exist. */
    private function expandHistory(string $line): ?string
    {
        if (!str_contains($line, '!')) {
            return $line;
        }
        $result = '';
        $quoted = false;
        $changed = false;
        for ($i = 0, $length = strlen($line); $i < $length; $i++) {
            $c = $line[$i];
            if ($c === "'") {
                $quoted = !$quoted;
            }
            if ($c === '!' && !$quoted && preg_match('/\G!(!|\d+)/', $line, $match, 0, $i)) {
                $entry = $match[1] === '!' ? end($this->history) : ($this->history[(int) $match[1] - 1] ?? false);
                if ($entry === false) {
                    $this->error($match[0] . ': not in history');
                    $this->status = 1;

                    return null;
                }
                $result .= $entry;
                $i += strlen($match[0]) - 1;
                $changed = true;
            } else {
                $result .= $c;
            }
        }
        if ($changed) {
            $this->out($result . "\n"); // show what runs, as bash does
        }

        return $result;
    }

    /** Tab completion: commands, tasks, department names, $variables. */
    private function complete(string $input): array
    {
        $options = [...array_keys(self::BUILTINS), ...array_keys(MENTORA_BRAIN_TASKS), 'all', '--list'];
        if ($this->source) {
            try {
                foreach ($this->source->departments() as $department) {
                    $options[] = str_contains($department['name'], ' ') ? '"' . $department['name'] . '"' : $department['name'];
                }
            } catch (Throwable) {
            }
        }
        foreach (array_keys($this->vars) as $name) {
            $options[] = '$' . $name;
        }
        $matches = array_values(array_filter(array_unique($options), static fn(string $option): bool => $input === '' || stripos($option, $input) === 0));

        return $matches ?: [''];
    }

    // ---- Output -----------------------------------------------------------------------------------

    private function out(string $text): void
    {
        if ($text !== '') {
            fwrite(STDOUT, $text);
        }
    }

    private function error(string $message): void
    {
        fwrite(STDERR, 'mentora: ' . $message . "\n");
    }

    private function usage(string $command): array
    {
        $this->error('usage: ' . self::BUILTINS[$command][1]);

        return [2, ''];
    }

    private static function percent(float $value): string
    {
        return round($value * 100) . '%';
    }

    private static function path(string $file): string
    {
        $root = rtrim(str_replace('\\', '/', (string) realpath(__DIR__ . '/../..')), '/') . '/';

        return str_starts_with(str_replace('\\', '/', $file), $root) ? substr(str_replace('\\', '/', $file), strlen($root)) : $file;
    }

    // ---- Shell builtins -----------------------------------------------------------------------

    private function echo(array $args, ?string $input): array
    {
        return [0, implode(' ', $args) . "\n"];
    }

    private function true(array $args, ?string $input): array
    {
        return [0, ''];
    }

    private function false(array $args, ?string $input): array
    {
        return [1, ''];
    }

    private function exit(array $args, ?string $input): array
    {
        if (isset($args[0]) && !preg_match('/^\d{1,3}$/', $args[0])) {
            $this->error('exit: ' . $args[0] . ': needs a number');
            $this->exitCode = 2;

            return [2, ''];
        }
        $this->exitCode = isset($args[0]) ? ((int) $args[0]) % 256 : $this->status;

        return [$this->exitCode, ''];
    }

    private function set(array $args, ?string $input): array
    {
        if (!$args) {
            ksort($this->vars);

            return [0, implode('', array_map(static fn($name, $value): string => "$name=$value\n", array_keys($this->vars), $this->vars))];
        }
        foreach ($args as $arg) {
            if (!preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/s', $arg, $match)) {
                $this->error("set: ‘{$arg}’ isn’t NAME=VALUE");

                return [2, ''];
            }
            $this->vars[$match[1]] = $match[2];
        }

        return [0, ''];
    }

    private function unset(array $args, ?string $input): array
    {
        foreach ($args as $name) {
            unset($this->vars[$name]);
        }

        return [0, ''];
    }

    private function history(array $args, ?string $input): array
    {
        $lines = '';
        foreach ($this->history as $index => $line) {
            $lines .= sprintf("%5d  %s\n", $index + 1, $line);
        }

        return [0, $lines];
    }

    private function source(array $args, ?string $input): array
    {
        return isset($args[0]) ? [$this->runFile($args[0]), ''] : $this->usage('source');
    }

    private function grep(array $args, ?string $input): array
    {
        $invert = false;
        $anyCase = false;
        while ($args && in_array($args[0], ['-v', '-i', '-vi', '-iv'], true)) {
            $flag = array_shift($args);
            $invert = $invert || str_contains($flag, 'v');
            $anyCase = $anyCase || str_contains($flag, 'i');
        }
        if (count($args) !== 1) {
            return $this->usage('grep');
        }
        $kept = array_filter(
            preg_split('/\r?\n/', rtrim((string) $input, "\r\n")) ?: [],
            static fn(string $line): bool => $line !== '' && ($anyCase ? mb_stripos($line, $args[0]) !== false : str_contains($line, $args[0])) !== $invert
        );

        return [$kept ? 0 : 1, $kept ? implode("\n", $kept) . "\n" : ''];
    }

    private function head(array $args, ?string $input): array
    {
        $count = isset($args[0]) && preg_match('/^-?(\d+)$/', $args[0], $match) ? (int) $match[1] : 10;
        $lines = array_slice(preg_split('/\r?\n/', rtrim((string) $input, "\r\n")) ?: [], 0, $count);

        return [0, $input === null || $input === '' ? '' : implode("\n", $lines) . "\n"];
    }

    private function help(array $args, ?string $input): array
    {
        if (isset($args[0])) {
            if (!isset(self::BUILTINS[$args[0]])) {
                $this->error('help: no command named ' . $args[0]);

                return [1, ''];
            }

            return [0, self::BUILTINS[$args[0]][1] . "\n  " . self::BUILTINS[$args[0]][2] . "\n"];
        }
        $text = "Mentora Brain shell: Mentora's own AI, trained on Mentora's data.\n\nBrain\n";
        foreach (['status', 'tasks', 'data', 'teach', 'forget', 'train', 'eval', 'ask', 'explain'] as $name) {
            $text .= sprintf("  %-32s %s\n", self::BUILTINS[$name][1], self::BUILTINS[$name][2]);
        }
        $text .= "\nShell\n";
        foreach (['echo', 'true', 'false', 'set', 'unset', 'history', 'source', 'grep', 'head', 'help', 'exit'] as $name) {
            $text .= sprintf("  %-32s %s\n", self::BUILTINS[$name][1], self::BUILTINS[$name][2]);
        }
        $text .= "\n  a ; b   a && b   a || b   ! a   a | b   a > file   a >> file   a < file   # comment\n"
            . "  \"double quotes\" expand \$NAME; 'single quotes' don't. \$? is the last exit status. Tab completes.\n";

        return [0, $text];
    }

    // ---- Stage 3: the brain ---------------------------------------------------------------------

    /** The data source, or null after printing why it's missing. */
    private function needSource(string $command): ?MentoraBrainSource
    {
        if (!$this->source) {
            $this->error("$command: no data: " . ($this->sourceProblem ?: 'no database connection'));
        }

        return $this->source;
    }

    /** A known task name from the arguments, or null after printing the problem. */
    private function needTask(string $command, ?string $task, bool $allowAll = false): ?string
    {
        if ($task === null) {
            $this->usage($command);

            return null;
        }
        if (isset(MENTORA_BRAIN_TASKS[$task]) || ($allowAll && $task === 'all')) {
            return $task;
        }
        $this->error("{$command}: no task named ‘{$task}’ (tasks: " . implode(', ', array_keys(MENTORA_BRAIN_TASKS)) . ')');

        return null;
    }

    private function status(array $args, ?string $input): array
    {
        $text = "Mentora Brain\n";
        $text .= sprintf("  %-11s %s\n", 'data', $this->source ? $this->source->describe() : 'unavailable: ' . $this->sourceProblem);
        $text .= sprintf("  %-11s %s\n", 'models', self::path(mentora_brain_dir()));
        foreach (mentora_brain_status_report($this->source) as $task) {
            if ($task['trained']) {
                $line = "trained {$task['trained_at']} · {$task['examples']} examples · " . count($task['labels']) . ' labels';
                if ($task['check']) {
                    $line .= ' · right ' . self::percent($task['check']['accuracy']) . ' on unseen examples (guessing: ' . self::percent($task['check']['baseline']) . ')';
                }
                $line .= ' · ' . $task['algorithm'];
            } else {
                $line = $task['not_ready'] !== null ? 'not trained: ' . $task['not_ready'] : "not trained yet (run: train {$task['task']})";
            }
            $text .= sprintf("  %-11s %s\n", $task['task'], $line);
        }

        return [0, $text];
    }

    private function tasks(array $args, ?string $input): array
    {
        $text = '';
        foreach (MENTORA_BRAIN_TASKS as $task => $description) {
            $text .= sprintf("  %-11s %s\n", $task, $description);
        }

        return [0, $text];
    }

    private function data(array $args, ?string $input): array
    {
        $task = $this->needTask('data', $args[0] ?? null);
        $source = $task ? $this->needSource('data') : null;
        if (!$task || !$source) {
            return [$task ? 1 : 2, ''];
        }
        $examples = mentora_brain_examples($source, $task);
        $sources = array_count_values(array_column($examples, 'source'));
        $text = "$task: " . count($examples) . ' examples'
            . ($sources ? ' (' . implode(', ', array_map(static fn($name, $n): string => "$name $n", array_keys($sources), $sources)) . ')' : '') . "\n";
        if (in_array('--list', $args, true)) {
            foreach ($examples as $example) {
                $text .= sprintf("  %-14s %-28s %s\n", $example['source'] === 'taught' ? $example['ref'] : $example['source'], $example['label'], mb_strimwidth(preg_replace('/\s+/', ' ', $example['text']) ?? '', 0, 70, '…'));
            }
            if ($task === 'department') {
                $departments = $source->departments();
                foreach (mentora_brain_taught('department') as $taught) {
                    if (!mentora_brain_find_department($departments, $taught['label'])) {
                        $text .= sprintf("  %-14s %-28s skipped: no department has this name now\n", $taught['id'], $taught['label']);
                    }
                }
            }
        } else {
            $counts = array_count_values(array_column($examples, 'label'));
            ksort($counts);
            foreach ($counts as $label => $count) {
                $text .= sprintf("  %-32s %d\n", $label, $count);
            }
        }

        return [0, $text];
    }

    private function teach(array $args, ?string $input): array
    {
        $task = $this->needTask('teach', $args[0] ?? null);
        if (!$task) {
            return [2, ''];
        }
        if ($task === 'chat') {
            $this->error('teach: chat learns from ai/brain/knowledge.php: add example questions to a topic there, then train chat');

            return [1, ''];
        }
        if ($task !== 'department') {
            $this->error('teach: screening learns only from HR’s real approve / decline decisions, so it can’t be taught by hand');

            return [1, ''];
        }
        $source = $this->needSource('teach');
        if (!$source) {
            return [1, ''];
        }
        if (!isset($args[1])) {
            return $this->usage('teach');
        }
        $department = mentora_brain_find_department($source->departments(), $args[1]);
        if (!$department) {
            $this->error('teach: no department named ‘' . $args[1] . '’ (departments: ' . implode(', ', array_column($source->departments(), 'name')) . ')');

            return [1, ''];
        }
        $text = trim(count($args) > 2 ? implode(' ', array_slice($args, 2)) : (string) $input);
        if ($text === '') {
            $this->error('teach: no text: give it after the department name, or pipe it in');

            return [2, ''];
        }
        $taught = mentora_brain_taught();
        $taught[] = ['task' => 'department', 'label' => $department['name'], 'text' => mb_substr($text, 0, 5000), 'at' => date('Y-m-d H:i')];
        if (!mentora_brain_save_taught($taught)) {
            $this->error('teach: can’t write to ' . self::path(mentora_brain_dir()));

            return [1, ''];
        }

        return [0, 't' . count($taught) . ': ' . $department['name'] . ' ← “' . mb_strimwidth($text, 0, 60, '…') . "” (run train department to learn it)\n"];
    }

    private function forget(array $args, ?string $input): array
    {
        if (count($args) !== 1) {
            return $this->usage('forget');
        }
        $taught = mentora_brain_taught();
        $kept = array_values(array_filter($taught, static fn(array $example): bool => $example['id'] !== $args[0]));
        if (count($kept) === count($taught)) {
            $this->error('forget: no taught example ' . $args[0] . ' (see data department --list)');

            return [1, ''];
        }
        mentora_brain_save_taught($kept);

        return [0, 'forgot ' . $args[0] . " (taught examples are renumbered; run train department to unlearn it)\n"];
    }

    private function train(array $args, ?string $input): array
    {
        $task = $this->needTask('train', $args[0] ?? null, true);
        $source = $task ? $this->needSource('train') : null;
        if (!$task || !$source) {
            return [$task ? 1 : 2, ''];
        }
        $status = 0;
        $text = '';
        foreach ($task === 'all' ? array_keys(MENTORA_BRAIN_TASKS) : [$task] as $name) {
            [$model, $problem] = mentora_brain_train($source, $name);
            if (!$model) {
                $this->error("train: $name: can’t train yet: $problem");
                $status = 1;
                continue;
            }
            $check = $model->check;
            $text .= "$name: trained on {$model->examples} examples · " . count($model->labels) . ' labels · ' . count($model->vocabulary) . " features\n"
                . "  cross-check ({$check['method']}): right {$check['correct']} of {$check['examples']} (" . self::percent($check['accuracy']) . ')'
                . ' · always guessing the most common label: ' . self::percent($check['baseline']) . "\n"
                . self::compared($model)
                . '  saved ' . self::path(mentora_brain_model_file($name)) . "\n";
        }

        return [$status, $text];
    }

    /** "  kept: embedding network (right 59%, log loss 1.67) · naive bayes: right 56%, log loss 1.61" when both were tried. */
    private static function compared(MentoraBrainModel $model): string
    {
        if (!$model->compared) {
            return '  model: ' . $model->algorithm() . "\n";
        }
        $parts = [];
        foreach ($model->compared as $method => $result) {
            $parts[$method] = 'right ' . self::percent((float) $result['accuracy']) . ', log loss ' . number_format((float) $result['log_loss'], 2);
        }
        $kept = $model->algorithm();
        $others = array_diff_key($parts, [$kept => true]);

        return "  kept: $kept (" . ($parts[$kept] ?? '') . ')'
            . implode('', array_map(static fn(string $method, string $result): string => " · $method: $result", array_keys($others), $others)) . "\n";
    }

    private function evaluate(array $args, ?string $input): array
    {
        $task = $this->needTask('eval', $args[0] ?? null);
        $source = $task ? $this->needSource('eval') : null;
        if (!$task || !$source) {
            return [$task ? 1 : 2, ''];
        }
        $examples = mentora_brain_examples($source, $task);
        $problem = mentora_brain_not_ready($task, $examples);
        if ($problem !== '') {
            $this->error("eval: $task: $problem");

            return [1, ''];
        }
        // Department and screening try both methods (as train does); the one train would keep is shown first.
        [$bayes, $network] = mentora_brain_candidates($task, $examples);
        $kept = mentora_brain_pick($bayes, $network);
        $check = $kept->check;
        $text = "$task: right {$check['correct']} of {$check['examples']} (" . self::percent($check['accuracy']) . ") · {$check['method']}"
            . ' · always guessing the most common label: ' . self::percent($check['baseline']) . "\n" . self::compared($kept);
        if ($check['mistakes']) {
            $text .= "  most common mistakes (actual → predicted):\n";
            foreach ($check['mistakes'] as $mistake => $count) {
                $text .= sprintf("    %-60s %d\n", $mistake, $count);
            }
        }

        return [0, $text];
    }

    /**
     * The trained model and the features of what to predict (TEXT, piped input or @ID), or null after
     * printing the problem.
     */
    private function prediction(string $command, array $args, ?string $input): ?array
    {
        $task = $this->needTask($command, $args[0] ?? null);
        if (!$task) {
            return null;
        }
        $model = MentoraBrainModel::load(mentora_brain_model_file($task));
        if (!$model) {
            $this->error("$command: $task isn’t trained yet (run: train $task)");

            return null;
        }
        $departments = $this->source ? $this->source->departments() : [];

        $rest = array_slice($args, 1);
        if (count($rest) === 1 && preg_match('/^@(\d+)$/', $rest[0], $match)) {
            $candidate = $this->needSource($command)?->candidate((int) $match[1]);
            if (!$candidate) {
                $this->error("$command: no application for applicant {$rest[0]}");

                return null;
            }
            $features = mentora_brain_input_features($model, $departments, null, $candidate);
        } elseif ($task === 'screening') {
            $this->error("$command: screening reads a whole application: use $command screening @ID (an applicant’s user id)");

            return null;
        } else {
            $text = trim($rest ? implode(' ', $rest) : (string) $input);
            if ($text === '') {
                $this->error("usage: $command $task TEXT|@ID (or pipe the text in)");

                return null;
            }
            $features = mentora_brain_input_features($model, $departments, $text, null);
        }
        if (!$model->knownFeatures($features)) {
            $this->error("$command: nothing in that is familiar to the $task brain yet" . ($task === 'department' ? ' (teach it: teach department LABEL TEXT)' : ''));

            return null;
        }

        return [$task, $model, $features];
    }

    private function ask(array $args, ?string $input): array
    {
        $prediction = $this->prediction('ask', $args, $input);
        if (!$prediction) {
            return [1, ''];
        }
        [, $model, $features] = $prediction;
        $text = '';
        foreach (array_slice($model->predict($features), 0, 3, true) as $label => $probability) {
            $text .= sprintf("  %-32s %4s  %s\n", $label, mentora_brain_percent($probability), str_repeat('#', (int) round($probability * 20)));
        }

        return [0, $text];
    }

    private function explain(array $args, ?string $input): array
    {
        $prediction = $this->prediction('explain', $args, $input);
        if (!$prediction) {
            return [1, ''];
        }
        [, $model, $features] = $prediction;
        $guess = $model->predict($features);
        $labels = array_keys($guess);
        $winner = (string) $labels[0];
        $runnerUp = isset($labels[1]) ? (string) $labels[1] : null;
        $text = "$winner (" . mentora_brain_percent($guess[$winner]) . ')' . ($runnerUp !== null ? ", compared with $runnerUp (" . mentora_brain_percent($guess[$runnerUp]) . ')' : '') . ":\n";
        foreach ($model->explain($features, $winner, $runnerUp) as $feature => $weight) {
            $text .= sprintf("  %+5.1f  %s\n", $weight, mentora_brain_feature_label((string) $feature));
        }

        return [0, $text];
    }
}
