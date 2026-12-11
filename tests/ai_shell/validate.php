<?php

/**
 * Tests for the Mentora Brain shell (ai/shell.php), one folder per stage, like build-your-own-shell's
 * `validate` (github.com/tokenrove/build-your-own-shell).
 *
 *   php tests/ai_shell/validate.php                 every stage, stopping at the first failure
 *   php tests/ai_shell/validate.php -c              every test, continuing past failures
 *   php tests/ai_shell/validate.php stage_3         one stage
 *   php tests/ai_shell/validate.php stage_3 05      one test
 *
 * A test (stage_N/NN-name.t) is the lines typed into the shell and what must come out:
 *   # comment
 *   fixture: few_decisions.json     data to use (tests/ai_shell/fixtures; default brain.json)
 *   $ echo hello                    a line typed into the shell
 *   expect: hello                   text the output must contain, after the previous expect's match
 *   reject: oops                    text the output must not contain anywhere
 *   exit: 0                         the shell's exit status
 * Each test runs in a new empty folder with its own models folder, against a JSON fixture (never
 * the real database), so tests don't touch Mentora's data or ai/models.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$shell = $root . '/ai/shell.php';
$continue = false;
$filters = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '-c') {
        $continue = true;
    } else {
        $filters[] = $argument;
    }
}
[$onlyStage, $onlyTest] = [$filters[0] ?? null, $filters[1] ?? null];

/** Run the shell with $input on stdin in $folder: [output (stdout and stderr together), exit status]. */
function run_shell(string $shell, string $input, string $folder, string $fixture): array
{
    $env = getenv();
    $env['MENTORA_BRAIN_DIR'] = $folder . '/models';
    $env['MENTORA_BRAIN_FIXTURE'] = $fixture;
    $process = proc_open([PHP_BINARY, $shell], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $folder, $env);
    if (!is_resource($process)) {
        return ['could not start ' . PHP_BINARY, -1];
    }
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $output = '';
    $deadline = microtime(true) + 15;
    while (!feof($pipes[1])) {
        if (microtime(true) > $deadline) {
            proc_terminate($process);
            $output .= "\n[timed out after 15 seconds]";
            break;
        }
        $read = [$pipes[1]];
        $none = null;
        if (stream_select($read, $none, $none, 0, 200000)) {
            $output .= (string) fread($pipes[1], 8192);
        }
    }
    fclose($pipes[1]);
    $status = proc_close($process);

    return [$output, $status];
}

function remove_folder(string $folder): void
{
    foreach (glob($folder . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $path) {
        is_dir($path) ? remove_folder($path) : unlink($path);
    }
    @rmdir($folder);
}

$passed = 0;
$failed = [];
foreach (glob(__DIR__ . '/stage_*', GLOB_ONLYDIR) ?: [] as $stageFolder) {
    $stage = basename($stageFolder);
    if ($onlyStage !== null && $stage !== $onlyStage) {
        continue;
    }
    foreach (glob($stageFolder . '/*.t') ?: [] as $testFile) {
        $test = basename($testFile, '.t');
        if ($onlyTest !== null && !str_starts_with($test, $onlyTest)) {
            continue;
        }
        $input = '';
        $expects = [];
        $rejects = [];
        $exit = null;
        $fixture = 'brain.json';
        foreach (file($testFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, '$ ') || $line === '$') {
                $input .= substr($line, 2) . "\n";
            } elseif (str_starts_with($line, 'expect: ')) {
                $expects[] = substr($line, 8);
            } elseif (str_starts_with($line, 'reject: ')) {
                $rejects[] = substr($line, 8);
            } elseif (str_starts_with($line, 'exit: ')) {
                $exit = (int) substr($line, 6);
            } elseif (str_starts_with($line, 'fixture: ')) {
                $fixture = trim(substr($line, 9));
            }
        }

        $folder = sys_get_temp_dir() . '/mentora_shell_test_' . bin2hex(random_bytes(4));
        mkdir($folder . '/models', 0775, true);
        [$output, $status] = run_shell($shell, $input, $folder, __DIR__ . '/fixtures/' . $fixture);
        remove_folder($folder);

        $problems = [];
        $offset = 0;
        foreach ($expects as $expect) {
            $found = strpos($output, $expect, $offset);
            if ($found === false) {
                $problems[] = 'expected ‘' . $expect . '’' . ($offset > 0 && str_contains($output, $expect) ? ' (it appears, but too early)' : '');
                break;
            }
            $offset = $found + strlen($expect);
        }
        foreach ($rejects as $reject) {
            if (str_contains($output, $reject)) {
                $problems[] = 'did not expect ‘' . $reject . '’';
            }
        }
        if ($exit !== null && $status !== $exit) {
            $problems[] = "expected exit status $exit, got $status";
        }

        if (!$problems) {
            $passed++;
            echo "ok    $stage/$test\n";
            continue;
        }
        $failed[] = "$stage/$test";
        echo "FAIL  $stage/$test\n";
        foreach ($problems as $problem) {
            echo "      $problem\n";
        }
        echo "      ---- input ----\n" . preg_replace('/^/m', '      ', rtrim($input)) . "\n";
        echo "      ---- output (exit $status) ----\n" . preg_replace('/^/m', '      ', rtrim($output)) . "\n";
        if (!$continue) {
            echo "\nYou still need to do $stage/$test\n";
            exit(1);
        }
    }
}

echo "\n$passed passed" . ($failed ? ', ' . count($failed) . ' failed: ' . implode(', ', $failed) : '') . "\n";
exit($failed ? 1 : 0);
