<?php

declare(strict_types=1);

$requestHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
$runningLocally = PHP_SAPI === 'cli' || in_array($requestHost, ['', 'localhost', '127.0.0.1', '[::1]'], true);
$localConfigFile = __DIR__ . '/config.local.php';
$localConfig = (!$runningLocally && is_file($localConfigFile)) ? require $localConfigFile : [];
$localConfig = is_array($localConfig) ? $localConfig : [];
$dbConfig = is_array($localConfig['db'] ?? null) ? $localConfig['db'] : [];
$appConfig = is_array($localConfig['app'] ?? null) ? $localConfig['app'] : [];

// Live site: never print PHP errors to visitors (they go to the server's error log instead).
if (!$runningLocally) {
    ini_set('display_errors', !empty($appConfig['debug']) ? '1' : '0');
    ini_set('log_errors', '1');
}

// Hosts that end HTTPS at a proxy pass the original scheme in a header; treat those requests as HTTPS
// so secure session cookies, email links and the Google sign-in address all use https://.
if (empty($_SERVER['HTTPS']) && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
    $_SERVER['HTTPS'] = 'on';
}

// Public address for links in emails (mentora_app_url), e.g. https://alexawebsite.free.nf
if (!getenv('MENTORA_APP_URL') && !empty($appConfig['url'])) {
    putenv('MENTORA_APP_URL=' . rtrim((string) $appConfig['url'], '/'));
}

$dbHost = getenv('MENTORA_DB_HOST') ?: (string) ($dbConfig['host'] ?? '127.0.0.1');
$dbPort = getenv('MENTORA_DB_PORT') ?: (string) ($dbConfig['port'] ?? '3306');
$dbName = getenv('MENTORA_DB_NAME') ?: (string) ($dbConfig['name'] ?? 'backup_mentora_db');
$dbUser = getenv('MENTORA_DB_USER') ?: (string) ($dbConfig['user'] ?? 'root');
$dbPassword = getenv('MENTORA_DB_PASSWORD') ?: (string) ($dbConfig['password'] ?? '');

$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName);

