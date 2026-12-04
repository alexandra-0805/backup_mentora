<?php

/**
 * Step order, kept by the database itself.
 *
 * The steps (the same ones as includes/hiring_progress.php):
 *   Employee VA  1 Application  2 Screening      3 Evaluation     4 Interview & offer  5 Training         6 Department
 *   Intern       1 Application  2 Core training  3 AI assessment  4 Evaluation         5 Team assignment  6 Task reporting
 *
 * Each trigger below stops a save that belongs to a later step while an earlier one isn't done, wherever the save
 * comes from (a page, a bug, phpMyAdmin). The pages check the same order first and show a friendly message.
 *
 * - Only new saves are checked. Rows saved before these rules stay as they are (tools/repair_steps.php fixes them),
 *   so a page never breaks because of old data.
 * - Some hosts don't allow triggers (free hosting usually doesn't). There the pages still keep the order.
 * - Changing a rule? Raise MENTORA_STEP_RULES_VERSION: the old triggers are replaced on the next page load.
 */

declare(strict_types=1);

const MENTORA_STEP_RULES_VERSION = 5; // 2: end-of-day reports open at every step; 3: they open with training; 5: messages say "assessment" / "review" without "AI"

/** SQL that is true when the first $count steps of $pathway are done for the person whose id is $id (an SQL expression). */
function mentora_step_rule_sql(string $pathway, int $count, string $id): string
{
    $application = "EXISTS (SELECT 1 FROM applications sa WHERE sa.user_id = $id)";
    $training = "EXISTS (SELECT 1 FROM training_records st WHERE st.user_id = $id
        AND (st.status = 'completed' OR (st.modules_total > 0 AND st.modules_completed >= st.modules_total)))";
    $evaluation = "EXISTS (SELECT 1 FROM evaluations se WHERE se.user_id = $id AND se.status = 'published')";
    $department = "EXISTS (SELECT 1 FROM users su WHERE su.id = $id AND su.department_id IS NOT NULL)";

    $steps = $pathway === 'internship'
        ? [
            $application,
            $training,
            "EXISTS (SELECT 1 FROM ai_assessments sx WHERE sx.user_id = $id)",
            $evaluation,
            $department,
        ]
        : [
            $application,
            "EXISTS (SELECT 1 FROM applications sa WHERE sa.user_id = $id AND sa.status = 'approved')
                AND EXISTS (SELECT 1 FROM ai_reviews sr WHERE sr.user_id = $id)",
            $evaluation,
            "EXISTS (SELECT 1 FROM applications sa WHERE sa.user_id = $id AND sa.offer_accepted_at IS NOT NULL)",
            $training,
            $department,
        ];

    return implode(' AND ', array_slice($steps, 0, $count));
}

