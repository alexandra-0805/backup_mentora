-- Fake users for Mentora's e2e tests. Every person here is made up.
-- .github/workflows/e2e.yml loads this file into its temporary database.
--
-- Password for every account that can sign in: Test-Only-2026!
-- Never use this password, or these accounts, on the live site.
--
-- Safety: nothing is added unless the database is named mentora_test and has no users. Open a Mentora page
-- first, so the tables exist.
-- Keep everything inside the one BEGIN ... END block, and keep a v_ variable in every INSERT. Programs that carry
-- on after an error (mysql's "source", --force) then still add nothing, because the block stops as a whole and
-- its variables don't exist outside it.

SET NAMES utf8mb4;

DELIMITER //

BEGIN NOT ATOMIC
    DECLARE v_password VARCHAR(255) DEFAULT '$2y$10$Cdnp3l1AX.OC9ntKDL5H0uZvh/BPr3HqzlnUp1TkXuP6oJP6uTi7q';
    DECLARE v_department INT UNSIGNED;
    DECLARE v_agent INT UNSIGNED;
    DECLARE v_intern INT UNSIGNED;
    DECLARE v_employee INT UNSIGNED;
    DECLARE v_number INT UNSIGNED DEFAULT 1;

    -- Any error: undo everything, then show the error.
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF DATABASE() IS NULL OR DATABASE() <> 'mentora_test' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stopped: seed.sql only works in a database named mentora_test.';
    END IF;
    IF EXISTS (SELECT 1 FROM users) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stopped: this database already has users.';
    END IF;

    START TRANSACTION;

    SET v_department = (SELECT id FROM departments ORDER BY id LIMIT 1);

    -- Staff
    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status, department_id)
    VALUES ('Ada', 'Admin', 'admin@mentora.test', NOW(), 'test.admin', 'employee_va', v_password, 'admin', 'active', NULL);

    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status, department_id)
    VALUES ('Gil', 'Agent', 'agent@mentora.test', NOW(), 'test.agent', 'employee_va', v_password, 'agent', 'active', v_department);
    SET v_agent = LAST_INSERT_ID();

    -- An intern in training, supervised by the agent (steps go in order: no team before the evaluation)
    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status, department_id, agent_id)
    VALUES ('Ivy', 'Intern', 'intern@mentora.test', NOW(), 'test.intern', 'internship', v_password, 'applicant', 'active', NULL, v_agent);
    SET v_intern = LAST_INSERT_ID();

    INSERT INTO applications (user_id, mobile, location, school, course, required_hours, skills, status, reviewed_at)
    VALUES (v_intern, '00000000000', 'Test City', 'Test University', 'BS Testing', 480, 'Canva, Copywriting', 'approved', NOW());

    -- An Employee VA who was accepted: applied, reviewed by the AI, then approved (steps go in order)
    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status, department_id)
    VALUES ('Eli', 'Employee', 'employee@mentora.test', NOW(), 'test.employee', 'employee_va', v_password, 'applicant', 'active', NULL);
    SET v_employee = LAST_INSERT_ID();

    INSERT INTO applications (user_id, mobile, location, desired_role, skills)
    VALUES (v_employee, '00000000000', 'Test City', 'Virtual Assistant', 'Bookkeeping, Microsoft Excel');
    INSERT INTO ai_reviews (user_id, category, score, department_id) VALUES (v_employee, 'suitable', 80, v_department);
    UPDATE applications SET status = 'approved', reviewed_at = NOW(), planned_department_id = v_department WHERE user_id = v_employee;

    -- Can sign in, but haven't filled in the application form yet
    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status)
    VALUES ('Nina', 'Newintern', 'new.intern@mentora.test', NOW(), 'test.newintern', 'internship', v_password, 'applicant', 'active'),
           ('Noel', 'Newemployee', 'new.employee@mentora.test', NOW(), 'test.newemployee', 'employee_va', v_password, 'applicant', 'active');

    -- Only for the too-many-tries test, so it can't block the other accounts
    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status)
    VALUES ('Lou', 'Lockout', 'lockout@mentora.test', NOW(), 'test.lockout', 'employee_va', v_password, 'applicant', 'active');

    -- Can't sign in: one is waiting for HR, and one was turned off by HR
    INSERT INTO users (first_name, last_name, email, email_verified_at, username, pathway, password_hash, role, status)
    VALUES ('Pia', 'Pending', 'pending@mentora.test', NOW(), NULL, 'employee_va', v_password, 'applicant', 'pending'),
           ('Dan', 'Disabled', 'disabled@mentora.test', NOW(), 'test.disabled', 'employee_va', v_password, 'applicant', 'disabled');

    -- Notifications, for the API tests (specs/api): one private, one for everyone, and 25 to fill two pages
    INSERT INTO notifications (user_id, title, body)
    VALUES (v_agent, 'Only for the test agent', 'A private notification.');
    INSERT INTO notifications (user_id, title, body)
    SELECT NULL, 'For everyone: <b>é</b>', 'A shared notification.' FROM DUAL WHERE v_agent IS NOT NULL;
    WHILE v_number <= 25 DO
        INSERT INTO notifications (user_id, title, body)
        VALUES (v_employee, CONCAT('Test notification ', v_number), 'One of 25.');
        SET v_number = v_number + 1;
    END WHILE;

    COMMIT;
END//

DELIMITER ;
