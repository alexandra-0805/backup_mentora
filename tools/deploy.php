<?php
/*
 * Upload changed files to the live site over FTP.
 *
 *   E:\xampp_db\php\php.exe tools\deploy.php            upload files changed since the last deploy
 *   E:\xampp_db\php\php.exe tools\deploy.php --dry-run  only list what would be uploaded
 *   E:\xampp_db\php\php.exe tools\deploy.php --all      upload every file again
 *   E:\xampp_db\php\php.exe tools\deploy.php --models   also retrain the Mentora Brain and upload its models
 *
 * Login details: config/deploy.local.php (not in git, never uploaded).
 * What was uploaded last time: logs/deploy_manifest.json (not in git). With no manifest, every file is uploaded.
 *
 * Only files git knows about (committed, changed, or new and not ignored) are uploaded, so secrets in
 * *.local.php, user uploads, logs and AI models are never sent. Files deleted locally are only listed,
 * never deleted from the live site.
 *
 * --models is the one exception: the live host has no command line to train the Mentora Brain
 * (ai/brain/README.md), so it is trained here (ai/shell.php -c "train all", on the local database) and
 * its trained models, ai/models/*.brain.json, are uploaded. They hold department names and skill words,
 * no applicant details. The examples taught in the shell (ai/models/taught.jsonl) go up too, so pressing
 * "Train now" on the live site keeps them. ai/.htaccess keeps all of these from being downloaded.
 * With --dry-run it only lists them, without retraining.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
chdir($root);

$args = array_slice($argv, 1);
$dryRun = in_array('--dry-run', $args, true);
$uploadAll = in_array('--all', $args, true);
$withModels = in_array('--models', $args, true);
foreach ($args as $arg) {
    if (!in_array($arg, ['--dry-run', '--all', '--models'], true)) {
        fwrite(STDERR, "Unknown option $arg (options: --dry-run, --all, --models).\n");
        exit(2);
    }
}

$configFile = $root . '/config/deploy.local.php';
$config = is_file($configFile) ? require $configFile : null;
if (!is_array($config) || ($config['password'] ?? '') === '') {
    fwrite(STDERR, "Fill in config/deploy.local.php first (FTP password is empty).\n");
    exit(1);
}
$remoteDir = rtrim((string) ($config['remote_dir'] ?? '/htdocs'), '/');

// Files to consider: tracked + new-but-not-ignored, minus things the live site doesn't need.
exec('git ls-files --cached --others --exclude-standard -z 2>&1', $out, $code);
if ($code !== 0) {
    fwrite(STDERR, "git failed: " . implode("\n", $out) . "\n");
    exit(1);
}
$skip = '#^(\.git|\.claude/|tools/|tests/)|^\.gitignore$|\.(sql|md)$|\.example\.php$|\.local\.php$#i';
$files = [];
foreach (array_filter(explode("\0", implode("\n", $out))) as $path) {
    if (!preg_match($skip, $path) && is_file($root . '/' . $path)) {
        $files[$path] = sha1_file($root . '/' . $path);
    }
}

// --models: retrain the Mentora Brain here, then add its trained models to the upload.
if ($withModels) {
    if (!$dryRun) {
        echo "Training the Mentora Brain on the local database:\n";
        // Exit status 1 is normal while a task can't train yet (screening needs enough HR decisions):
        // the tasks that did train are saved, and any older model of the others is kept.
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/ai/shell.php') . ' -c "train all"');
        echo "\n";
    }
    $models = glob($root . '/ai/models/*.brain.json') ?: [];
    if (!$models) {
        echo "No trained models in ai/models: nothing to add.\n";
    }
    foreach ($models as $model) {
        $files['ai/models/' . basename($model)] = sha1_file($model);
    }
    // Taught examples: without them, "Train now" on the live site would retrain without what was taught here.
    if (is_file($root . '/ai/models/taught.jsonl')) {
        $files['ai/models/taught.jsonl'] = sha1_file($root . '/ai/models/taught.jsonl');
    }
}
ksort($files);

$manifestFile = $root . '/logs/deploy_manifest.json';
$manifest = (!$uploadAll && is_file($manifestFile)) ? (json_decode((string) file_get_contents($manifestFile), true) ?: []) : [];
$toUpload = array_keys(array_filter($files, static fn($hash, $path) => ($manifest[$path] ?? null) !== $hash, ARRAY_FILTER_USE_BOTH));
// Models are only looked at with --models, so without it they aren't "deleted locally".
$deleted = array_values(array_filter(
    array_keys(array_diff_key($manifest, $files)),
    static fn(string $path): bool => $withModels || !str_starts_with($path, 'ai/models/')
));

echo $manifest ? "Changed since last deploy:\n" : "No previous deploy recorded: uploading all files.\n";
foreach ($toUpload as $path) {
    echo "  $path\n";
}
foreach ($deleted as $path) {
    echo "  (deleted locally, still on live site) $path\n";
}
echo count($toUpload) . " file(s) to upload to {$config['host']}{$remoteDir}\n";
if ($dryRun || !$toUpload) {
    exit(0);
}

/** Log in with the first of $connectors that works (ftp_ssl_connect = FTPS, ftp_connect = plain FTP). */
$login = static function (array $connectors) use ($config): array {
    foreach ($connectors as $connect) {
        if (!function_exists($connect)) {
            continue;
        }
        $conn = @$connect((string) $config['host'], (int) ($config['port'] ?? 21), 30);
        if ($conn && @ftp_login($conn, (string) $config['user'], (string) $config['password'])) {
            ftp_pasv($conn, true);
            return [$conn, $connect];
        }
        if ($conn) {
            @ftp_close($conn);
        }
    }
    return [null, null];
};

