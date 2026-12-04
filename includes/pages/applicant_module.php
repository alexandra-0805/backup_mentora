<?php

/**
 * One training module (applicant/intern/module.php?m=<key>, applicant/employee/module.php?m=<key>;
 * $pathway set there): lessons, then a quiz.
 * Self-study, in order: a module opens only after the one before it is done (mentora_module_unlocked).
 * Passing the quiz (MENTORA_QUIZ_PASS_PERCENT) marks the module done -> training_progress (with the
 * score) -> training_records via mentora_sync_training(). A failed quiz can be retaken; a passed one is closed
 * (no more attempts), and the page leads on to the next module.
 * Finishing the last module asks the agent to upload the certificate (includes/training_certificate.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/../workflow.php';
require_once __DIR__ . '/../training_content.php';
require_once __DIR__ . '/../training_certificate.php';
require_once __DIR__ . '/../hiring_progress.php';

$folder = mentora_pathway_folder($pathway ?? 'intern'); // $pathway is set by applicant/{intern,employee}/module.php
$modules = mentora_training_modules($folder);
$key = is_string($_GET['m'] ?? null) && isset($modules[$_GET['m']]) ? $_GET['m'] : (string) array_key_first($modules);
$content = mentora_module_content($key);
$self = 'applicant/' . $folder . '/module.php?m=' . $key;

if (mentora_is_post() && $content !== null) {
    $me = mentora_post_user(['applicant'], $self);
    $myFolder = mentora_pathway_folder($me['pathway']);
    $blocked = $myFolder !== $folder ? 'That module isn’t part of your pathway.'
        : mentora_step_blocked($pdo, (int) $me['id'], $me['pathway'], $folder === 'intern' ? 'Core training' : 'Training');
    if ($blocked !== null) {
        $_SESSION['flash_notice'] = $blocked;
        mentora_redirect('applicant/' . $myFolder . '/overview.php');
    }
    $doneBefore = mentora_done_modules($pdo, (int) $me['id']);
    if (!mentora_module_unlocked($modules, $doneBefore, $key)) {
        mentora_flash('Finish the modules before this one first. Modules open one at a time, in order.', 'error');
        mentora_redirect('applicant/' . $folder . '/training.php#modules');
    }
    // A passed quiz is closed for good: no new attempts once the module is done.
    if (in_array($key, $doneBefore, true)) {
        mentora_flash('You already passed this quiz. Continue to the next module.');
        mentora_redirect($self . '&l=quiz#quiz');
    }
    // The quiz opens only after every lesson was opened (lesson_views, saved when a lesson page is shown).
    $opened = $pdo->prepare('SELECT step FROM lesson_views WHERE user_id = ? AND module_key = ?');
    $opened->execute([(int) $me['id'], $key]);
    $opened = $opened->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_keys($content['lessons']) as $index) {
        if (!in_array((string) ($index + 1), $opened, true)) {
            mentora_flash('Open every lesson first. The quiz unlocks after the last lesson.', 'error');
            mentora_redirect($self . '&l=' . ($index + 1));
        }
    }
    $answers = (array) ($_POST['answer'] ?? []);
    $results = [];
    $correct = 0;
    foreach ($content['quiz'] as $index => $question) {
        $given = isset($answers[$index]) && is_numeric($answers[$index]) ? (int) $answers[$index] : null;
        $isRight = $given === $question[2];
        $correct += $isRight ? 1 : 0;
        $results[$index] = ['given' => $given, 'right' => $isRight];
    }
    $score = (int) round($correct / count($content['quiz']) * 100);
    $passed = $score >= MENTORA_QUIZ_PASS_PERCENT;
    // Every attempt is kept, with what was picked, for the attempt history below the quiz.
    $pdo->prepare('INSERT INTO quiz_attempts (user_id, module_key, score, correct, total, passed, answers) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int) $me['id'], $key, $score, $correct, count($content['quiz']), $passed ? 1 : 0, json_encode(array_values($results))]);
    $attemptId = (int) $pdo->lastInsertId();
    if ($passed) {
        $pdo->prepare('INSERT INTO training_progress (user_id, module_key, quiz_score)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE quiz_score = GREATEST(COALESCE(quiz_score, 0), VALUES(quiz_score))')
            ->execute([(int) $me['id'], $key, $score]);
        mentora_sync_training($pdo, (int) $me['id'], $me['pathway']);
        mentora_after_module_finished($pdo, mentora_person($pdo, (int) $me['id']));
        $allDone = mentora_training_complete($pdo, (int) $me['id'], $me['pathway']);
        mentora_flash('You passed with ' . $score . '%. “' . $modules[$key][0] . '” is marked as done.' . ($allDone ? ' You’ve finished every module; your certificate is on your Training page once your agent uploads it.' : ' The next module is now open.'));
    } else {
        mentora_flash('You scored ' . $score . '%. You need ' . MENTORA_QUIZ_PASS_PERCENT . '% to pass. Review the lessons, then retake the quiz.', 'error');
    }
    mentora_redirect($self . '&l=quiz&attempt=' . $attemptId . '#quiz'); // the results are shown from the saved attempt
}

$pageTitle = $modules[$key][0];
$activePage = 'training.php';
require __DIR__ . '/../applicant_layout.php';

$userId = (int) $currentUser['id'];
$signedIn = $userId > 0;
$keys = array_keys($modules);
$position = array_search($key, $keys, true);
$previous = $keys[$position - 1] ?? null;
$next = $keys[$position + 1] ?? null;
$progress = null;
$doneKeys = $signedIn ? mentora_done_modules($pdo, $userId) : [];
if ($signedIn) {
    $query = $pdo->prepare('SELECT quiz_score, completed_at FROM training_progress WHERE user_id = ? AND module_key = ?');
    $query->execute([$userId, $key]);
    $progress = $query->fetch() ?: null;
}
$attempts = [];
if ($signedIn) {
    $query = $pdo->prepare('SELECT id, score, correct, total, passed, answers, created_at FROM quiz_attempts WHERE user_id = ? AND module_key = ? ORDER BY id DESC');
    $query->execute([$userId, $key]);
    $attempts = $query->fetchAll();
}
// ?attempt=ID shows one of your attempts (just submitted, or opened from the history) with its answers locked.
$quiz = null;
$viewing = (int) ($_GET['attempt'] ?? 0);
foreach ($attempts as $number => $attempt) {
    if ((int) $attempt['id'] === $viewing) {
        $quiz = [
            'results' => json_decode((string) $attempt['answers'], true) ?: [],
            'score' => (int) $attempt['score'],
            'passed' => (bool) $attempt['passed'],
            'number' => count($attempts) - $number,
            'date' => $attempt['created_at'],
            'latest' => $number === 0,
        ];
    }
}
$unlocked = mentora_module_unlocked($modules, $doneKeys, $key);
$blocker = mentora_module_blocker($modules, $doneKeys, $key);
$nextOpen = $next !== null && mentora_module_unlocked($modules, $doneKeys, $next);
$allDone = !array_diff(array_keys($modules), $doneKeys);
// Passed (or ticked done by the agent): the quiz is closed (no more attempts).
$quizClosed = $progress !== null;
$letters = ['A', 'B', 'C', 'D'];

// One page per step, like a TESDA online course: each lesson, then the Quiz (?l=1, 2, ..., quiz).
$steps = []; // step => [short label, title]
foreach ($content['lessons'] ?? [] as $index => $lesson) {
    $steps[(string) ($index + 1)] = ['Lesson ' . ($index + 1), $lesson[0]];
}
$steps['quiz'] = ['Quiz', 'Check your understanding'];
$stepKeys = array_map('strval', array_keys($steps)); // PHP turns "1" keys into numbers; keep them as text
$askedStep = is_string($_GET['l'] ?? null) ? $_GET['l'] : '1';
$step = $viewing > 0 ? 'quiz' : (in_array($askedStep, $stepKeys, true) ? $askedStep : $stepKeys[0]);
$stepIndex = (int) array_search($step, $stepKeys, true);
$previousStep = $stepKeys[$stepIndex - 1] ?? null;
$nextStep = $stepKeys[$stepIndex + 1] ?? null;
$stepHref = static fn(string $to): string => 'module.php?m=' . rawurlencode($key) . '&amp;l=' . rawurlencode($to) . ($to === 'quiz' ? '#quiz' : '');

// Opened steps are saved, so the sidebar ticks follow the person to any device and the quiz lock can be checked.
$openedSteps = [];
if ($signedIn && $unlocked && $content) {
    if ($step !== 'quiz') {
        $pdo->prepare('INSERT IGNORE INTO lesson_views (user_id, module_key, step) VALUES (?, ?, ?)')->execute([$userId, $key, $step]);
    }
    $query = $pdo->prepare('SELECT step FROM lesson_views WHERE user_id = ? AND module_key = ?');
    $query->execute([$userId, $key]);
    $openedSteps = $query->fetchAll(PDO::FETCH_COLUMN);
}
// Lessons not opened yet. The quiz stays locked until this is empty (unless it's already passed).
$lessonsLeft = array_values(array_filter(
    $stepKeys,
    static fn(string $s): bool => ctype_digit($s) && !in_array($s, $openedSteps, true)
));
$quizLocked = !$quizClosed && $lessonsLeft;
?>
<div class="admin-heading module-heading">
    <div>
        <span class="module-eyebrow">Self-study · Module <?= $position + 1 ?> of <?= count($modules) ?> · <?= $modules[$key][1] ?> hour</span>
        <h1><?= mentora_h($modules[$key][0]) ?></h1>
        <p><?= mentora_h($content['summary'] ?? '') ?></p>
    </div>
    <div class="admin-actions">
        <span class="badge <?= $progress ? '' : ($unlocked ? 'info' : 'locked') ?>"><?= $progress
            ? 'Complete' . ($progress['quiz_score'] !== null ? ' · ' . (int) $progress['quiz_score'] . '%' : '')
            : ($unlocked ? 'In progress' : 'Locked') ?></span>
    </div>
</div>
<?= mentora_flash_html() ?>
<?php if (!$unlocked): ?>
    <section class="pathway-card module-locked">
        <h3>This module is locked</h3>
        <p>Modules open one at a time. Finish “<?= mentora_h($modules[$blocker][0]) ?>” and pass its quiz to unlock the next one.</p>
        <a class="admin-btn primary" href="module.php?m=<?= mentora_h($blocker) ?>">Go to <?= mentora_h($modules[$blocker][0]) ?></a>
        <a class="admin-btn" href="training.php">All modules</a>
    </section>
<?php elseif (!$content): ?>
    <section class="pathway-card"><p>This module’s lessons aren’t available yet. <a href="training.php">Back to training</a></p></section>
<?php else: ?>
<div class="module-layout">
    <nav class="module-nav pathway-card" aria-label="In this module">
        <strong>In this module</strong>
        <?php // Ticks: steps opened (lesson_views); the quiz is ticked once passed, and greyed out while locked. ?>
        <ol class="module-steps">
            <?php foreach ($steps as $stepKey => [$label, $title]):
                $stepKey = (string) $stepKey;
                $isCurrent = $stepKey === $step;
                $isDone = $stepKey === 'quiz' ? $quizClosed : in_array($stepKey, $openedSteps, true);
                $isLocked = $stepKey === 'quiz' && $quizLocked; ?>
            <li class="<?= trim(($isCurrent ? 'is-current ' : '') . ($isDone ? 'is-done ' : '') . ($isLocked ? 'is-locked' : '')) ?>">
                <a href="<?= $stepHref($stepKey) ?>"<?= $isCurrent ? ' aria-current="page"' : '' ?><?= $isLocked ? ' title="Open every lesson to unlock the quiz"' : '' ?>><?= mentora_h($stepKey === 'quiz' ? $label : $title) ?><?= $isLocked ? ' <small>· locked</small>' : '' ?></a>
            </li>
            <?php endforeach; ?>
        </ol>
        <a class="admin-btn" href="training.php">← All modules</a>
    </nav>
    <div class="module-body">
        <div class="module-progress">
            <span>Step <?= $stepIndex + 1 ?> of <?= count($steps) ?> · <?= mentora_h($steps[$step][0]) ?></span>
            <div class="bar"><i style="width:<?= round(($stepIndex + 1) / count($steps) * 100) ?>%"></i></div>
        </div>
        <?php if (ctype_digit($step)): [$title, $intro, $points, $tip] = $content['lessons'][(int) $step - 1]; ?>
            <section class="pathway-card module-lesson" id="lesson-<?= mentora_h($step) ?>">
                <span class="module-eyebrow">Lesson <?= mentora_h($step) ?> of <?= count($content['lessons']) ?></span>
                <h2><?= mentora_h($title) ?></h2>
                <p><?= mentora_h($intro) ?></p>
                <ul><?php foreach ($points as $point): ?><li><?= mentora_h($point) ?></li><?php endforeach; ?></ul>
                <?php if ($tip): ?><p class="module-tip"><strong>Tip</strong><?= mentora_h($tip) ?></p><?php endif; ?>
            </section>
        <?php elseif ($quizLocked): ?>
        <?php // Quiz locked: every lesson must be opened first. ?>
        <section class="pathway-card module-locked" id="quiz">
            <h3>The quiz is locked</h3>
            <p>Open every lesson in this module first. The quiz unlocks after the last one. Lessons still to open:</p>
            <ul class="quiz-lessons-left">
                <?php foreach ($lessonsLeft as $left): ?>
                    <li><a href="<?= $stepHref($left) ?>"><?= mentora_h($steps[$left][0] . ': ' . $steps[$left][1]) ?></a></li>
                <?php endforeach; ?>
            </ul>
            <a class="admin-btn primary" href="<?= $stepHref($lessonsLeft[0]) ?>">Go to <?= mentora_h($steps[$lessonsLeft[0]][0]) ?></a>
        </section>
        <?php else: ?>
        <section class="pathway-card module-quiz" id="quiz">
            <h3>Check your understanding</h3>
            <p><?= $quizClosed
                ? 'You passed this quiz, so it’s closed now. Continue to the next module.'
                : count($content['quiz']) . ' questions · pass with ' . MENTORA_QUIZ_PASS_PERCENT . '% to complete this module.' ?></p>
            <?php if ($quiz): ?>
                <p class="quiz-attempt-label">Attempt #<?= $quiz['number'] ?> · <?= date('d M Y, g:i A', strtotime($quiz['date'])) ?><?= $quiz['latest'] ? ' · latest' : '' ?></p>
                <div class="quiz-score <?= $quiz['passed'] ? 'is-pass' : 'is-fail' ?>"><strong><?= (int) $quiz['score'] ?>%</strong><?= $quiz['passed']
                    ? 'Passed. Module complete.'
                    : 'Not passed.' . ($quizClosed ? '' : ' Review the lessons, then retake the quiz.') ?>
                </div>
            <?php elseif ($quizClosed): ?>
                <?php // Passed, and no attempt opened: no questions, just the result (the pager below leads on). ?>
                <div class="quiz-score is-pass"><?php if ($progress['quiz_score'] !== null): ?><strong><?= (int) $progress['quiz_score'] ?>%</strong><?php endif; ?>Passed. Module complete.</div>
            <?php endif; ?>
            <?php if ($quiz || !$quizClosed): ?>
            <?php // autocomplete="off": the browser doesn't refill the last attempt's answers on a fresh quiz. ?>
            <form method="post" action="module.php?m=<?= mentora_h($key) ?>&amp;l=quiz" autocomplete="off">
                <?= mentora_csrf_field() ?>
                <?php foreach ($content['quiz'] as $index => [$question, $options, $answer, $why]):
                    $result = $quiz['results'][$index] ?? null; ?>
                    <fieldset class="quiz-question<?= $result ? ($result['right'] ? ' is-right' : ' is-wrong') : '' ?>">
                        <legend><?= $index + 1 ?>. <?= mentora_h($question) ?></legend>
                        <?php foreach ($options as $optionIndex => $option):
                            // Only the option they picked is marked: green when right, red when wrong. The right answer stays hidden.
                            $picked = $result && $result['given'] === $optionIndex;
                            $mark = $picked ? ($result['right'] ? ' is-answer' : ' is-chosen') : ''; ?>
                            <label class="quiz-option<?= $mark ?>"><input type="radio"
                                name="answer[<?= $index ?>]"
                                value="<?= $optionIndex ?>"
                                required<?= $picked ? ' checked' : '' ?><?= $quiz ? ' disabled' : '' ?>> <b><?= $letters[$optionIndex] ?></b> <span><?= mentora_h($option) ?></span></label>
                        <?php endforeach; ?>
                        <?php if ($result): ?>
                        <p class="quiz-why"><?= $result['right'] ? '✓ Correct. ' . mentora_h($why) : '✗ Incorrect. Review the lessons and try again.' ?></p>
                        <?php endif; ?>
                    </fieldset>
                <?php endforeach; ?>
                <?php if ($quizClosed): ?>
                    <?php // Passed: no retake (the pager below leads on to the next module). ?>
                <?php elseif ($quiz): ?>
                    <?php // Not passed yet: answers are locked; retaking loads a blank quiz (the attempt stays in the history). ?>
                    <a class="admin-btn primary" href="<?= $stepHref('quiz') ?>">Retake quiz</a>
                <?php else: ?>
                    <button class="admin-btn primary" type="submit"<?= $signedIn ? '' : ' disabled' ?>>Submit answers</button>
                <?php endif; ?>
                <?php if (!$signedIn): ?><p class="panel-subtitle"><a href="../../auth/signin.php">Sign in</a> to take the quiz.</p><?php endif; ?>
            </form>
            <?php endif; ?>
            <?php if ($attempts): ?>
                <div class="quiz-history" id="quiz-history">
                    <h4>Your attempts</h4>
                    <table class="admin-table">
                        <thead><tr><th>Attempt</th><th>Date</th><th>Score</th><th>Result</th><th>Answers</th></tr></thead>
                        <tbody>
                        <?php foreach ($attempts as $number => $attempt): $isViewing = (int) $attempt['id'] === $viewing && $quiz; ?>
                            <tr<?= $isViewing ? ' class="is-viewing" aria-current="true"' : '' ?>>
                                <td>#<?= count($attempts) - $number ?></td>
                                <td><?= date('d M Y, g:i A', strtotime($attempt['created_at'])) ?></td>
                                <td><?= (int) $attempt['score'] ?>% <small class="panel-subtitle">(<?= (int) $attempt['correct'] ?> of <?= (int) $attempt['total'] ?>)</small></td>
                                <td><span class="badge <?= $attempt['passed'] ? '' : 'danger' ?>"><?= $attempt['passed'] ? 'Passed' : 'Not passed' ?></span></td>
                                <td><?php if ($isViewing): ?><small class="panel-subtitle">Showing above</small>
                                    <?php elseif ($attempt['answers'] !== null): ?><a href="module.php?m=<?= mentora_h($key) ?>&amp;l=quiz&amp;attempt=<?= (int) $attempt['id'] ?>#quiz">View answers</a>
                                    <?php else: ?><small class="panel-subtitle">Not saved</small><?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php // Previous / Next step inside this module; on the first and last step they lead to the other modules. ?>
        <div class="module-pager">
            <?php if ($previousStep !== null): ?><a class="admin-btn"
                href="<?= $stepHref($previousStep) ?>">← <?= mentora_h($steps[$previousStep][0]) ?></a>
            <?php elseif ($previous): ?><a class="admin-btn"
                href="module.php?m=<?= mentora_h($previous) ?>">← <?= mentora_h($modules[$previous][0]) ?></a><?php else: ?><span></span><?php endif; ?>
            <?php if ($nextStep !== null): ?><a class="admin-btn primary"
                href="<?= $stepHref($nextStep) ?>">Next: <?= mentora_h($steps[$nextStep][0]) ?> →</a>
            <?php elseif ($next && $nextOpen): ?><a class="admin-btn primary"
                href="module.php?m=<?= mentora_h($next) ?>"><?= mentora_h($modules[$next][0]) ?> →</a>
            <?php elseif ($next): ?><span class="admin-btn is-locked" aria-disabled="true"><?= mentora_h($modules[$next][0]) ?> · pass this quiz to unlock</span>
            <?php else: ?><a class="admin-btn primary"
                href="training.php<?= $allDone ? '#certificate' : '' ?>"><?= $allDone ? 'Get your certificate' : 'Back to training' ?></a><?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../applicant_footer.php'; ?>