try {
    $pdo = new PDO($dsn, $dbUser, $dbPassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Mentora runs on Philippine time: PHP dates and MySQL NOW() / CURDATE() / TIMESTAMP columns agree
    // (attendance, report dates) whatever time zone the server itself uses.
    date_default_timezone_set('Asia/Manila');
    $pdo->exec("SET time_zone = '+08:00'");

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            first_name VARCHAR(80) NOT NULL,
            last_name VARCHAR(80) NOT NULL,
            email VARCHAR(190) NOT NULL UNIQUE,
            pathway ENUM("employee_va", "internship") NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM("applicant", "agent", "admin") NOT NULL DEFAULT "applicant",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS password_resets (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_password_resets_user
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS departments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL UNIQUE,
            description VARCHAR(255) NOT NULL DEFAULT "",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $userColumns = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('department_id', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN department_id INT UNSIGNED NULL AFTER role');
    }
    if (!in_array('user_code', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN user_code VARCHAR(20) NULL AFTER id, ADD UNIQUE KEY uq_users_user_code (user_code)');
    }
    // Profile photo, relative to the app root (uploads/avatars/...); NULL shows initials instead.
    if (!in_array('avatar_path', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN avatar_path VARCHAR(190) NULL AFTER department_id');
    }
    // Sign-in name chosen when the applicant confirms their account (stored lowercase; email still works too).
    if (!in_array('username', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN username VARCHAR(40) NULL AFTER email, ADD UNIQUE KEY uq_users_username (username)');
    }
    // Application approval: pending (waiting for HR) -> approved (confirmation link sent) -> active (username
    // and password created), or rejected. Only active accounts can sign in. Existing accounts are active.
    if (!in_array('status', $userColumns, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN status ENUM('pending', 'approved', 'active', 'rejected') NOT NULL DEFAULT 'active' AFTER role");
    }
    // One-time confirmation links an HR admin sends to approved applicants (auth/activate.php).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS account_invites (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            created_by INT UNSIGNED NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_account_invites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_account_invites_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Email confirmation right after applying (auth/verify_email.php): NULL = the applicant hasn't clicked
    // the link yet. Everyone who existed before this step counts as confirmed.
    if (!in_array('email_verified_at', $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL AFTER email');
        $pdo->exec('UPDATE users SET email_verified_at = created_at');
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS email_verifications (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_email_verifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // The email carries a 6-digit code instead of a link (links to free-hosting domains get filtered as spam):
    // the applicant types it on the sign-up or Track page. attempts = wrong tries; too many and the code stops working.
    if (!in_array('code_hash', $pdo->query('SHOW COLUMNS FROM email_verifications')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE email_verifications
            ADD COLUMN code_hash CHAR(64) NULL AFTER token_hash,
            ADD COLUMN attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER code_hash');
    }
    // Backup for when the approval link won't open: on Activate your account (auth/activate.php) the approved
    // applicant asks for a 6-digit activation code, which comes in its own email. attempts = wrong tries on this
    // code; code_sent_at = when it was emailed (codes last 30 minutes, at most one email a minute).
    $inviteColumns = $pdo->query('SHOW COLUMNS FROM account_invites')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('code_hash', $inviteColumns, true)) {
        $pdo->exec('ALTER TABLE account_invites
            ADD COLUMN code_hash CHAR(64) NULL AFTER token_hash,
            ADD COLUMN attempts TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER code_hash');
    }
    if (!in_array('code_sent_at', $inviteColumns, true)) {
        $pdo->exec('ALTER TABLE account_invites ADD COLUMN code_sent_at DATETIME NULL AFTER attempts');
    }
    // Give every user without a code one: role prefix + their id, e.g. ADM-0001, AGT-0002, INT-0003, EMP-0004.
    // Covers app sign-ups and rows added by hand (e.g. in phpMyAdmin). The id part keeps codes unique.
    $pdo->exec(
        "UPDATE users
         SET user_code = CONCAT(
             CASE WHEN role = 'admin' THEN 'ADM' WHEN role = 'agent' THEN 'AGT' WHEN pathway = 'internship' THEN 'INT' ELSE 'EMP' END,
             '-', IF(id < 10000, LPAD(id, 4, '0'), id))
         WHERE user_code IS NULL"
    );
    // Mentora's client departments: name => [description, required skills]. Added only to an empty list; HR adds,
    // edits and deletes them in admin/department.php (so a deleted department doesn't come back).
    $clientDepartments = [
        'Universal Tax Professionals' => [
            'Tax preparation, bookkeeping, payroll and financial reports for a tax practice',
            'Bookkeeping, Tax preparation, QuickBooks, Xero, Microsoft Excel, Invoicing, Payroll, Financial reporting',
        ],
        'Omis Digital Agency' => [
            'Social media, content, ads and email campaigns for a digital marketing agency',
            'Social media management, Content writing, Copywriting, Canva, Email marketing, SEO, Facebook ads',
        ],
        'Rebecca Therapy Group' => [
            'Client intake, scheduling and admin support for a therapy practice',
            'Client intake, Calendar management, Email management, Customer service, Data privacy, Medical records',
        ],
        'Luminary Collective Coaching' => [
            'Client onboarding, scheduling, content and community support for a coaching business',
            'Calendar management, Client onboarding, Email management, Customer service, Content writing, Canva, Community management',
        ],
        'Arkiste' => [
            'Websites, web apps, site maintenance and tech support',
            'HTML, CSS, JavaScript, PHP, WordPress, Responsive design, Git, SEO',
        ],
    ];
    if ((int) $pdo->query('SELECT COUNT(*) FROM departments')->fetchColumn() === 0) {
        $addDepartment = $pdo->prepare('INSERT IGNORE INTO departments (name, description) VALUES (?, ?)');
        foreach ($clientDepartments as $departmentName => [$about]) {
            $addDepartment->execute([$departmentName, $about]);
        }
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS training_records (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            modules_completed TINYINT UNSIGNED NOT NULL DEFAULT 0,
            modules_total TINYINT UNSIGNED NOT NULL DEFAULT 12,
            hours_logged DECIMAL(6,1) NOT NULL DEFAULT 0,
            status ENUM("in_training", "completed", "on_hold") NOT NULL DEFAULT "in_training",
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_training_user (user_id),
            CONSTRAINT fk_training_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS evaluations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            review_type VARCHAR(80) NOT NULL DEFAULT "Midpoint evaluation",
            score DECIMAL(3,1) NULL,
            status ENUM("draft", "pending", "published") NOT NULL DEFAULT "pending",
            due_date DATE NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_evaluations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS documents (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            owner_id INT UNSIGNED NULL,
            category VARCHAR(80) NOT NULL DEFAULT "Training resources",
            status ENUM("published", "draft", "in_review") NOT NULL DEFAULT "draft",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_documents_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS applications (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            mobile VARCHAR(40) NULL,
            location VARCHAR(190) NULL,
            school VARCHAR(190) NULL,
            course VARCHAR(190) NULL,
            required_hours SMALLINT UNSIGNED NULL,
            desired_role VARCHAR(190) NULL,
            start_date DATE NULL,
            interest VARCHAR(120) NULL,
            skills TEXT NULL,
            status ENUM("pending", "approved", "rejected") NOT NULL DEFAULT "pending",
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_applications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS notifications (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NULL,
            title VARCHAR(190) NOT NULL,
            body TEXT NOT NULL,
            read_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Where a notification leads when clicked (a page inside Mentora, relative to the app root,
    // e.g. "admin/applications.php?view=pending"); NULL = not clickable. Opened via account/notification.php.
    $notificationColumns = $pdo->query('SHOW COLUMNS FROM notifications')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('link', $notificationColumns, true)) {
        $pdo->exec('ALTER TABLE notifications ADD COLUMN link VARCHAR(255) NULL AFTER body');
        $pdo->exec("UPDATE notifications SET link = 'admin/applications.php?view=pending' WHERE title LIKE 'New application:%'");
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sender_id INT UNSIGNED NULL,
            recipient_id INT UNSIGNED NULL,
            subject VARCHAR(190) NOT NULL,
            body TEXT NOT NULL,
            read_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_messages_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Files, images and GIFs sent with a message (account/messages.php). Uploaded files live in
    // uploads/messages/ (not directly reachable) and are served by account/attachment.php after an
    // access check; a GIF from GIPHY is stored as its URL.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS message_attachments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            message_id BIGINT UNSIGNED NOT NULL,
            kind ENUM("image", "file", "gif") NOT NULL,
            stored_name VARCHAR(80) NULL,
            url VARCHAR(500) NULL,
            original_name VARCHAR(190) NOT NULL DEFAULT "",
            mime VARCHAR(120) NOT NULL DEFAULT "",
            size INT UNSIGNED NOT NULL DEFAULT 0,
            width SMALLINT UNSIGNED NULL,
            height SMALLINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_message_attachments_message (message_id),
            CONSTRAINT fk_message_attachments_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Who has read an announcement (a message with recipient_id NULL goes to everyone, so its
    // own read_at can't say which person read it). Direct messages keep using messages.read_at.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS message_reads (
            message_id BIGINT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (message_id, user_id),
            CONSTRAINT fk_message_reads_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
            CONSTRAINT fk_message_reads_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Group chats (account/messages.php). "General" (is_general = 1) is the one chat every user is in
    // automatically (no member rows); other groups list their members in chat_group_members.
    // A group message is a messages row with group_id set (recipient_id NULL).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS chat_groups (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL,
            is_general TINYINT(1) NOT NULL DEFAULT 0,
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_chat_groups_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS chat_group_members (
            group_id BIGINT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            role ENUM("owner", "member") NOT NULL DEFAULT "member",
            joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (group_id, user_id),
            KEY idx_chat_group_members_user (user_id),
            CONSTRAINT fk_chat_group_members_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE,
            CONSTRAINT fk_chat_group_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    if (!in_array('group_id', $pdo->query('SHOW COLUMNS FROM messages')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN group_id BIGINT UNSIGNED NULL AFTER recipient_id,
            ADD KEY idx_messages_group (group_id, id),
            ADD CONSTRAINT fk_messages_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE');
    }
    // The General chat exists from the start. HR's earlier announcements to everyone become its first messages.
    if (!$pdo->query('SELECT 1 FROM chat_groups WHERE is_general = 1 LIMIT 1')->fetchColumn()) {
        $pdo->exec('INSERT INTO chat_groups (name, is_general) VALUES ("General", 1)');
        $generalGroupId = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE messages SET group_id = ? WHERE recipient_id IS NULL AND sender_id IS NOT NULL AND group_id IS NULL')
            ->execute([$generalGroupId]);
    }
    // "Delete for me" on a message (account/messages.php): hidden from that person's chat only; everyone else keeps it.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS message_hidden (
            message_id BIGINT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            hidden_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, message_id),
            CONSTRAINT fk_message_hidden_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
            CONSTRAINT fk_message_hidden_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // "Ana is typing…" in group chats and General (account/typing.php): when each person last typed there.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS chat_typing (
            group_id BIGINT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            typed_at DATETIME NOT NULL,
            PRIMARY KEY (group_id, user_id),
            KEY idx_chat_typing_time (group_id, typed_at),
            CONSTRAINT fk_chat_typing_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE,
            CONSTRAINT fk_chat_typing_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Group calls (voice or video) in a group chat or General (account/call.php, assets/js/video-call.js).
    // Everyone in the call connects to everyone else directly, so a call has at most 8 people.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS group_calls (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            group_id BIGINT UNSIGNED NOT NULL,
            kind ENUM("video", "voice") NOT NULL DEFAULT "video",
            started_by INT UNSIGNED NULL,
            status ENUM("active", "ended") NOT NULL DEFAULT "active",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            ended_at DATETIME NULL,
            KEY idx_group_calls_group (group_id, status),
            CONSTRAINT fk_group_calls_group FOREIGN KEY (group_id) REFERENCES chat_groups(id) ON DELETE CASCADE,
            CONSTRAINT fk_group_calls_starter FOREIGN KEY (started_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS group_call_participants (
            call_id BIGINT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            joined_at DATETIME NOT NULL,
            seen_at DATETIME NOT NULL,
            left_at DATETIME NULL,
            PRIMARY KEY (call_id, user_id),
            CONSTRAINT fk_group_call_participants_call FOREIGN KEY (call_id) REFERENCES group_calls(id) ON DELETE CASCADE,
            CONSTRAINT fk_group_call_participants_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS group_call_signals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            call_id BIGINT UNSIGNED NOT NULL,
            from_user INT UNSIGNED NOT NULL,
            to_user INT UNSIGNED NOT NULL,
            kind ENUM("offer", "answer") NOT NULL,
            payload MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_group_call_signals_to (call_id, to_user, id),
            CONSTRAINT fk_group_call_signals_call FOREIGN KEY (call_id) REFERENCES group_calls(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Each person's own view of a conversation (account/messages.php; key as in includes/messaging.php:
    // u{id}, "support" or "all"). Archive and Delete only change this person's view, never the other's.
    //   archived_through: archived while its newest message id is at most this (a new message brings it back)
    //   cleared_through:  "Delete conversation": messages up to this id are hidden for this person
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS message_conversations (
            user_id INT UNSIGNED NOT NULL,
            conversation_key VARCHAR(24) NOT NULL,
            archived_through BIGINT UNSIGNED NULL,
            cleared_through BIGINT UNSIGNED NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, conversation_key),
            CONSTRAINT fk_message_conversations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Video calls between two people (account/call.php). The browsers connect directly (WebRTC); these
    // tables only carry the ringing / answered / ended state and the two connection descriptions.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS calls (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            caller_id INT UNSIGNED NOT NULL,
            callee_id INT UNSIGNED NOT NULL,
            kind ENUM("video", "voice") NOT NULL DEFAULT "video",
            status ENUM("ringing", "active", "ended", "declined", "missed", "cancelled") NOT NULL DEFAULT "ringing",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            answered_at DATETIME NULL,
            ended_at DATETIME NULL,
            caller_seen_at DATETIME NULL,
            callee_seen_at DATETIME NULL,
            log_message_id BIGINT UNSIGNED NULL,
            KEY idx_calls_callee (callee_id, status),
            KEY idx_calls_caller (caller_id, status),
            CONSTRAINT fk_calls_caller FOREIGN KEY (caller_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_calls_callee FOREIGN KEY (callee_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // The "📹 Video call · 4:05" line written into the conversation when the call finished (shown live by the page).
    $callColumns = $pdo->query('SHOW COLUMNS FROM calls')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('log_message_id', $callColumns, true)) {
        $pdo->exec('ALTER TABLE calls ADD COLUMN log_message_id BIGINT UNSIGNED NULL AFTER callee_seen_at');
    }
    // Video call (camera and microphone) or voice call (microphone only).
    if (!in_array('kind', $callColumns, true)) {
        $pdo->exec('ALTER TABLE calls ADD COLUMN kind ENUM("video", "voice") NOT NULL DEFAULT "video" AFTER callee_id');
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS call_signals (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            call_id BIGINT UNSIGNED NOT NULL,
            sender_id INT UNSIGNED NOT NULL,
            kind ENUM("offer", "answer") NOT NULL,
            payload MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_call_signals_call (call_id, id),
            CONSTRAINT fk_call_signals_call FOREIGN KEY (call_id) REFERENCES calls(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // ---------- Workflow (includes/workflow.php) ----------
    $userColumns = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    // Supervising agent of an intern (set by HR in admin/user_edit.php or by an agent in agent/edit_intern.php).
    if (!in_array('agent_id', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN agent_id INT UNSIGNED NULL AFTER department_id');
    }
    // Availability the person sets on their profile (Active / Busy / Offline). Separate from the account status.
    if (!in_array('presence', $userColumns, true)) {
        $pdo->exec("ALTER TABLE users ADD COLUMN presence ENUM('active', 'busy', 'offline') NOT NULL DEFAULT 'active' AFTER status");
    }
    // Last time the person was seen in Mentora (any signed-in page, or the heartbeat while a page is open).
    // Someone not seen for MENTORA_ONLINE_MINUTES shows as Offline whatever status they chose; signing out clears it.
    if (!in_array('last_seen_at', $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL AFTER presence');
    }
    // "disabled": HR turned off an account's access (Users & access). Like pending/rejected, it can't sign in.
    $statusType = (string) ($pdo->query("SHOW COLUMNS FROM users LIKE 'status'")->fetch()['Type'] ?? '');
    if ($statusType !== '' && !str_contains($statusType, "'disabled'")) {
        $pdo->exec("ALTER TABLE users MODIFY status ENUM('pending', 'approved', 'active', 'rejected', 'disabled') NOT NULL DEFAULT 'active'");
    }
    // Agent notes on an intern / employee's training.
    $trainingColumns = $pdo->query('SHOW COLUMNS FROM training_records')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('notes', $trainingColumns, true)) {
        $pdo->exec('ALTER TABLE training_records ADD COLUMN notes TEXT NULL AFTER status');
    }
    // Evaluations: who wrote it, per-criterion ratings (JSON {criterion: 1-5}) and written feedback.
    $evaluationColumns = $pdo->query('SHOW COLUMNS FROM evaluations')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('evaluator_id', $evaluationColumns, true)) {
        $pdo->exec('ALTER TABLE evaluations
            ADD COLUMN evaluator_id INT UNSIGNED NULL AFTER user_id,
            ADD COLUMN ratings TEXT NULL AFTER score,
            ADD COLUMN strengths TEXT NULL AFTER due_date,
            ADD COLUMN improvements TEXT NULL AFTER strengths,
            ADD COLUMN next_steps VARCHAR(255) NULL AFTER improvements,
            ADD COLUMN published_at DATETIME NULL AFTER next_steps,
            ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER published_at');
    }
    // Uploaded files for documents (stored in uploads/documents/, served by account/document.php).
    $documentColumns = $pdo->query('SHOW COLUMNS FROM documents')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('stored_name', $documentColumns, true)) {
        $pdo->exec('ALTER TABLE documents
            ADD COLUMN stored_name VARCHAR(80) NULL AFTER status,
            ADD COLUMN original_name VARCHAR(190) NOT NULL DEFAULT "" AFTER stored_name,
            ADD COLUMN mime VARCHAR(120) NOT NULL DEFAULT "" AFTER original_name,
            ADD COLUMN size INT UNSIGNED NOT NULL DEFAULT 0 AFTER mime,
            ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at');
    }
    // A document can be a link instead of a file (e.g. a Google Drive portfolio); then stored_name is NULL.
    if (!in_array('link_url', $pdo->query('SHOW COLUMNS FROM documents')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN link_url VARCHAR(500) NULL AFTER size');
    }
    // Who uploaded a document for someone else (e.g. the agent who uploaded an intern's certificate).
    if (!in_array('uploaded_by', $pdo->query('SHOW COLUMNS FROM documents')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE documents ADD COLUMN uploaded_by INT UNSIGNED NULL AFTER owner_id');
    }
    // Which training modules each person has finished (module keys from includes/workflow.php).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS training_progress (
            user_id INT UNSIGNED NOT NULL,
            module_key VARCHAR(60) NOT NULL,
            completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, module_key),
            CONSTRAINT fk_training_progress_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Every quiz attempt on a module's lesson page (passed or not), shown as the attempt history there.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS quiz_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            module_key VARCHAR(60) NOT NULL,
            score TINYINT UNSIGNED NOT NULL,
            correct TINYINT UNSIGNED NOT NULL,
            total TINYINT UNSIGNED NOT NULL,
            passed TINYINT(1) NOT NULL DEFAULT 0,
            answers TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_quiz_attempts_user_module (user_id, module_key, id),
            CONSTRAINT fk_quiz_attempts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Which steps of a module each person has opened ("1", "2", ... for lessons, "practice"): the sidebar ticks,
    // and the quiz opens only after every lesson was opened (includes/pages/applicant_module.php).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS lesson_views (
            user_id INT UNSIGNED NOT NULL,
            module_key VARCHAR(60) NOT NULL,
            step VARCHAR(20) NOT NULL,
            viewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, module_key, step),
            CONSTRAINT fk_lesson_views_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // What they picked in each attempt: JSON [{"given": option index or null, "right": bool}, ...] per question.
    if (!in_array('answers', $pdo->query('SHOW COLUMNS FROM quiz_attempts')->fetchAll(PDO::FETCH_COLUMN), true)) {
        $pdo->exec('ALTER TABLE quiz_attempts ADD COLUMN answers TEXT NULL AFTER passed');
    }
    // Social profile monitoring: a Student VA (intern) or Professional VA (employee) builds these public
    // profiles; entered on the applicant Profile page, exported by agents and HR (export.php?type=social).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS social_profiles (
            user_id INT UNSIGNED NOT NULL PRIMARY KEY,
            upwork_url VARCHAR(255) NULL,
            linkedin_url VARCHAR(255) NULL,
            quora_url VARCHAR(255) NULL,
            reddit_url VARCHAR(255) NULL,
            instagram_url VARCHAR(255) NULL,
            threads_url VARCHAR(255) NULL,
            substack_url VARCHAR(255) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_social_profiles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Best quiz score (%) for a module passed on its lesson page; NULL when an agent ticked it as done.
    $progressColumns = $pdo->query('SHOW COLUMNS FROM training_progress')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('quiz_score', $progressColumns, true)) {
        $pdo->exec('ALTER TABLE training_progress ADD COLUMN quiz_score TINYINT UNSIGNED NULL AFTER module_key');
    }
    // Daily work / activity reports: submitted by interns and employees, approved or returned by an
    // agent or HR. Employees' approved hours make up training_records.hours_logged (interns' are tracked automatically).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS work_reports (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            report_date DATE NOT NULL,
            hours DECIMAL(4,1) NOT NULL DEFAULT 0,
            summary TEXT NOT NULL,
            notes TEXT NULL,
            status ENUM("submitted", "approved", "returned") NOT NULL DEFAULT "submitted",
            reviewer_id INT UNSIGNED NULL,
            review_note VARCHAR(500) NULL,
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_work_reports_user (user_id, report_date),
            KEY idx_work_reports_status (status),
            CONSTRAINT fk_work_reports_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_work_reports_reviewer FOREIGN KEY (reviewer_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Time in / time out, one row per person per day (applicant Reporting page; admin Monitoring).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS attendance (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            time_in DATETIME NULL,
            time_out DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_attendance_day (user_id, work_date),
            CONSTRAINT fk_attendance_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // ---------- Recruitment & AI onboarding (includes/recruitment.php, ai/) ----------
    $userColumns = $pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_COLUMN);
    // The agent whose recruitment link the person joined with (agent/recruitment.php).
    if (!in_array('referred_by', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN referred_by INT UNSIGNED NULL AFTER agent_id');
    }
    // When the applicant chose Intern or Employee VA. People who join with a recruitment link create their
    // account first and choose afterwards (auth/pathway.php), so it starts NULL for them only.
    if (!in_array('pathway_chosen_at', $userColumns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN pathway_chosen_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP AFTER pathway');
        $pdo->exec('UPDATE users SET pathway_chosen_at = created_at');
    }
    // Skills a department needs (comma-separated, set by HR in admin/department.php). Used to find
    // the skills a team is lacking and to match applicants to the team that needs them.
    $departmentColumns = $pdo->query('SHOW COLUMNS FROM departments')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('required_skills', $departmentColumns, true)) {
        $pdo->exec('ALTER TABLE departments ADD COLUMN required_skills TEXT NULL AFTER description');
        $setSkills = $pdo->prepare('UPDATE departments SET required_skills = ? WHERE name = ? AND required_skills IS NULL');
        foreach ($clientDepartments as $departmentName => [, $skills]) {
            $setSkills->execute([$skills, $departmentName]);
        }
    }
    // The department's last VA-skills status ("good", "warning: SEO, Git" ...), so HR and its agent are notified
    // only when it changes (includes/department_health.php). NULL until it's first checked.
    if (!in_array('health_status', $departmentColumns, true)) {
        $pdo->exec('ALTER TABLE departments ADD COLUMN health_status VARCHAR(600) NULL AFTER required_skills');
    }
    // Team size limits, set by HR in admin/department.php. NULL: the defaults in includes/department_health.php
    // (minimum 2 people; at most 10 VA employees and 10 interns, so 20 in all). Below the minimum is "too low",
    // more VA employees or interns than their maximum is "overloaded".
    if (!in_array('min_people', $departmentColumns, true)) {
        $pdo->exec('ALTER TABLE departments ADD COLUMN min_people SMALLINT UNSIGNED NULL AFTER required_skills');
    }
    if (!in_array('max_employees', $departmentColumns, true)) {
        $pdo->exec('ALTER TABLE departments ADD COLUMN max_employees SMALLINT UNSIGNED NULL AFTER min_people, ADD COLUMN max_interns SMALLINT UNSIGNED NULL AFTER max_employees');
    }
    // The single maximum for everyone together is replaced by the two above; departments go back to the defaults.
    if (in_array('max_people', $departmentColumns, true)) {
        $pdo->exec('ALTER TABLE departments DROP COLUMN max_people');
    }
    // Employee VA form: fill in the form or upload a resume; education and experience feed the AI review.
    $applicationColumns = $pdo->query('SHOW COLUMNS FROM applications')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('submission_mode', $applicationColumns, true)) {
        $pdo->exec("ALTER TABLE applications
            ADD COLUMN submission_mode ENUM('form', 'resume') NOT NULL DEFAULT 'form' AFTER user_id,
            ADD COLUMN education VARCHAR(60) NULL AFTER interest,
            ADD COLUMN experience_years TINYINT UNSIGNED NULL AFTER education,
            ADD COLUMN resume_document_id INT UNSIGNED NULL AFTER skills");
    }
    // Employee VA form: a third way to apply, with a link to an online portfolio (Drive, Behance, website...).
    if (!in_array('portfolio_url', $applicationColumns, true)) {
        $pdo->exec("ALTER TABLE applications
            MODIFY COLUMN submission_mode ENUM('form', 'resume', 'portfolio') NOT NULL DEFAULT 'form',
            ADD COLUMN portfolio_url VARCHAR(500) NULL AFTER resume_document_id");
    }
    // Step order (includes/step_rules.php). planned_department_id: the department HR chose when accepting an
    // employee; they join it (users.department_id) at the Department step. offer_accepted_at: the Interview & offer step.
    if (!in_array('offer_accepted_at', $applicationColumns, true)) {
        $pdo->exec('ALTER TABLE applications
            ADD COLUMN planned_department_id INT UNSIGNED NULL AFTER reviewed_at,
            ADD COLUMN offer_accepted_at DATETIME NULL AFTER planned_department_id');
    }
    // Shareable recruitment links an agent sends to applicants (like a form link): opening one leads to
    // sign in / create an account, then the Intern or Employee VA choice (auth/join.php).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS recruitment_links (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            code CHAR(16) NOT NULL UNIQUE,
            agent_id INT UNSIGNED NOT NULL,
            label VARCHAR(120) NOT NULL DEFAULT "",
            active TINYINT(1) NOT NULL DEFAULT 1,
            expires_at DATETIME NULL,
            uses INT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_recruitment_links_agent FOREIGN KEY (agent_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // AI-supported resume review of an Employee VA application (ai/resume_review.php). One row per run;
    // the newest is current. category: suitable (fills a department's lacking skills) / for_review /
    // unsuitable (shown under For review, flagged). The department's own assessment is stored with it.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS ai_reviews (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            application_id BIGINT UNSIGNED NULL,
            category ENUM("suitable", "for_review", "unsuitable") NOT NULL,
            score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            department_id INT UNSIGNED NULL,
            skills TEXT NULL,
            matched_skills TEXT NULL,
            gap_skills TEXT NULL,
            summary TEXT NULL,
            strengths TEXT NULL,
            concerns TEXT NULL,
            engine VARCHAR(120) NOT NULL DEFAULT "",
            dept_verdict ENUM("endorsed", "not_endorsed") NULL,
            dept_note VARCHAR(1000) NULL,
            dept_reviewer_id INT UNSIGNED NULL,
            dept_reviewed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_ai_reviews_user (user_id, id),
            CONSTRAINT fk_ai_reviews_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_ai_reviews_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
            CONSTRAINT fk_ai_reviews_dept_reviewer FOREIGN KEY (dept_reviewer_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // AI assessment and ranking of an intern after training (ai/intern_assessment.php). Newest is current.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS ai_assessments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            tier VARCHAR(30) NOT NULL DEFAULT "",
            ready TINYINT(1) NOT NULL DEFAULT 0,
            summary TEXT NULL,
            metrics TEXT NULL,
            engine VARCHAR(120) NOT NULL DEFAULT "",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_ai_assessments_user (user_id, id),
            CONSTRAINT fk_ai_assessments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Employability reports agents send about the interns they handle; AI summarizes them for HR
    // (agent/agent_reports.php -> admin/intern_reports.php). recommended / ai_findings are JSON.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS agent_reports (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            agent_id INT UNSIGNED NULL,
            title VARCHAR(190) NOT NULL,
            body TEXT NOT NULL,
            recommended TEXT NULL,
            ai_summary TEXT NULL,
            ai_findings TEXT NULL,
            engine VARCHAR(120) NOT NULL DEFAULT "",
            status ENUM("submitted", "reviewed") NOT NULL DEFAULT "submitted",
            reviewed_by INT UNSIGNED NULL,
            review_note VARCHAR(500) NULL,
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_agent_reports_agent FOREIGN KEY (agent_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_agent_reports_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Public ratings and feedback about Mentora (feedback.php, summary on index.php). Anyone can post;
    // name, rating and comment are shown to everyone, the email stays private. HR admins can remove a review.
    // user_id is set when the person was signed in; ip_hash (sha256, never the raw IP) limits repeat posts.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS site_feedback (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NULL,
            name VARCHAR(100) NOT NULL,
            email VARCHAR(160) NULL,
            rating TINYINT UNSIGNED NOT NULL,
            comment TEXT NOT NULL,
            ip_hash CHAR(64) NOT NULL DEFAULT "",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_site_feedback_created (created_at),
            KEY idx_site_feedback_ip (ip_hash, created_at),
            CONSTRAINT fk_site_feedback_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Rate limits for sign-in and other public lookups (mentora_attempts_* in includes/auth_check.php): one row per
    // failed sign-in or "Track your application" lookup. Kept in the database, so clearing cookies doesn't reset it.
    // Only hashes are stored: ip_hash (sha256 of the visitor's IP) and subject_hash (sha256 of the username / email
    // typed), never the IP or email itself. Rows older than a day are cleared now and then.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS auth_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            kind VARCHAR(20) NOT NULL,
            ip_hash CHAR(64) NOT NULL,
            subject_hash CHAR(64) NOT NULL DEFAULT "",
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_auth_attempts_ip (kind, ip_hash, created_at),
            KEY idx_auth_attempts_subject (kind, subject_hash, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // Internship hours, counted automatically (includes/intern_hours.php, account/activity.php): one row per minute
    // in which an intern was clicking, typing or scrolling in Mentora (or had within the last few minutes). Only the number of
    // clicks and keystrokes is kept, never what was typed. The primary key counts each minute once, whatever the tabs.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS intern_activity (
            user_id INT UNSIGNED NOT NULL,
            active_minute DATETIME NOT NULL,
            clicks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            keystrokes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, active_minute),
            CONSTRAINT fk_intern_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // The first starter departments (services) became Mentora's client departments ($clientDepartments above).
    // Renaming keeps everyone's department and AI screening results; Web Developer merges into Omis Digital Agency,
    // and the clients that had no starter department are added. Runs once, while any old starter name is still there.
    $oldStarters = ['Accounting' => 'Universal Tax Professionals', 'Marketing Services' => 'Omis Digital Agency',
        'Psychotherapist' => 'Rebecca Therapy Group', 'Web Developer' => 'Omis Digital Agency'];
    $marks = implode(', ', array_fill(0, count($oldStarters), '?'));
    $hasOldStarters = $pdo->prepare("SELECT COUNT(*) FROM departments WHERE name IN ($marks)");
    $hasOldStarters->execute(array_keys($oldStarters));
    if ((int) $hasOldStarters->fetchColumn() > 0) {
        $findDepartment = $pdo->prepare('SELECT id FROM departments WHERE name = ?');
        $departmentId = static function (string $name) use ($findDepartment): int {
            $findDepartment->execute([$name]);
            return (int) $findDepartment->fetchColumn();
        };
        $pdo->beginTransaction();
        foreach ($oldStarters as $oldName => $clientName) {
            $oldId = $departmentId($oldName);
            if (!$oldId) {
                continue;
            }
            $clientId = $departmentId($clientName);
            if (!$clientId) {
                [$about, $skills] = $clientDepartments[$clientName];
                $pdo->prepare('UPDATE departments SET name = ?, description = ?, required_skills = ? WHERE id = ?')
                    ->execute([$clientName, $about, $skills, $oldId]);
                continue;
            }
            // The client department exists already: move the old department's people and AI reviews into it.
            $pdo->prepare('UPDATE users SET department_id = ? WHERE department_id = ?')->execute([$clientId, $oldId]);
            $pdo->prepare('UPDATE ai_reviews SET department_id = ? WHERE department_id = ?')->execute([$clientId, $oldId]);
            $pdo->prepare('DELETE FROM departments WHERE id = ?')->execute([$oldId]);
        }
        $addClient = $pdo->prepare('INSERT IGNORE INTO departments (name, description, required_skills) VALUES (?, ?, ?)');
        foreach ($clientDepartments as $clientName => [$about, $skills]) {
            $addClient->execute([$clientName, $about, $skills]);
        }
        $pdo->commit();
    }

    // ---------- Client work: Clients, Tasks & Deliverables, End-of-Day Updates, Link Bank ----------
    // New tables only: nothing above is changed. Removing a person keeps their clients, tasks and links
    // (owner set to NULL); their own End-of-Day Updates go with them.

    // Clients: who Mentora works for. department_id links a client to its client department (the staff
    // assigned to it); owner_id is the Mentora person responsible for the client.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS clients (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(160) NOT NULL,
            department_id INT UNSIGNED NULL,
            contact_name VARCHAR(120) NULL,
            contact_email VARCHAR(190) NULL,
            contact_phone VARCHAR(40) NULL,
            website VARCHAR(255) NULL,
            service_scope TEXT NULL,
            shared_folder_url VARCHAR(500) NULL,
            owner_id INT UNSIGNED NULL,
            status ENUM("active", "paused", "ended") NOT NULL DEFAULT "active",
            notes TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_clients_department (department_id),
            KEY idx_clients_owner (owner_id),
            KEY idx_clients_status (status, name),
            CONSTRAINT fk_clients_department FOREIGN KEY (department_id) REFERENCES departments(id) ON DELETE SET NULL,
            CONSTRAINT fk_clients_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    // The first time: every client department gets its client record (name, and its description as the service scope).
    if (!(int) $pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn()) {
        $pdo->exec('INSERT INTO clients (name, department_id, service_scope)
            SELECT d.name, d.id, NULLIF(d.description, "") FROM departments d ORDER BY d.id');
    }

    // Tasks & Deliverables: one row per piece of work, for one client, with one Mentora owner.
    // A client can't be deleted while it still has tasks (RESTRICT), so no work history is lost by accident.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS client_tasks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id INT UNSIGNED NOT NULL,
            owner_id INT UNSIGNED NULL,
            title VARCHAR(190) NOT NULL,
            description TEXT NULL,
            deliverable_url VARCHAR(500) NULL,
            status ENUM("to_do", "in_progress", "in_review", "done", "blocked") NOT NULL DEFAULT "to_do",
            priority ENUM("low", "normal", "high", "urgent") NOT NULL DEFAULT "normal",
            due_date DATE NULL,
            completed_at DATETIME NULL,
            created_by INT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_client_tasks_client (client_id, status),
            KEY idx_client_tasks_owner (owner_id, status),
            KEY idx_client_tasks_due (due_date),
            CONSTRAINT fk_client_tasks_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
            CONSTRAINT fk_client_tasks_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_client_tasks_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // End-of-Day Updates: one per person per workday (the unique key), with what they finished (the day, times,
    // hours and notes are added below). Separate from work_reports (hours and approval), which is unchanged.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS eod_updates (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            completed_work TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_eod_updates_person_day (user_id, work_date),
            KEY idx_eod_updates_day (work_date),
            CONSTRAINT fk_eod_updates_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Archive: a copy of every work record removed from the site (declined, turned off, deleted or replaced), so HR
    // can look at it again and restore it (admin/archive.php, helpers in includes/archive.php). category is whose
    // data it is (applicant, agent or admin); data holds the removed row (JSON) and how to put it back; a removed
    // file is moved to uploads/archive/ (file_name) instead of being deleted.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS archive (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            category ENUM("applicant", "agent", "admin") NOT NULL,
            record_type VARCHAR(40) NOT NULL,
            record_id BIGINT UNSIGNED NULL,
            owner_id INT UNSIGNED NULL,
            title VARCHAR(255) NOT NULL,
            details VARCHAR(500) NULL,
            reason ENUM("declined", "turned_off", "deleted", "replaced") NOT NULL DEFAULT "deleted",
            data LONGTEXT NOT NULL,
            file_name VARCHAR(80) NULL,
            archived_by INT UNSIGNED NULL,
            archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            restored_at DATETIME NULL,
            restored_by INT UNSIGNED NULL,
            KEY idx_archive_category (category, archived_at),
            KEY idx_archive_record (record_type, record_id),
            CONSTRAINT fk_archive_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_archive_archived_by FOREIGN KEY (archived_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_archive_restored_by FOREIGN KEY (restored_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // End-of-day report format (includes/eod_report.php): date, day, time in, time out, hours worked, tasks
    // completed, notes. Interns' and employees' reports stay in work_reports (approval and approved hours as
    // before: report_date, hours, summary = tasks completed, notes); agents' own are in eod_updates
    // (completed_work = tasks completed). Only columns are added here.
    $reportColumns = $pdo->query('SHOW COLUMNS FROM work_reports')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('day_name', $reportColumns, true)) {
        $pdo->exec('ALTER TABLE work_reports ADD COLUMN day_name VARCHAR(9) NULL AFTER report_date,
            ADD COLUMN time_in TIME NULL AFTER day_name, ADD COLUMN time_out TIME NULL AFTER time_in');
    }
    $eodColumns = $pdo->query('SHOW COLUMNS FROM eod_updates')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('day_name', $eodColumns, true)) {
        $pdo->exec('ALTER TABLE eod_updates ADD COLUMN day_name VARCHAR(9) NULL AFTER work_date,
            ADD COLUMN time_in TIME NULL AFTER day_name, ADD COLUMN time_out TIME NULL AFTER time_in,
            ADD COLUMN hours_worked DECIMAL(4,1) NULL AFTER time_out, ADD COLUMN notes TEXT NULL AFTER completed_work');
    }

    // ---------- Removed: columns and a table nothing uses any more ----------
    // Any text still in them is kept first: moved into the column that replaced it. Each step runs once (while the
    // column or table is still there); a step that fails is logged and the site keeps working.
    (static function (PDO $pdo): void {
        // End-of-day updates: "blockers" and "next day focus" were replaced by notes (the end-of-day report format).
        try {
            $eodColumns = $pdo->query('SHOW COLUMNS FROM eod_updates')->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('blockers', $eodColumns, true) && in_array('next_day_focus', $eodColumns, true)) {
                // Emptied in the same statement, so text is never moved twice if the drop below has to run again.
                $pdo->exec("UPDATE eod_updates SET
                        notes = NULLIF(CONCAT_WS('\n\n', NULLIF(notes, ''),
                            IF(COALESCE(blockers, '') <> '', CONCAT('Blockers: ', blockers), NULL),
                            IF(COALESCE(next_day_focus, '') <> '', CONCAT('Next day focus: ', next_day_focus), NULL)), ''),
                        blockers = NULL,
                        next_day_focus = NULL
                    WHERE COALESCE(blockers, '') <> '' OR COALESCE(next_day_focus, '') <> ''");
                $pdo->exec('ALTER TABLE eod_updates DROP COLUMN blockers, DROP COLUMN next_day_focus');
            }
        } catch (Throwable $exception) {
            error_log("Mentora schema: couldn't remove eod_updates.blockers / next_day_focus: " . $exception->getMessage());
        }

        // Evaluations: "feedback" only ever held a copy of "strengths". Text that isn't already in strengths is added to it.
        try {
            if (in_array('feedback', $pdo->query('SHOW COLUMNS FROM evaluations')->fetchAll(PDO::FETCH_COLUMN), true)) {
                $pdo->exec("UPDATE evaluations SET
                        strengths = CONCAT_WS('\n\n', NULLIF(strengths, ''), feedback),
                        feedback = NULL
                    WHERE COALESCE(feedback, '') <> '' AND COALESCE(feedback, '') <> COALESCE(strengths, '')");
                $pdo->exec('ALTER TABLE evaluations DROP COLUMN feedback');
            }
        } catch (Throwable $exception) {
            error_log("Mentora schema: couldn't remove evaluations.feedback: " . $exception->getMessage());
        }

        // Link Bank: its pages were removed. The table is dropped only while it's empty, so no saved link is lost.
        try {
            if ($pdo->query("SHOW TABLES LIKE 'link_bank'")->fetchColumn() !== false) {
                $links = (int) $pdo->query('SELECT COUNT(*) FROM link_bank')->fetchColumn();
                if ($links === 0) {
                    $pdo->exec('DROP TABLE link_bank');
                } elseif (random_int(1, 100) === 1) { // checked on every page load: log only now and then
                    error_log("Mentora schema: link_bank is unused but still has $links link(s); export them, empty the table, and it will be removed.");
                }
            }
        } catch (Throwable $exception) {
            error_log("Mentora schema: couldn't remove link_bank: " . $exception->getMessage());
        }
    })($pdo);

    // ---------- One-time data changes, each recorded by name in schema_changes so it never runs twice ----------
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_changes (
            name VARCHAR(64) NOT NULL PRIMARY KEY,
            done_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    (static function (PDO $pdo): void {
        $done = $pdo->query('SELECT name FROM schema_changes')->fetchAll(PDO::FETCH_COLUMN);

        // The LinkedIn Profile Optimization module (linkedin_profile) was added to both pathways. People who had
        // already finished every module before it keep their training finished: it's marked done for them (quiz
        // score NULL, like a module an agent ticked), dated with their last module. The lists are the modules as
        // they were before; everyone else takes the new module.
        if (!in_array('linkedin_module_kept_finished', $done, true)) {
            $before = [
                'internship' => ['welcome', 'remote_work', 'account_optimization', 'workspace_files', 'client_basics', 'data_privacy', 'support_simulation'],
                'employee_va' => ['policies', 'account_optimization', 'va_workflow', 'client_standards', 'security', 'handoff'],
            ];
            try {
                $pdo->beginTransaction();
                foreach ($before as $pathway => $keys) {
                    $marks = implode(', ', array_fill(0, count($keys), '?'));
                    $finished = $pdo->prepare("SELECT p.user_id, MAX(p.completed_at) AS last_at
                        FROM training_progress p JOIN users u ON u.id = p.user_id
                        WHERE u.pathway = ? AND p.module_key IN ($marks)
                          AND NOT EXISTS (SELECT 1 FROM training_progress l WHERE l.user_id = p.user_id AND l.module_key = 'linkedin_profile')
                        GROUP BY p.user_id HAVING COUNT(*) = ?");
                    $finished->execute([$pathway, ...$keys, count($keys)]);
                    $add = $pdo->prepare("INSERT INTO training_progress (user_id, module_key, quiz_score, completed_at) VALUES (?, 'linkedin_profile', NULL, ?)");
                    // Their training record counts the new list (the same as mentora_sync_training()).
                    $now = [...$keys, 'linkedin_profile'];
                    $record = $pdo->prepare('UPDATE training_records SET
                            modules_completed = (SELECT COUNT(*) FROM training_progress p WHERE p.user_id = training_records.user_id
                                AND p.module_key IN (' . implode(', ', array_fill(0, count($now), '?')) . ')),
                            modules_total = ?,
                            status = IF(status = \'on_hold\', status, \'completed\')
                        WHERE user_id = ?');
                    foreach ($finished->fetchAll() as $person) {
                        $add->execute([(int) $person['user_id'], $person['last_at']]);
                        $record->execute([...$now, count($now), (int) $person['user_id']]);
                    }
                }
                $pdo->prepare('INSERT INTO schema_changes (name) VALUES (?)')->execute(['linkedin_module_kept_finished']);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("Mentora schema: couldn't keep finished training finished after adding linkedin_profile: " . $exception->getMessage());
            }
        }
    })($pdo);

    // ---------- Integrity: foreign keys and "only one" rules for links the code used to keep alone ----------
    // Each link gets a foreign key (and with it an index, so e.g. a department's people or an agent's interns are
    // found without reading every user): it can then never point at a row that no longer exists. A link that
    // already points at a missing row is cleared first, which is what ON DELETE SET NULL would have done (leftover
    // call signals, which can't be cleared, are removed). Two "only one" rules become unique keys:
    //   applications  one per person (the code always reads and updates the person's newest one)
    //   work_reports  one end-of-day report per person per date (a returned one is corrected in place)
    // A unique key waits while duplicate rows exist (logged now and then), so no data is ever deleted to add it.
    // Value ranges become CHECK rules, so a rating, score or number of hours outside its range can't be saved even
    // by hand (phpMyAdmin) or by a bug; the app checks the same ranges on its forms. Like unique keys, a rule waits
    // while rows outside it exist. They need MariaDB 10.3.10+ or MySQL 8.0.16+ (older servers ignore CHECK, so they're skipped).
    // Runs only until everything is in place; a step that fails is logged and the site keeps working.
    (static function (PDO $pdo): void {
        $links = [
            // constraint => [table, column, referenced table, on delete]
            'fk_users_department' => ['users', 'department_id', 'departments', 'SET NULL'],
            'fk_users_agent' => ['users', 'agent_id', 'users', 'SET NULL'],
            'fk_users_referred_by' => ['users', 'referred_by', 'users', 'SET NULL'],
            'fk_evaluations_evaluator' => ['evaluations', 'evaluator_id', 'users', 'SET NULL'],
            'fk_documents_uploaded_by' => ['documents', 'uploaded_by', 'users', 'SET NULL'],
            'fk_applications_resume' => ['applications', 'resume_document_id', 'documents', 'SET NULL'],
            'fk_applications_planned_department' => ['applications', 'planned_department_id', 'departments', 'SET NULL'],
            'fk_ai_reviews_application' => ['ai_reviews', 'application_id', 'applications', 'SET NULL'],
            'fk_calls_log_message' => ['calls', 'log_message_id', 'messages', 'SET NULL'],
            'fk_call_signals_sender' => ['call_signals', 'sender_id', 'users', 'CASCADE'],
            'fk_group_call_signals_from' => ['group_call_signals', 'from_user', 'users', 'CASCADE'],
            'fk_group_call_signals_to' => ['group_call_signals', 'to_user', 'users', 'CASCADE'],
        ];
        $uniqueKeys = [
            // unique key => [table, columns]
            'uq_applications_user' => ['applications', 'user_id'],
            'uq_work_reports_day' => ['work_reports', 'user_id, report_date'],
        ];
        $checks = [
            // check => [table, rule]. A NULL value passes (it means "not given").
            'chk_site_feedback_rating' => ['site_feedback', 'rating BETWEEN 1 AND 5'],                       // 1-5 stars
            'chk_evaluations_score' => ['evaluations', 'score IS NULL OR score BETWEEN 1 AND 5'],          // average of 1-5 ratings
            'chk_training_progress_quiz' => ['training_progress', 'quiz_score IS NULL OR quiz_score <= 100'], // percent
            'chk_ai_reviews_score' => ['ai_reviews', 'score <= 100'],                                     // 0-100
            'chk_ai_assessments_score' => ['ai_assessments', 'score <= 100'],                             // 0-100
            'chk_applications_hours' => ['applications', 'required_hours IS NULL OR required_hours BETWEEN 1 AND 5000'],
            'chk_applications_experience' => ['applications', 'experience_years IS NULL OR experience_years <= 50'],
            'chk_applications_offer' => ['applications', "offer_accepted_at IS NULL OR status = 'approved'"], // accepted by HR before the offer
            'chk_work_reports_hours' => ['work_reports', 'hours BETWEEN 0 AND 24'],                       // hours in one day
            'chk_eod_updates_hours' => ['eod_updates', 'hours_worked IS NULL OR hours_worked BETWEEN 0 AND 24'],
            'chk_training_records_hours' => ['training_records', 'hours_logged >= 0'],
            'chk_training_records_modules' => ['training_records', 'modules_completed <= modules_total'],
            'chk_attendance_times' => ['attendance', 'time_in IS NULL OR time_out IS NULL OR time_out >= time_in'],
        ];
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        // From these versions a CHECK is enforced and listed in information_schema (so it's added only once).
        $checksWork = stripos($version, 'mariadb') !== false ? version_compare($version, '10.3.10', '>=') : version_compare($version, '8.0.16', '>=');
        if (!$checksWork) {
            $checks = [];
        }
        // Which are in place already. Asked table by table with the database name given: MariaDB then reads only
        // those tables (a few ms), instead of every table on the server (hundreds of ms on each page load).
        $names = [...array_keys($links), ...array_keys($uniqueKeys), ...array_keys($checks)];
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $existing = $pdo->prepare('SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_NAME IN (' . implode(', ', array_fill(0, count($names), '?')) . ')');
        $have = [];
        foreach (array_unique([...array_column($links, 0), ...array_column($uniqueKeys, 0), ...array_column($checks, 0)]) as $table) {
            $existing->execute([$database, $table, ...$names]);
            array_push($have, ...$existing->fetchAll(PDO::FETCH_COLUMN));
        }
        if (count($have) >= count($names)) {
            return; // all in place
        }

        foreach ($links as $name => [$table, $column, $parent, $onDelete]) {
            if (in_array($name, $have, true)) {
                continue;
            }
            try {
                $missing = "$table t LEFT JOIN $parent p ON p.id = t.$column WHERE t.$column IS NOT NULL AND p.id IS NULL";
                if ($onDelete === 'SET NULL') {
                    $pdo->exec("UPDATE $table t LEFT JOIN $parent p ON p.id = t.$column SET t.$column = NULL WHERE t.$column IS NOT NULL AND p.id IS NULL");
                } else {
                    $pdo->exec("DELETE t FROM $missing");
                }
                $pdo->exec("ALTER TABLE $table ADD CONSTRAINT $name FOREIGN KEY ($column) REFERENCES $parent(id) ON DELETE $onDelete");
            } catch (Throwable $exception) {
                error_log("Mentora schema: couldn't add $name: " . $exception->getMessage());
            }
        }

        foreach ($uniqueKeys as $name => [$table, $columns]) {
            if (in_array($name, $have, true)) {
                continue;
            }
            try {
                $duplicates = (int) $pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM $table GROUP BY $columns HAVING COUNT(*) > 1) d")->fetchColumn();
                if ($duplicates > 0) {
                    if (random_int(1, 100) === 1) { // checked on every page load: log only now and then
                        error_log("Mentora schema: $name waits: $duplicates duplicate group(s) in $table ($columns). Merge or remove them by hand.");
                    }
                    continue;
                }
                $pdo->exec("ALTER TABLE $table ADD UNIQUE KEY $name ($columns)");
            } catch (Throwable $exception) {
                error_log("Mentora schema: couldn't add $name: " . $exception->getMessage());
            }
        }

        foreach ($checks as $name => [$table, $rule]) {
            if (in_array($name, $have, true)) {
                continue;
            }
            try {
                // Same logic as the CHECK itself: a row breaks it only when the rule is false (NULL passes).
                $outside = (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE NOT ($rule)")->fetchColumn();
                if ($outside > 0) {
                    if (random_int(1, 100) === 1) { // checked on every page load: log only now and then
                        error_log("Mentora schema: $name waits: $outside row(s) in $table break ($rule). Correct them by hand.");
                    }
                    continue;
                }
                $pdo->exec("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($rule)");
            } catch (Throwable $exception) {
                error_log("Mentora schema: couldn't add $name: " . $exception->getMessage());
            }
        }
    })($pdo);

    // ---------- Step order: triggers that stop a save for a later step while an earlier one isn't done ----------
    require_once __DIR__ . '/../includes/step_rules.php';
    mentora_install_step_rules($pdo);
} catch (PDOException $exception) {
    error_log('Mentora database connection failed: ' . $exception->getMessage());
    http_response_code(500);
    exit('Database connection failed.');
}