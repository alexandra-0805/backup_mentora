<?php
/*
 * Sample Employee VA applicants for Admin → Screening (includes/sample_applicants.php), from the command line.
 * On the live site, use the buttons on the Mentora Brain page instead.
 *
 *   E:\xampp_db\php\php.exe tools\sample_applicants.php            add the 10 samples (skips any already there)
 *   E:\xampp_db\php\php.exe tools\sample_applicants.php --remove   delete every sample and everything they left
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/sample_applicants.php';

if (in_array('--remove', $argv, true)) {
    $removed = mentora_remove_sample_applicants($pdo);
    foreach ($removed as $name) {
        echo "  removed  $name\n";
    }
    echo $removed ? count($removed) . " sample applicant(s) removed.\n" : "No sample applicants to remove.\n";
    exit(0);
}

$added = 0;
foreach (mentora_add_sample_applicants($pdo) as $row) {
    $review = $row['review'];
    echo '  ' . ($row['added'] ? 'added  ' : 'skipped') . '  ' . str_pad($row['name'], 22)
        . ($row['added'] ? ($review ? MENTORA_AI_CATEGORIES[$review['category']][0] . ' · ' . $review['score'] . '/100' : 'review didn’t run') : '(already added)') . "\n";
    $added += $row['added'] ? 1 : 0;
}
echo $added . " sample applicant(s) added. Open Admin → Screening to accept or decline them.\n";