// Connect: FTPS when the host supports it, plain FTP otherwise.
[$ftp, $connectedWith] = $login(['ftp_ssl_connect', 'ftp_connect']);
if (!$ftp) {
    fwrite(STDERR, "Could not log in to {$config['host']} as {$config['user']}. Check config/deploy.local.php.\n");
    exit(1);
}

// Safety check: the target folder must already hold the site.
if (@ftp_size($ftp, $remoteDir . '/index.php') < 0) {
    fwrite(STDERR, "No index.php in $remoteDir on the server. Check remote_dir in config/deploy.local.php.\n");
    exit(1);
}

// Models may only go up where ai/.htaccess blocks web access to them (it is uploaded first when it changed).
$sendsModels = (bool) array_filter($toUpload, static fn(string $path): bool => str_starts_with($path, 'ai/models/'));
if ($sendsModels && !in_array('ai/.htaccess', $toUpload, true) && @ftp_size($ftp, $remoteDir . '/ai/.htaccess') < 0) {
    fwrite(STDERR, "ai/.htaccess is missing on the server, so models could be downloaded: run with --all first.\n");
    exit(1);
}

/**
 * Upload one file and check it arrived whole. Text files must match the local size exactly: an FTPS upload
 * can be cut short while the file still appears on the server (a cut-off PHP file breaks every page using it).
 * The host re-compresses images, so their sizes differ; an image counts if it was just written.
 */
$madeDirs = [];
$upload = static function ($ftp, string $path) use ($root, $remoteDir, &$madeDirs): bool {
    $dir = dirname($path);
    $built = $remoteDir;
    foreach ($dir === '.' ? [] : explode('/', $dir) as $part) {
        $built .= '/' . $part;
        if (!isset($madeDirs[$built])) {
            @ftp_mkdir($ftp, $built);
            $madeDirs[$built] = true;
        }
    }
    $remote = $remoteDir . '/' . $path;
    $started = time();
    $put = @ftp_put($ftp, $remote, $root . '/' . $path, FTP_BINARY);
    if (preg_match('#\.(png|jpe?g|gif|webp|ico)$#i', $path)) {
        // The host sometimes answers an image upload with a speed report instead of "transfer complete".
        return $put || (@ftp_size($ftp, $remote) > 0 && @ftp_mdtm($ftp, $remote) >= $started - 120);
    }
    return @ftp_size($ftp, $remote) === filesize($root . '/' . $path);
};

$failed = [];
foreach ($toUpload as $i => $path) {
    $ok = $upload($ftp, $path);
    printf("[%d/%d] %s %s\n", $i + 1, count($toUpload), $ok ? 'OK  ' : 'FAIL', $path);
    if ($ok) {
        $manifest[$path] = $files[$path];
    } else {
        $failed[] = $path;
    }
}
@ftp_close($ftp); // the host drops TLS on close; the uploads are already done

// Some files are always cut short over FTPS at this host but upload fine over plain FTP: retry those that way.
if ($failed && $connectedWith === 'ftp_ssl_connect') {
    [$plain] = $login(['ftp_connect']);
    if ($plain) {
        echo "Retrying " . count($failed) . " file(s) over plain FTP (the encrypted upload didn't arrive whole):\n";
        $madeDirs = [];
        foreach ($failed as $key => $path) {
            $ok = $upload($plain, $path);
            printf("  %s %s\n", $ok ? 'OK  ' : 'FAIL', $path);
            if ($ok) {
                $manifest[$path] = $files[$path];
                unset($failed[$key]);
            }
        }
        @ftp_close($plain);
    }
}

foreach ($deleted as $path) {
    unset($manifest[$path]);
}
ksort($manifest);
file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

echo $failed ? count($failed) . " file(s) failed; run again to retry them.\n" : "Done. Reload the live site with Ctrl + F5.\n";
exit($failed ? 1 : 0);