/** Every trigger: name => [timing and event, table, body]. */
function mentora_step_triggers(): array
{
    $stop = static fn(string $message): string => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message';";
    // "This row's person is an applicant on $pathway and their first $count steps aren't all done."
    $early = static fn(string $pathway, int $count): string =>
        "EXISTS (SELECT 1 FROM users sp WHERE sp.id = NEW.user_id AND sp.role = 'applicant' AND sp.pathway = '$pathway')
         AND NOT (" . mentora_step_rule_sql($pathway, $count, 'NEW.user_id') . ')';
    $rule = static fn(string $condition, string $message): string => "IF $condition THEN " . $stop($message) . ' END IF;';
    $isEmployee = "EXISTS (SELECT 1 FROM users sp WHERE sp.id = NEW.user_id AND sp.role = 'applicant' AND sp.pathway = 'employee_va')";

    $evaluation = $rule($early('employee_va', 2), 'Step order: finish Screening before Evaluation.')
        . $rule($early('internship', 3), 'Step order: finish the Assessment before Evaluation.');
    $newDepartment = "NEW.role = 'applicant' AND NEW.department_id IS NOT NULL";
    $moduleCount = '(SELECT COUNT(*) FROM training_progress sm WHERE sm.user_id = NEW.user_id)';

    return [
        // Step 1: an employee's application always starts as pending, with no offer.
        'applications_ins' => ['BEFORE INSERT', 'applications',
            $rule("(NEW.status = 'approved' OR NEW.offer_accepted_at IS NOT NULL) AND $isEmployee",
                'Step order: a new application starts as pending.')],
        // Step 2 (accepting) needs the AI review; step 4 (the offer) needs the steps before it; no going back after the offer.
        'applications_upd' => ['BEFORE UPDATE', 'applications',
            $rule('NEW.user_id <> OLD.user_id', 'Step order: an application can not be moved to another person.')
            . $rule("NEW.status = 'approved' AND OLD.status <> 'approved' AND $isEmployee
                    AND NOT EXISTS (SELECT 1 FROM ai_reviews sr WHERE sr.user_id = NEW.user_id)",
                'Step order: the review comes before the HR decision.')
            . $rule("NEW.offer_accepted_at IS NOT NULL AND OLD.offer_accepted_at IS NULL
                    AND (NEW.status <> 'approved' OR (" . $early('employee_va', 3) . '))',
                'Step order: finish Evaluation before the offer.')
            . $rule("OLD.status = 'approved' AND NEW.status <> 'approved' AND NEW.offer_accepted_at IS NOT NULL",
                'Step order: the offer was already accepted.')],
        'evaluations_ins' => ['BEFORE INSERT', 'evaluations', $evaluation],
        'evaluations_upd' => ['BEFORE UPDATE', 'evaluations',
            "IF NEW.status = 'published' AND OLD.status <> 'published' THEN $evaluation END IF;"
            . $rule("OLD.status = 'published' AND NEW.status <> 'published'", 'Step order: a published evaluation stays published.')],
        'training_progress_ins' => ['BEFORE INSERT', 'training_progress',
            $rule($early('employee_va', 4), 'Step order: finish Interview and offer before Training.')
            . $rule($early('internship', 1), 'Step order: submit the application before Training.')],
        // Training counts as done only from modules really finished.
        'training_records_ins' => ['BEFORE INSERT', 'training_records',
            $rule("NEW.modules_completed > $moduleCount OR (NEW.status = 'completed' AND NEW.modules_completed < NEW.modules_total)",
                'Step order: training is done only when its modules are finished.')],
        'training_records_upd' => ['BEFORE UPDATE', 'training_records',
            $rule("(NEW.modules_completed > OLD.modules_completed AND NEW.modules_completed > $moduleCount)
                    OR (NEW.status = 'completed' AND OLD.status <> 'completed' AND NEW.modules_completed < NEW.modules_total)",
                'Step order: training is done only when its modules are finished.')],
        'ai_assessments_ins' => ['BEFORE INSERT', 'ai_assessments',
            $rule($early('internship', 2), 'Step order: finish Core training before the Assessment.')],
        // Department / team: only from "none" to "one" is a step. Moving someone to another department is always allowed.
        'users_ins' => ['BEFORE INSERT', 'users',
            $rule($newDepartment, 'Step order: a new applicant has no department yet.')],
        'users_upd' => ['BEFORE UPDATE', 'users',
            "IF $newDepartment AND (OLD.department_id IS NULL OR OLD.role <> 'applicant' OR OLD.pathway <> NEW.pathway) THEN "
            . $rule("NEW.pathway = 'employee_va' AND NOT (" . mentora_step_rule_sql('employee_va', 5, 'NEW.id') . ')',
                'Step order: finish Training before Department.')
            . $rule("NEW.pathway = 'internship' AND NOT (" . mentora_step_rule_sql('internship', 4, 'NEW.id') . ')',
                'Step order: finish Evaluation before Team assignment.')
            . ' END IF;'],
        // End-of-day reports open with training (employees: Training, interns: Core training), then every day.
        // Only new reports are checked: resending a returned report is an update, and its day was already allowed.
        'work_reports_ins' => ['BEFORE INSERT', 'work_reports',
            $rule($early('employee_va', 4), 'Step order: end-of-day reports open when you reach Training.')
            . $rule($early('internship', 1), 'Step order: end-of-day reports open when you reach Core training.')],
    ];
}

/** Add the triggers that are missing and drop older versions. Never stops the site: a failure is logged. */
function mentora_install_step_rules(PDO $pdo): void
{
    try {
        $prefix = 'steps_v' . MENTORA_STEP_RULES_VERSION . '_';
        $wanted = [];
        foreach (mentora_step_triggers() as $name => $trigger) {
            $wanted[$prefix . $name] = $trigger;
        }
        // Asked one by one, which is quick; listing all triggers opens every table (about 35 ms on each page load).
        $missing = array_filter($wanted, static function (string $name) use ($pdo): bool {
            try {
                $pdo->query("SHOW CREATE TRIGGER $name")->closeCursor();
                return false;
            } catch (PDOException) {
                return true;
            }
        }, ARRAY_FILTER_USE_KEY);
        if (!$missing) {
            return; // all in place
        }
        foreach ($missing as $name => [$event, $table, $body]) {
            $pdo->exec("CREATE TRIGGER IF NOT EXISTS $name $event ON $table FOR EACH ROW BEGIN $body END");
        }
        $have = $pdo->query("SHOW TRIGGERS WHERE `Trigger` LIKE 'steps\\_v%'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff($have, array_keys($wanted)) as $old) {
            $pdo->exec("DROP TRIGGER IF EXISTS `$old`");
        }
    } catch (Throwable $exception) {
        if (random_int(1, 100) === 1) { // tried on every page load: log only now and then
            error_log("Mentora schema: this host doesn't allow the step-order triggers (the pages still keep the order): " . $exception->getMessage());
        }
    }
}
