<?php

/**
 * Mentora Brain shell (command line only). See ai/brain/README.md.
 *
 *   php ai/shell.php                        interactive
 *   php ai/shell.php -c "train all"         run one command line, then exit with its status
 *   php ai/shell.php FILE                   run a script file
 *   php ai/shell.php --fixture FILE ...     use a JSON fixture instead of the database (tests, demos)
 *
 * With XAMPP: E:\xampp_db\php\php.exe ai\shell.php   (from the backup_mentora folder)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$command = null;
$script = null;
$fixture = getenv('MENTORA_BRAIN_FIXTURE') ?: '';
$arguments = array_slice($argv, 1);
while ($arguments) {
    $argument = array_shift($arguments);
    if ($argument === '-c') {
        $command = array_shift($arguments);
        if ($command === null) {
            fwrite(STDERR, "mentora: -c needs a command line\n");
            exit(2);
        }
    } elseif ($argument === '--fixture') {
        $fixture = (string) array_shift($arguments);
    } elseif ($argument === '-h' || $argument === '--help') {
        echo "usage: php ai/shell.php [--fixture FILE] [-c COMMANDS | FILE]\n";
        exit(0);
    } elseif ($script === null && $command === null) {
        $script = $argument;
    } else {
        fwrite(STDERR, "mentora: unexpected argument $argument\n");
        exit(2);
    }
}

$source = null;
$sourceProblem = '';
if ($fixture !== '') {
    require_once __DIR__ . '/brain/shell.php';
    try {
        $source = new MentoraBrainFixtureSource($fixture);
    } catch (RuntimeException $exception) {
        $sourceProblem = $exception->getMessage();
    }
} else {
    // config/db.php stops the program if it can't connect, so check MySQL is up first.
    $dbHost = getenv('MENTORA_DB_HOST') ?: '127.0.0.1';
    $dbPort = (int) (getenv('MENTORA_DB_PORT') ?: 3306);
    $socket = @fsockopen($dbHost, $dbPort, $errorNumber, $errorText, 2);
    if ($socket) {
        fclose($socket);
        // Loaded here at the top level: Mentora's helpers use the global $pdo it creates.
        require_once __DIR__ . '/bootstrap.php';
        require_once __DIR__ . '/brain/shell.php';
        $source = new MentoraBrainDbSource($pdo);
    } else {
        require_once __DIR__ . '/brain/shell.php';
        $sourceProblem = "can’t reach MySQL at $dbHost:$dbPort (start it in the XAMPP Control Panel)";
    }
}

$interactive = $command === null && $script === null && stream_isatty(STDIN);
$shell = new MentoraShell($source, $sourceProblem, $interactive);
if ($sourceProblem !== '' && $interactive) {
    fwrite(STDERR, "mentora: no data: $sourceProblem. Trained models still answer ask and explain.\n");
}

exit($command !== null ? $shell->runString($command) : ($script !== null ? $shell->runFile($script) : $shell->repl()));
