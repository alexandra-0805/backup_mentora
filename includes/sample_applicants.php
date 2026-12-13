<?php
/*
 * Sample Employee VA applicants for Admin → Screening, so HR can practise Accept / Decline and give the
 * screening brain (ai/brain/) the decisions it learns from (at least 5 accepted and 5 declined).
 * Added and removed from the Mentora Brain page (admin/brain.php, which also works on the live site) or with
 * tools/sample_applicants.php on localhost.
 *
 * The samples are fictional. Each email ends in @sample.example.com (a reserved domain: no mail can reach it),
 * which is how they're recognised and removed. Nobody knows their passwords, so they can't sign in, and accepting
 * one doesn't notify the department's agent (admin/screening.php). The profiles range from strong to weak.
 */

declare(strict_types=1);

require_once __DIR__ . '/screening.php';

const MENTORA_SAMPLE_DOMAIN = '@sample.example.com';

/** [first, last, desired role, education, years of experience, mobile, location, skills / experience] */
const MENTORA_SAMPLE_APPLICANTS = [
    ['Marco', 'Villanueva', 'Web Development', 'bachelor', 4, '+63 917 555 0101', 'Quezon City, Metro Manila',
        'Front-end and PHP developer. HTML, CSS, JavaScript, PHP and WordPress. Built responsive design sites for 12 small business clients, '
        . 'manage code with Git, and handle on-page SEO. 4 years remote work with US clients.'],
    ['Patricia', 'Dela Cruz', 'Bookkeeping', 'bachelor', 5, '+63 917 555 0102', 'Makati City, Metro Manila',
        'BS Accountancy. 5 years bookkeeping for US small businesses in QuickBooks and Xero. Invoicing, payroll, bank reconciliation, '
        . 'monthly financial reporting in Microsoft Excel, and tax preparation support during filing season.'],
    ['Joanna', 'Mercado', 'Social Media Management', 'bachelor', 3, '+63 917 555 0103', 'Cebu City, Cebu',
        'Social media management for 6 brands: content calendars, content writing and copywriting, Canva graphics, Facebook ads with weekly reports, '
        . 'and email marketing campaigns in Mailchimp. Grew one client page from 2k to 18k followers.'],
    ['Daniel', 'Ramos', 'Medical Virtual Assistant (Client intake)', 'bachelor', 3, '+63 917 555 0104', 'Davao City, Davao del Sur',
        'BS Nursing. 3 years as a medical VA for a US clinic: client intake, calendar management, email management, customer service on calls, '
        . 'medical records in an EHR, and strict data privacy (HIPAA trained).'],
    ['Andrea', 'Santiago', 'Coaching Client Support (Onboarding & Scheduling)', 'bachelor', 2, '+63 917 555 0105', 'Pasig City, Metro Manila',
        'Executive assistant for two business coaches: client onboarding, calendar management, email management, customer service, '
        . 'community management of a 900-member Facebook group, content writing for newsletters, and Canva slides.'],
    ['Kevin', 'Bautista', 'General Virtual Assistant (Admin support)', 'high_school', 0, '+63 917 555 0106', 'Batangas City, Batangas',
        'I am a fast learner and hardworking. I can use Facebook and type fast. No work experience yet but willing to learn anything.'],
    ['Liza', 'Fernandez', 'Web Development', 'college_undergrad', 0, '+63 917 555 0107', 'Antipolo City, Rizal',
        'I want to learn web development. I watched some YouTube tutorials about HTML.'],
    ['Ryan', 'Gonzales', 'Data Entry', 'high_school', 1, '+63 917 555 0108', 'Lucena City, Quezon',
        'Encoder in a small store for 1 year. Basic typing. Looking for any online job I can do from home.'],
    ['Camille', 'Torres', 'Accounting Assistant', 'vocational', 0, '+63 917 555 0109', 'Iloilo City, Iloilo',
        'TESDA bookkeeping NC III certificate. Know basic Microsoft Excel. No client experience yet.'],
    ['Jerome', 'Aquino', 'Online Ads (Facebook / Google Ads)', 'college_undergrad', 1, '+63 917 555 0110', 'Baguio City, Benguet',
        'Ran Facebook ads for my cousin’s online shop for a few months. Can make posts in Canva.'],
];

