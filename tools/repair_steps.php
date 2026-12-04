<?php
/*
 * Find interns and employees who got a department (team) before reaching that step, and put them back in order.
 *
 *   E:\xampp_db\php\php.exe tools\repair_steps.php           only list them
 *   E:\xampp_db\php\php.exe tools\repair_steps.php --apply   fix them
 *
 * The department isn't lost: it's kept as the planned department (applications.planned_department_id), and the old
 * values are saved in logs/step_repair_<date>.json. Someone with no application has nowhere to keep it, so they're
 * only listed.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/hiring_progress.php';

$apply = in_array('--apply', $argv, true);
$people = $pdo->query("SELECT id, first_name, last_name, pathway, department_id, created_at
    FROM users WHERE role = 'applicant' AND department_id IS NOT NULL ORDER BY id")->fetchAll();
$found = [];
foreach ($people as $person) {
    $folder = mentora_pathway_folder($person['pathway']);
    $step = $folder === 'intern' ? 'Team assignment' : 'Department';
    $progress = mentora_hiring_progress($pdo, $person, $folder);
    if (mentora_progress_blocked($progress, $step) === null) {
        continue;
    }
    $query = $pdo->prepare('SELECT id, planned_department_id FROM applications WHERE user_id = ?');
    $query->execute([$person['id']]);
    $application = $query->fetch() ?: null;
    echo '  ' . $person['id'] . '  ' . $person['first_name'] . ' ' . $person['last_name'] . ': has a department, but is at "'
        . $progress['current']['label'] . '"' . ($application ? '' : '  (no application: skipped)') . "\n";
    if ($application) {
        $found[] = ['user_id' => (int) $person['id'], 'department_id' => (int) $person['department_id'],
            'application_id' => (int) $application['id'], 'planned_department_id' => $application['planned_department_id']];
    }
}
echo count($found) . " to fix.\n";
if (!$apply || !$found) {
    exit(0);
}

$log = __DIR__ . '/../logs/step_repair_' . date('Ymd_His') . '.json';
if (file_put_contents($log, json_encode($found, JSON_PRETTY_PRINT)) === false) {
    fwrite(STDERR, "Couldn't save the old values, so nothing was changed.\n");
    exit(1);
}
$pdo->beginTransaction();
foreach ($found as $row) {
    $pdo->prepare('UPDATE applications SET planned_department_id = ? WHERE id = ?')->execute([$row['department_id'], $row['application_id']]);
    $pdo->prepare('UPDATE users SET department_id = NULL WHERE id = ?')->execute([$row['user_id']]);
}
$pdo->commit();
echo "Fixed. Old values: $log\n";