function mentora_is_sample_email(string $email): bool
{
    return str_ends_with(mb_strtolower($email), MENTORA_SAMPLE_DOMAIN);
}

/** How many sample applicants are in the database now. */
function mentora_sample_applicant_count(PDO $pdo): int
{
    $query = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'applicant' AND email LIKE ?");
    $query->execute(['%' . MENTORA_SAMPLE_DOMAIN]);

    return (int) $query->fetchColumn();
}

/**
 * Add the samples that aren't there yet, each with its AI review so it shows in Screening.
 * Returns [['name', 'added' => bool, 'review' => saved review or null], ...].
 */
function mentora_add_sample_applicants(PDO $pdo): array
{
    $exists = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
    $addUser = $pdo->prepare("INSERT INTO users (first_name, last_name, email, email_verified_at, pathway, password_hash, role, status, created_at)
        VALUES (?, ?, ?, ?, 'employee_va', ?, 'applicant', 'active', ?)");
    $addApplication = $pdo->prepare("INSERT INTO applications (user_id, submission_mode, mobile, location, desired_role, education, experience_years, skills, status, created_at)
        VALUES (?, 'form', ?, ?, ?, ?, ?, ?, 'pending', ?)");
    $results = [];

    foreach (MENTORA_SAMPLE_APPLICANTS as $i => [$first, $last, $role, $education, $years, $mobile, $location, $skills]) {
        $email = str_replace(' ', '', mb_strtolower($first . '.' . $last)) . MENTORA_SAMPLE_DOMAIN;
        $exists->execute([$email]);
        if ($exists->fetchColumn()) {
            $results[] = ['name' => "$first $last", 'added' => false, 'review' => null];
            continue;
        }
        // Spread over the last few days, oldest first, so Screening shows a realistic order.
        $appliedAt = date('Y-m-d H:i:s', time() - (count(MENTORA_SAMPLE_APPLICANTS) - $i) * 5 * 3600);
        $pdo->beginTransaction();
        $addUser->execute([$first, $last, $email, $appliedAt, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $appliedAt]);
        $userId = (int) $pdo->lastInsertId();
        $pdo->prepare("UPDATE users SET user_code = CONCAT('EMP-', IF(id < 10000, LPAD(id, 4, '0'), id)) WHERE id = ? AND user_code IS NULL")->execute([$userId]);
        $addApplication->execute([$userId, $mobile, $location, $role, $education, $years, $skills, $appliedAt]);
        $pdo->commit();
        // No notifications: nobody reads a sample's inbox.
        $results[] = ['name' => "$first $last", 'added' => true, 'review' => mentora_ai_review_application($pdo, $userId, false)];
    }

    return $results;
}

/** Delete every sample applicant and what they left behind. Returns the names removed. */
function mentora_remove_sample_applicants(PDO $pdo): array
{
    $find = $pdo->prepare("SELECT id, first_name, last_name FROM users WHERE role = 'applicant' AND email LIKE ?");
    $find->execute(['%' . MENTORA_SAMPLE_DOMAIN]);
    $removed = [];
    $pdo->beginTransaction();
    foreach ($find->fetchAll() as $person) {
        // A decline's archive entry only loses its owner when the account goes, so it's removed here.
        $pdo->prepare('DELETE FROM archive WHERE owner_id = ?')->execute([$person['id']]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$person['id']]); // application, AI review, own notifications follow
        $removed[] = $person['first_name'] . ' ' . $person['last_name'];
    }
    $pdo->commit();

    return $removed;
}
