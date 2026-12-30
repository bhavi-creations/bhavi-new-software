<?php
declare(strict_types=1);

const PORTAL_SCHEMA_VERSION = 97;

function portal_ensure_schema(PDO $pdo, string $database): void
{
    try {
        $version = (int) $pdo->query('SELECT MAX(version) FROM portal_schema_versions')->fetchColumn();
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) !== 1146) {
            throw $e;
        }
        $version = 0;
    }
    if ($version < PORTAL_SCHEMA_VERSION) {
        portal_install($pdo, $database);
    }
}

function portal_install_view(PDO $pdo, string $sql): void
{
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        // Application pages use their own prepared queries. Export/reporting
        // views are optional when the hosting account cannot create views.
        if (!in_array((int) ($e->errorInfo[1] ?? 0), [1044, 1142, 1143, 1227], true)) {
            throw $e;
        }
        error_log('Optional database view skipped: ' . $e->getMessage());
    }
}

function portal_install(PDO $pdo, string $database): void
{
    if (!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $database)) {
        throw new RuntimeException('Invalid database name.');
    }
    $lock = 'bhavi_schema_' . substr(hash('sha256', $database), 0, 40);
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 15)');
    $stmt->execute([$lock]);
    if ((int) $stmt->fetchColumn() !== 1) {
        throw new RuntimeException('Database setup is busy. Please try again.');
    }
    try {
        try {
            // Hosting accounts normally use a database created in the panel.
            $pdo->exec("USE `$database`");
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1049) {
                throw $e;
            }
            $pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `$database`");
        }
        // Repair an interrupted base import too; existing tables and records
        // are preserved, regardless of whether the version table exists.
        $sql = file_get_contents(__DIR__ . '/Bhavi_Team_Portal_Full_Database.sql');
        if ($sql === false) {
            throw new RuntimeException('The base database schema file is missing.');
        }
        $sql = preg_replace('/^--.*$/m', '', $sql);
        $sql = preg_replace('/CREATE DATABASE IF NOT EXISTS bhavi_team_portal\s+CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci\s*;/i', '', $sql);
        $sql = preg_replace('/USE bhavi_team_portal\s*;/i', '', $sql);
        $sql = str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $sql);
        $sql = str_replace('CREATE VIEW ', 'CREATE OR REPLACE VIEW ', $sql);
        $sql = str_replace('INSERT INTO departments', 'INSERT IGNORE INTO departments', $sql);
        $sql = str_replace('INSERT INTO leave_types', 'INSERT IGNORE INTO leave_types', $sql);
        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            // Create final views after all table migrations are applied.
            if ($statement !== '' && !preg_match('/^CREATE OR REPLACE VIEW\s/i', $statement)) {
                $pdo->exec($statement);
            }
        }
        $addColumn = static function (string $table, string $column, string $definition) use ($pdo): void {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $stmt->execute([$table, $column]);
            if (!(int) $stmt->fetchColumn()) {
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
            }
        };
        $addColumn('users', 'deleted_at', 'DATETIME NULL');
        $addColumn('clients', 'deleted_at', 'DATETIME NULL');
        $hadTaskFields = $pdo->query("SHOW COLUMNS FROM daily_work_entries LIKE 'task_title'")->fetch();
        $addColumn('daily_work_entries', 'assignment_id', 'BIGINT UNSIGNED NULL');
        $addColumn('daily_work_entries', 'task_title', 'VARCHAR(255) NULL');
        $addColumn('daily_work_entries', 'task_status', "ENUM('pending','completed') NOT NULL DEFAULT 'pending'");
        if (!$hadTaskFields) {
            $pdo->exec("UPDATE daily_work_entries SET task_title=COALESCE(NULLIF(website_page_task,''),NULLIF(seo_task,''),'Daily work'),task_status=CASE WHEN website_status='completed' OR seo_status='completed' THEN 'completed' ELSE 'pending' END");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS work_assignments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id BIGINT UNSIGNED NOT NULL,
            department_id BIGINT UNSIGNED NOT NULL,
            client_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT NULL,
            work_date DATE NOT NULL,
            status ENUM('pending','completed') NOT NULL DEFAULT 'pending',
            employee_remark TEXT NULL,
            assigned_by BIGINT UNSIGNED NOT NULL,
            deleted_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_assignment_employee_date (employee_id, work_date),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id),
            FOREIGN KEY (department_id) REFERENCES departments(id),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (assigned_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            attempt_key CHAR(64) NOT NULL,
            attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_login_attempt (attempt_key, attempted_at)
        ) ENGINE=InnoDB");
        if (!$pdo->query("SHOW INDEX FROM daily_work_entries WHERE Key_name='uq_sheet_assignment'")->fetch()) {
            $pdo->exec('ALTER TABLE daily_work_entries ADD UNIQUE KEY uq_sheet_assignment (submission_id,assignment_id)');
        }
        $foreignKey = $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='daily_work_entries' AND COLUMN_NAME='assignment_id' AND REFERENCED_TABLE_NAME='work_assignments'")->fetchColumn();
        if (!$foreignKey) {
            $pdo->exec('ALTER TABLE daily_work_entries ADD CONSTRAINT fk_entry_assignment FOREIGN KEY (assignment_id) REFERENCES work_assignments(id)');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_schema_versions (
            version INT PRIMARY KEY, installed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS payslips (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id BIGINT UNSIGNED NOT NULL,
            pay_month DATE NOT NULL,
            file_content MEDIUMBLOB NOT NULL,
            uploaded_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_payslip_employee_month (employee_id,pay_month),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id),
            FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $addColumn('employee_profiles', 'role_title', "VARCHAR(150) NOT NULL DEFAULT 'Employee'");
        $pdo->exec('ALTER TABLE daily_work_entries MODIFY client_id BIGINT UNSIGNED NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_documents (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id BIGINT UNSIGNED NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_content MEDIUMBLOB NOT NULL,
            uploaded_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_employee_documents (employee_id),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id),
            FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (1),(2),(3)');
        $addColumn('employee_documents','file_path','VARCHAR(255) NULL');
        $pdo->exec('ALTER TABLE employee_documents MODIFY file_content MEDIUMBLOB NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (4)');

        // Employee records and dated compensation snapshots.
        foreach (['employee_code'=>'VARCHAR(50) NULL','phone'=>'VARCHAR(30) NULL','guardian_phone'=>'VARCHAR(30) NULL','relieving_date'=>'DATE NULL','benefit_pf'=>'BOOLEAN NOT NULL DEFAULT 0','benefit_esi'=>'BOOLEAN NOT NULL DEFAULT 0','benefit_other'=>'BOOLEAN NOT NULL DEFAULT 0','other_benefits'=>"VARCHAR(255) NOT NULL DEFAULT ''",'esi_basis'=>"ENUM('gross','half') NOT NULL DEFAULT 'half'"] as $column=>$definition) $addColumn('employee_profiles',$column,$definition);
        if (!$pdo->query("SHOW INDEX FROM employee_profiles WHERE Key_name='uq_employee_code'")->fetch()) $pdo->exec('ALTER TABLE employee_profiles ADD UNIQUE KEY uq_employee_code (employee_code)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_salary_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, employee_id BIGINT UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL, effective_from DATE NOT NULL, effective_to DATE NULL,
            benefit_pf BOOLEAN NOT NULL, benefit_esi BOOLEAN NOT NULL, benefit_other BOOLEAN NOT NULL,
            other_benefits VARCHAR(255) NOT NULL DEFAULT '', esi_basis ENUM('gross','half') NOT NULL DEFAULT 'half',
            pf_base DECIMAL(12,2) NOT NULL, esi_base DECIMAL(12,2) NOT NULL,
            employee_pf DECIMAL(12,2) NOT NULL, company_pf DECIMAL(12,2) NOT NULL,
            employee_esi DECIMAL(12,2) NOT NULL, company_esi DECIMAL(12,2) NOT NULL,
            net_salary DECIMAL(12,2) NOT NULL, created_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_salary_start (employee_id,effective_from),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id), FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        foreach (['phone'=>'VARCHAR(30) NULL','starting_date'=>'DATE NULL','ending_date'=>'DATE NULL','package'=>"VARCHAR(255) NOT NULL DEFAULT ''",'social_media_url'=>"VARCHAR(2048) NOT NULL DEFAULT ''",'gmb_url'=>"VARCHAR(2048) NOT NULL DEFAULT ''",'monthly_reels'=>'INT UNSIGNED NOT NULL DEFAULT 0','monthly_posters'=>'INT UNSIGNED NOT NULL DEFAULT 0','monthly_carousels'=>'INT UNSIGNED NOT NULL DEFAULT 0','payment_total'=>'DECIMAL(12,2) NOT NULL DEFAULT 0','paid_amount'=>'DECIMAL(12,2) NOT NULL DEFAULT 0','remaining_amount'=>'DECIMAL(12,2) GENERATED ALWAYS AS (payment_total-paid_amount) STORED'] as $column=>$definition) $addColumn('clients',$column,$definition);
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, client_id BIGINT UNSIGNED NOT NULL,
            payment_date DATE NOT NULL, amount DECIMAL(12,2) NOT NULL,
            request_key VARCHAR(80) NOT NULL UNIQUE, created_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_client_payment (client_id,payment_date),
            FOREIGN KEY (client_id) REFERENCES clients(id), FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (5)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_social_links (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            platform_name VARCHAR(100) NOT NULL,
            url VARCHAR(2048) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_client_social_links (client_id),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec("INSERT INTO client_social_links (client_id,platform_name,url)
            SELECT c.id,'Social media',c.social_media_url FROM clients c
            WHERE c.social_media_url<>'' AND NOT EXISTS (
                SELECT 1 FROM client_social_links l WHERE l.client_id=c.id AND l.url=c.social_media_url
            )");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (6)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_attendance_sessions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id BIGINT UNSIGNED NOT NULL,
            login_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            logout_at DATETIME NULL,
            active_employee_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN logout_at IS NULL THEN employee_id ELSE NULL END) STORED,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_active_employee_session (active_employee_id),
            INDEX idx_employee_attendance_history (employee_id,login_at),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (7)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_attendance_days (
            employee_id BIGINT UNSIGNED NOT NULL,
            attendance_date DATE NOT NULL,
            status ENUM('pending','present','leave') NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (employee_id,attendance_date),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (8)');
        $addColumn('work_assignments','time_spent_hours','DECIMAL(7,2) NOT NULL DEFAULT 0.00');
        $addColumn('daily_work_entries','time_spent_hours','DECIMAL(7,2) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (9)');
        $hasAssignmentMinutes=(bool)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='work_assignments' AND COLUMN_NAME='time_spent_minutes'")->fetchColumn();
        $hasEntryMinutes=(bool)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='daily_work_entries' AND COLUMN_NAME='time_spent_minutes'")->fetchColumn();
        $addColumn('work_assignments','time_spent_minutes','INT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('daily_work_entries','time_spent_minutes','INT UNSIGNED NULL');
        $addColumn('daily_work_entries','work_type',"ENUM('poster','video_editing','carousel') NULL");
        if (!$hasAssignmentMinutes) $pdo->exec('UPDATE work_assignments SET time_spent_minutes=ROUND(time_spent_hours*60)');
        if (!$hasEntryMinutes) $pdo->exec('UPDATE daily_work_entries SET time_spent_minutes=ROUND(time_spent_hours*60) WHERE time_spent_hours IS NOT NULL');
        portal_install_view($pdo, "CREATE OR REPLACE VIEW v_employee_totals AS SELECT COUNT(*) AS total_employees, COALESCE(SUM(account_status='active'),0) AS active_employees, COALESCE(SUM(account_status='inactive'),0) AS inactive_employees FROM users WHERE role='employee' AND deleted_at IS NULL");
        portal_install_view($pdo, 'CREATE OR REPLACE VIEW v_client_totals AS SELECT COUNT(*) AS total_clients,COALESCE(SUM(is_active=1),0) AS active_clients FROM clients WHERE deleted_at IS NULL');
        portal_install_view($pdo, "CREATE OR REPLACE VIEW v_employee_directory AS SELECT u.id,u.full_name,u.email,u.username,u.account_status,u.avatar_path,ep.designation,ep.joining_date,ep.manager_id,d.id AS department_id,d.code AS department_code,d.name AS department_name FROM users u JOIN employee_profiles ep ON ep.user_id=u.id JOIN departments d ON d.id=ep.department_id WHERE u.role='employee' AND u.deleted_at IS NULL");
        portal_install_view($pdo, 'CREATE OR REPLACE VIEW v_daily_work_export AS SELECT ROW_NUMBER() OVER (PARTITION BY s.id ORDER BY e.row_order,e.id) AS s_no,s.work_date,s.employee_id,u.full_name AS employee_name,d.name AS department_name,c.client_name,s.submission_status,s.submitted_at,s.review_status,s.manager_remark,e.* FROM daily_work_submissions s JOIN users u ON u.id=s.employee_id JOIN departments d ON d.id=s.department_id JOIN daily_work_entries e ON e.submission_id=s.id LEFT JOIN clients c ON c.id=e.client_id');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (10)');
        $addColumn('employee_profiles','other_benefit_amount','DECIMAL(12,2) NOT NULL DEFAULT 0.00');
        $addColumn('employee_salary_history','other_benefit_amount','DECIMAL(12,2) NOT NULL DEFAULT 0.00');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (11)');
        $pdo->exec("ALTER TABLE users MODIFY role ENUM('manager','admin','employee','client') NOT NULL");
        $addColumn('users','credential_cipher','TEXT NULL');
        $addColumn('clients','user_id','BIGINT UNSIGNED NULL UNIQUE');
        $addColumn('clients','client_type',"ENUM('premium','non-premium') NOT NULL DEFAULT 'non-premium'");
        $addColumn('client_social_links','username',"VARCHAR(255) NOT NULL DEFAULT ''");
        $addColumn('client_social_links','password_cipher','TEXT NULL');
        $addColumn('employee_profiles','pf_number',"VARCHAR(100) NOT NULL DEFAULT ''");
        $addColumn('employee_profiles','esi_number',"VARCHAR(100) NOT NULL DEFAULT ''");
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_work_reports (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, client_id BIGINT UNSIGNED NOT NULL,
            report_date DATE NOT NULL, work_type ENUM('reel','poster','carousel','other') NOT NULL DEFAULT 'other',
            title VARCHAR(255) NOT NULL DEFAULT '', content_source ENUM('client','own') NULL,
            received_at DATETIME NULL, started_at DATETIME NULL, sent_at DATETIME NULL,
            approved_at DATETIME NULL, uploaded_at DATETIME NULL, platform VARCHAR(255) NOT NULL DEFAULT '',
            remarks TEXT NULL, created_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_client_report_date (client_id,report_date),
            FOREIGN KEY (client_id) REFERENCES clients(id), FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (12)');
        $pdo->exec('ALTER TABLE work_assignments MODIFY client_id BIGINT UNSIGNED NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (13)');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (14)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_login_tokens (
            selector CHAR(32) PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
            validator_hash CHAR(64) NOT NULL, password_fingerprint CHAR(64) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_login_token_user (user_id),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        // An unfinished previous day must retain its empty logout time without
        // blocking a fresh attendance login on the next calendar date.
        $addColumn('employee_attendance_sessions','active_attendance_date','DATE GENERATED ALWAYS AS (CASE WHEN logout_at IS NULL THEN DATE(login_at) ELSE NULL END) STORED');
        if (!$pdo->query("SHOW INDEX FROM employee_attendance_sessions WHERE Key_name='uq_attendance_open_day'")->fetch()) $pdo->exec('ALTER TABLE employee_attendance_sessions ADD UNIQUE KEY uq_attendance_open_day (employee_id,active_attendance_date)');
        if ($pdo->query("SHOW INDEX FROM employee_attendance_sessions WHERE Key_name='uq_active_employee_session'")->fetch()) $pdo->exec('ALTER TABLE employee_attendance_sessions DROP INDEX uq_active_employee_session');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (15)');
        $addColumn('clients','monthly_blogs','INT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('clients','monthly_work_remark','TEXT NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (16)');
        $addColumn('clients','domain_provider','VARCHAR(100) NULL');
        $addColumn('clients','domain_username','VARCHAR(255) NULL');
        $addColumn('clients','domain_password_cipher','TEXT NULL');
        $addColumn('clients','domain_expiry','DATE NULL');
        $addColumn('clients','gmb_username','VARCHAR(255) NULL');
        $addColumn('clients','gmb_password_cipher','TEXT NULL');
        $addColumn('clients','gmb_access_granted','TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (17)');
        $addColumn('clients','domain_name','VARCHAR(255) NULL');
        $pdo->exec("INSERT IGNORE INTO leave_types (name) VALUES ('Permission')");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (18)');
        $addColumn('client_requirements','department_id','BIGINT UNSIGNED NULL');
        if (!$pdo->query("SHOW INDEX FROM client_requirements WHERE Key_name='idx_requirement_department' ")->fetch()) $pdo->exec('ALTER TABLE client_requirements ADD INDEX idx_requirement_department (department_id,due_date)');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (19)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_conversations (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            conversation_type ENUM('group','private') NOT NULL,
            title VARCHAR(120) NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_chat_conversation_updated (updated_at),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_participants (
            conversation_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            added_by BIGINT UNSIGNED NOT NULL,
            joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (conversation_id,user_id),
            INDEX idx_chat_participant_user (user_id,conversation_id),
            FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (added_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            conversation_id BIGINT UNSIGNED NOT NULL,
            sender_id BIGINT UNSIGNED NOT NULL,
            body TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_chat_message_conversation (conversation_id,id),
            FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE,
            FOREIGN KEY (sender_id) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (20)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_attachments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            message_id BIGINT UNSIGNED NOT NULL,
            original_file_name VARCHAR(255) NOT NULL,
            storage_path VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_size_bytes BIGINT UNSIGNED NOT NULL,
            uploaded_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_chat_attachment_message (message_id),
            FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
            FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (21)');
        $addColumn('work_assignments','editing_type','VARCHAR(50) NULL');
        $addColumn('work_assignments','reference_link','TEXT NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS work_assignment_attachments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            assignment_id BIGINT UNSIGNED NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(255) NOT NULL,
            mime_type VARCHAR(100) NOT NULL,
            file_size BIGINT UNSIGNED NOT NULL,
            uploaded_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_assignment_attachment_assignment (assignment_id),
            FOREIGN KEY (assignment_id) REFERENCES work_assignments(id) ON DELETE CASCADE,
            FOREIGN KEY (uploaded_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (22)');
        $addColumn('client_work_reports','reviews_received','INT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('client_work_reports','replies_sent','INT UNSIGNED NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (23)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS todo_tasks (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(500) NOT NULL DEFAULT '',
            expected_date DATE NULL,
            end_date DATE NULL,
            remark TEXT NULL,
            status ENUM('open','completed') NOT NULL DEFAULT 'open',
            completed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_todo_user_status (user_id,status),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (24)');
        $addColumn('departments','head_user_id','BIGINT UNSIGNED NULL');
        $addColumn('departments','description',"VARCHAR(255) NOT NULL DEFAULT ''");
        $addColumn('departments','card_color',"VARCHAR(20) NOT NULL DEFAULT 'navy'");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (25)');
        foreach (['date_of_birth'=>'DATE NULL','gender'=>"VARCHAR(20) NOT NULL DEFAULT ''",'address'=>"VARCHAR(500) NOT NULL DEFAULT ''",'work_timings'=>"VARCHAR(100) NOT NULL DEFAULT ''",'employment_type'=>"VARCHAR(20) NOT NULL DEFAULT 'full_time'"] as $column=>$definition) $addColumn('employee_profiles',$column,$definition);
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (26)');
        $addColumn('clients','industry','VARCHAR(60) NOT NULL DEFAULT \'\'');
        $addColumn('clients','contact_person','VARCHAR(150) NOT NULL DEFAULT \'\'');
        $addColumn('clients','contact_designation','VARCHAR(150) NOT NULL DEFAULT \'\'');
        $addColumn('clients','whatsapp','VARCHAR(30) NOT NULL DEFAULT \'\'');
        $addColumn('clients','email','VARCHAR(254) NOT NULL DEFAULT \'\'');
        $addColumn('clients','city','VARCHAR(100) NOT NULL DEFAULT \'\'');
        $addColumn('clients','gst_number','VARCHAR(30) NOT NULL DEFAULT \'\'');
        $addColumn('clients','address','VARCHAR(500) NOT NULL DEFAULT \'\'');
        $addColumn('clients','services','TEXT NULL');
        $addColumn('clients','account_manager_id','BIGINT UNSIGNED NULL');
        $addColumn('clients','lead_department_id','BIGINT UNSIGNED NULL');
        $addColumn('clients','billing_cycle','VARCHAR(20) NOT NULL DEFAULT \'monthly\'');
        $addColumn('clients','team_notes','TEXT NULL');
        $addColumn('clients','client_status','VARCHAR(20) NOT NULL DEFAULT \'active\'');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (27)');
        $addColumn('work_assignments','priority',"VARCHAR(10) NOT NULL DEFAULT 'normal'");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (28)');
        $addColumn('employee_attendance_days','marked_status','VARCHAR(10) NULL');
        $addColumn('employee_attendance_days','marked_by','BIGINT UNSIGNED NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (29)');
        $announcementsExisted = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='announcements'")->fetchColumn();
        $pdo->exec("CREATE TABLE IF NOT EXISTS announcements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            message TEXT NOT NULL,
            audience VARCHAR(255) NOT NULL DEFAULT 'All employees',
            recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
            sender_id BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_announcements_created (created_at)
        ) ENGINE=InnoDB");
        if (!$announcementsExisted) {
            // Carry over announcements that were sent before this table existed.
            $pdo->exec("INSERT INTO announcements (title,message,audience,recipient_count,sender_id,created_at)
                SELECT n.title,n.message,'Employees',COUNT(*),MIN(n.sender_id),MIN(n.created_at)
                FROM notifications n JOIN users sender ON sender.id=n.sender_id AND sender.role IN ('admin','manager')
                JOIN users recipient ON recipient.id=n.recipient_id AND recipient.role='employee'
                WHERE n.notification_type='general' AND n.title NOT LIKE '%task assigned' AND n.title NOT LIKE '%tasks assigned'
                  AND n.title NOT IN ('Work assignment updated','Reminder: task pending') AND n.title NOT LIKE '%submitted an assigned task update' AND n.title NOT LIKE 'Work report %'
                GROUP BY n.title,n.message,DATE(n.created_at)");
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (30)');
        // Chat read receipts ("Seen"), unread counts and online presence.
        $addColumn('chat_participants','last_read_message_id','BIGINT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('users','last_seen_at','DATETIME NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (31)');
        // Daily work: department-specific work types (Reel, Thumbnail, New page…) and an output link per entry.
        $pdo->exec('ALTER TABLE daily_work_entries MODIFY COLUMN work_type VARCHAR(40) NULL');
        $addColumn('daily_work_entries','output_link','VARCHAR(500) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (32)');
        // Assigned work timer: start / pause / resume / finish. Older installs were missing the base timer columns.
        $hadResumeColumn = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='work_assignments' AND COLUMN_NAME='timer_resumed_at'")->fetchColumn();
        $addColumn('work_assignments','started_at','DATETIME NULL');
        $addColumn('work_assignments','completed_at','DATETIME NULL');
        $addColumn('work_assignments','time_spent_seconds','INT UNSIGNED NULL');
        $addColumn('work_assignments','timer_resumed_at','DATETIME NULL');
        $addColumn('work_assignments','timer_accumulated_seconds','INT UNSIGNED NOT NULL DEFAULT 0');
        if (!$hadResumeColumn) {
            // Timers that were already running keep running from their original start time.
            $pdo->exec('UPDATE work_assignments SET timer_resumed_at=started_at WHERE started_at IS NOT NULL AND completed_at IS NULL');
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (33)');
        // Payslips up to 100 MB are kept as files in storage/payslips (older ones stay in file_content).
        $addColumn('payslips','file_path','VARCHAR(255) NULL');
        $pdo->exec('ALTER TABLE payslips MODIFY COLUMN file_content MEDIUMBLOB NULL');
        // Office timing set by admin (default for everyone) and optional per-employee shift (e.g. night shift).
        $pdo->exec("CREATE TABLE IF NOT EXISTS portal_settings (
            setting_key VARCHAR(64) PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_by BIGINT UNSIGNED NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
        $pdo->exec("INSERT IGNORE INTO portal_settings (setting_key,setting_value) VALUES ('office_start','10:00'),('office_end','19:00')");
        $addColumn('employee_profiles','shift_start','TIME NULL');
        $addColumn('employee_profiles','shift_end','TIME NULL');
        $addColumn('employee_profiles','shift_label',"VARCHAR(60) NOT NULL DEFAULT ''");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (34)');
        // Day-wise salary: extra hours and missed logouts go to the admin for approval (amount + remark).
        $pdo->exec("CREATE TABLE IF NOT EXISTS attendance_reviews (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            kind ENUM('overtime','missed_logout') NOT NULL,
            worked_seconds INT UNSIGNED NOT NULL DEFAULT 0,
            status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            remark VARCHAR(500) NOT NULL DEFAULT '',
            reviewed_by BIGINT UNSIGNED NULL,
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_attendance_review (employee_id,work_date,kind),
            INDEX idx_attendance_review_status (status,work_date),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id) ON DELETE RESTRICT,
            FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec("INSERT IGNORE INTO portal_settings (setting_key,setting_value) VALUES ('duty_hours','8')");
        // PF and ESI are now taken on the full monthly salary (earlier: half). Recalculate current and future
        // salary periods once; closed past periods keep the amounts that were actually paid.
        if (!(int) $pdo->query('SELECT COUNT(*) FROM portal_schema_versions WHERE version=35')->fetchColumn()) {
            $pdo->exec("UPDATE employee_profiles SET esi_basis='gross'");
            $pdo->exec("UPDATE employee_salary_history SET esi_basis='gross',pf_base=amount,esi_base=amount,
                employee_pf=IF(benefit_pf,ROUND(amount*0.12,2),0),company_pf=employee_pf,
                employee_esi=IF(benefit_esi,ROUND(amount*0.0075,2),0),company_esi=IF(benefit_esi,ROUND(amount*0.0325,2),0),
                net_salary=GREATEST(0,amount-employee_pf-employee_esi+other_benefit_amount)
                WHERE effective_to IS NULL OR effective_to>=CURDATE()");
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (35)');
        // Amounts the admin adds to or cuts from an employee's salary (bonus, fine, advance…), with a reason.
        $pdo->exec("CREATE TABLE IF NOT EXISTS salary_adjustments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id BIGINT UNSIGNED NOT NULL,
            adjustment_date DATE NOT NULL,
            kind ENUM('add','cut') NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            reason VARCHAR(500) NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_salary_adjustment (employee_id,adjustment_date),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id) ON DELETE RESTRICT,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (36)');
        // My desk (admin): richer to-dos, money to pay, and the daily WhatsApp summary settings.
        $addColumn('todo_tasks', 'category', "VARCHAR(10) NOT NULL DEFAULT 'office'");
        $addColumn('todo_tasks', 'client_id', 'BIGINT UNSIGNED NULL');
        $addColumn('todo_tasks', 'due_time', 'TIME NULL');
        $addColumn('todo_tasks', 'is_urgent', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('todo_tasks', 'auto_key', 'VARCHAR(80) NULL');
        if (!$pdo->query("SHOW INDEX FROM todo_tasks WHERE Key_name='uq_todo_auto'")->fetch()) $pdo->exec('ALTER TABLE todo_tasks ADD UNIQUE KEY uq_todo_auto (user_id,auto_key)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS office_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(200) NOT NULL,
            category ENUM('vendor','freelancer','rent','utility','salary','other') NOT NULL DEFAULT 'other',
            note VARCHAR(255) NOT NULL DEFAULT '',
            amount DECIMAL(12,2) NOT NULL,
            due_date DATE NOT NULL,
            paid_at DATETIME NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_office_payment_due (paid_at,due_date),
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $pdo->exec("INSERT IGNORE INTO portal_settings (setting_key,setting_value) VALUES ('wa_summary_enabled','1'),('wa_summary_time','20:00'),('wa_summary_items','work,late,overdue,money')");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (37)');
        // Premium tools / apps the office pays for (Claude AI, Canva…) with their login details (password encrypted).
        $pdo->exec("CREATE TABLE IF NOT EXISTS premium_tools (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tool_name VARCHAR(150) NOT NULL,
            tool_url VARCHAR(2048) NOT NULL DEFAULT '',
            login_email VARCHAR(255) NOT NULL DEFAULT '',
            username VARCHAR(255) NOT NULL DEFAULT '',
            password_cipher TEXT NULL,
            plan_name VARCHAR(100) NOT NULL DEFAULT '',
            renewal_date DATE NULL,
            notes VARCHAR(1000) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_premium_tools_name (tool_name),
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        // Vendors (printers, freelancers, suppliers…) added the same way as clients, with payments made to them.
        $pdo->exec("CREATE TABLE IF NOT EXISTS vendors (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            vendor_name VARCHAR(150) NOT NULL,
            service_type VARCHAR(100) NOT NULL DEFAULT '',
            contact_person VARCHAR(150) NOT NULL DEFAULT '',
            phone VARCHAR(30) NOT NULL DEFAULT '',
            email VARCHAR(255) NOT NULL DEFAULT '',
            website_url VARCHAR(2048) NOT NULL DEFAULT '',
            address VARCHAR(500) NOT NULL DEFAULT '',
            gst_number VARCHAR(30) NOT NULL DEFAULT '',
            bank_details VARCHAR(500) NOT NULL DEFAULT '',
            starting_date DATE NULL,
            ending_date DATE NULL,
            vendor_status VARCHAR(10) NOT NULL DEFAULT 'active',
            login_url VARCHAR(2048) NOT NULL DEFAULT '',
            login_username VARCHAR(255) NOT NULL DEFAULT '',
            login_password_cipher TEXT NULL,
            payment_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            notes VARCHAR(2000) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_vendors_name (vendor_name),
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            vendor_id BIGINT UNSIGNED NOT NULL,
            payment_date DATE NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            note VARCHAR(255) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_vendor_payments (vendor_id,payment_date),
            FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        // Wishes: festival posters / messages (or a red warning) that pop up when the person next opens the portal.
        $pdo->exec("CREATE TABLE IF NOT EXISTS wishes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            audience ENUM('employee','client') NOT NULL,
            tone ENUM('wish','danger') NOT NULL DEFAULT 'wish',
            title VARCHAR(200) NOT NULL DEFAULT '',
            message TEXT NOT NULL,
            poster_path VARCHAR(255) NULL,
            audience_label VARCHAR(255) NOT NULL DEFAULT '',
            recipient_count INT UNSIGNED NOT NULL DEFAULT 0,
            sender_id BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_wishes_created (created_at),
            FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS wish_recipients (
            wish_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            seen_at DATETIME NULL,
            PRIMARY KEY (wish_id,user_id),
            INDEX idx_wish_recipient_unseen (user_id,seen_at),
            FOREIGN KEY (wish_id) REFERENCES wishes(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        // Split timings (e.g. 7–10 PM and 5–8 AM) and own duty hours per employee.
        $addColumn('employee_profiles', 'shift_slots', 'TEXT NULL');
        $addColumn('employee_profiles', 'shift_hours', 'DECIMAL(4,2) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (38)');
        // Wish popups show on the first 5 visits (log-ins), then stop.
        $addColumn('wish_recipients', 'show_count', 'TINYINT UNSIGNED NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (39)');
        // References: new clients referred by an existing client or by someone else.
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_references (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            referrer_client_id BIGINT UNSIGNED NULL,
            referrer_name VARCHAR(150) NOT NULL DEFAULT '',
            client_name VARCHAR(150) NOT NULL,
            client_phone VARCHAR(30) NOT NULL,
            note VARCHAR(500) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_reference_referrer (referrer_client_id),
            FOREIGN KEY (referrer_client_id) REFERENCES clients(id) ON DELETE SET NULL,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (40)');
        // Managing Director pages given to employees (Employee access page).
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_page_access (
            user_id BIGINT UNSIGNED NOT NULL,
            feature VARCHAR(40) NOT NULL,
            granted_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id,feature),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (41)');
        // Hours employees: a monthly hours target (e.g. 150) instead of full-time office timing; paid per hour worked.
        $addColumn('employee_profiles', 'monthly_hours', 'DECIMAL(6,2) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (42)');
        // Invoices raised to clients from the Managing Director's Invoices page.
        $pdo->exec("CREATE TABLE IF NOT EXISTS invoices (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            invoice_no VARCHAR(40) NOT NULL UNIQUE,
            client_id BIGINT UNSIGNED NOT NULL,
            invoice_date DATE NOT NULL,
            due_date DATE NULL,
            gst_type VARCHAR(12) NOT NULL DEFAULT 'none',
            gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(12) NOT NULL DEFAULT 'unpaid',
            notes VARCHAR(2000) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_invoice_client (client_id,invoice_date),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS invoice_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            invoice_id BIGINT UNSIGNED NOT NULL,
            sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            description VARCHAR(500) NOT NULL,
            hsn_sac VARCHAR(20) NOT NULL DEFAULT '',
            quantity DECIMAL(10,2) NOT NULL DEFAULT 1.00,
            rate DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            INDEX idx_invoice_items (invoice_id,sort_order),
            FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (43)');
        // Invoice format: service name + discount % per item, advance received on the invoice.
        $addColumn('invoice_items', 'service_name', "VARCHAR(150) NOT NULL DEFAULT ''");
        $addColumn('invoice_items', 'discount_percent', 'DECIMAL(5,2) NOT NULL DEFAULT 0.00');
        $addColumn('invoices', 'advance', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (44)');
        // Content schedule: edited reels/posters are set to go out at a date & time; the employee gets a reminder.
        $pdo->exec("CREATE TABLE IF NOT EXISTS content_schedule (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            employee_id BIGINT UNSIGNED NULL,
            content_type VARCHAR(20) NOT NULL DEFAULT 'reel',
            title VARCHAR(255) NOT NULL,
            platforms VARCHAR(255) NOT NULL DEFAULT '',
            media_link VARCHAR(2048) NOT NULL DEFAULT '',
            caption TEXT NULL,
            scheduled_at DATETIME NOT NULL,
            status VARCHAR(12) NOT NULL DEFAULT 'scheduled',
            reminded_at DATETIME NULL,
            done_at DATETIME NULL,
            done_by BIGINT UNSIGNED NULL,
            done_note VARCHAR(1000) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_schedule_due (status,reminded_at,scheduled_at),
            INDEX idx_schedule_employee (employee_id,scheduled_at),
            INDEX idx_schedule_client (client_id,scheduled_at),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (employee_id) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (done_by) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (45)');
        // Content schedule: several links per item and uploaded files (reel video, thumbnail...).
        $pdo->exec('ALTER TABLE content_schedule MODIFY media_link TEXT NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS content_schedule_files (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            schedule_id BIGINT UNSIGNED NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            mime_type VARCHAR(150) NOT NULL DEFAULT '',
            file_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
            uploaded_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_schedule_files (schedule_id),
            FOREIGN KEY (schedule_id) REFERENCES content_schedule(id) ON DELETE CASCADE,
            FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (46)');
        // Chat: senders can delete their own messages (kept as a "deleted" placeholder).
        $addColumn('chat_messages','deleted_at','DATETIME NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (47)');
        // Zoom meetings: added by the Managing Director / managers, joined inside the portal (Meeting SDK) or in the Zoom app.
        $pdo->exec("CREATE TABLE IF NOT EXISTS zoom_meetings (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            title VARCHAR(150) NOT NULL,
            meeting_number VARCHAR(20) NOT NULL,
            passcode VARCHAR(100) NOT NULL DEFAULT '',
            join_url VARCHAR(2048) NOT NULL DEFAULT '',
            starts_at DATETIME NOT NULL,
            duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
            notes VARCHAR(1000) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_zoom_meetings_start (deleted_at,starts_at),
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (48)');
        // Instant Zoom meetings created through the connected Zoom account (host joins with a ZAK token).
        $addColumn('zoom_meetings','is_instant','TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (49)');
        // Client meetings & shoots: the Managing Director plans a meeting (live / Google Meet / other) and a shoot
        // (our team / client / other) for a client; the client sees it and confirms or asks for a change.
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_engagements (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(150) NOT NULL DEFAULT '',
            meeting_type VARCHAR(20) NOT NULL DEFAULT 'none',
            meeting_other VARCHAR(150) NOT NULL DEFAULT '',
            meeting_at DATETIME NULL,
            meeting_place VARCHAR(2048) NOT NULL DEFAULT '',
            shoot_type VARCHAR(20) NOT NULL DEFAULT 'none',
            shoot_other VARCHAR(150) NOT NULL DEFAULT '',
            shoot_at DATETIME NULL,
            shoot_place VARCHAR(500) NOT NULL DEFAULT '',
            notes VARCHAR(2000) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
            client_response VARCHAR(20) NOT NULL DEFAULT 'pending',
            client_note VARCHAR(1000) NOT NULL DEFAULT '',
            responded_at DATETIME NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_client_engagements_client (client_id,deleted_at),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (50)');
        // (Unused now — the duration field was removed; clash checks use 1 h per meeting, 3 h per shoot.)
        $addColumn('client_engagements','meeting_minutes','SMALLINT UNSIGNED NOT NULL DEFAULT 60');
        $addColumn('client_engagements','shoot_minutes','SMALLINT UNSIGNED NOT NULL DEFAULT 180');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (51)');
        // A client request sent straight to an employee from the Client requests page.
        $addColumn('work_assignments','requirement_id','BIGINT UNSIGNED NULL');
        if (!$pdo->query("SHOW INDEX FROM work_assignments WHERE Key_name='idx_assignment_requirement'")->fetch()) $pdo->exec('ALTER TABLE work_assignments ADD INDEX idx_assignment_requirement (requirement_id)');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (52)');
        // Zoom meetings whose link the portal created on the connected Zoom account (deleted there too).
        $addColumn('zoom_meetings','auto_created','TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (53)');
        // Backup copy of client request files in the database (512 KB pieces), so a file still opens if the server folder loses it.
        $pdo->exec("CREATE TABLE IF NOT EXISTS requirement_file_chunks (
            file_id BIGINT UNSIGNED NOT NULL,
            seq INT UNSIGNED NOT NULL,
            data MEDIUMBLOB NOT NULL,
            PRIMARY KEY (file_id,seq),
            FOREIGN KEY (file_id) REFERENCES requirement_files(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (54)');
        // Client request shown to every employee (Managing Director: Assign → Show to all employees).
        $addColumn('client_requirements','shared_with_all','TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (55)');
        // Monthly client meeting: set on the client form (day of month + time). The client can ask to move it and the
        // Managing Director can move it directly — for 1 month, a few months, or permanently.
        $addColumn('clients', 'meeting_day', 'TINYINT UNSIGNED NULL');
        $addColumn('clients', 'meeting_time', 'TIME NULL');
        $addColumn('clients', 'meeting_mode', "VARCHAR(20) NOT NULL DEFAULT 'live'");
        $addColumn('clients', 'meeting_place', "VARCHAR(2048) NOT NULL DEFAULT ''");
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_meeting_changes (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            meeting_day TINYINT UNSIGNED NOT NULL,
            meeting_time TIME NOT NULL,
            start_month DATE NOT NULL,
            months SMALLINT UNSIGNED NULL,
            reason VARCHAR(1000) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            requested_by BIGINT UNSIGNED NULL,
            decided_by BIGINT UNSIGNED NULL,
            decided_at DATETIME NULL,
            decision_note VARCHAR(500) NOT NULL DEFAULT '',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_meeting_changes_client (client_id,status,start_month),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (decided_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        // Quotations live in the invoices table (doc_type) and can be converted into an invoice.
        $addColumn('invoices', 'doc_type', "VARCHAR(12) NOT NULL DEFAULT 'invoice'");
        $addColumn('invoices', 'converted_invoice_id', 'BIGINT UNSIGNED NULL');
        $addColumn('invoices', 'from_quotation_id', 'BIGINT UNSIGNED NULL');
        $addColumn('invoices', 'bank_account_id', 'BIGINT UNSIGNED NULL');
        $addColumn('invoices', 'client_response_at', 'DATETIME NULL');
        // GST per service line (0% when the service has no GST).
        $hadItemGst = $pdo->query("SHOW COLUMNS FROM invoice_items LIKE 'gst_rate'")->fetch();
        $addColumn('invoice_items', 'gst_rate', 'DECIMAL(5,2) NOT NULL DEFAULT 0.00');
        $addColumn('invoice_items', 'gst_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0.00');
        if (!$hadItemGst) {
            // Older invoices had one GST % for the whole invoice: copy it onto each line.
            $pdo->exec("UPDATE invoice_items it JOIN invoices i ON i.id=it.invoice_id SET it.gst_rate=i.gst_rate,it.gst_amount=ROUND(it.amount*i.gst_rate/100,2) WHERE i.gst_type<>'none' AND i.gst_rate>0");
        }
        // Bank accounts printed on invoices (choose one per invoice).
        $pdo->exec("CREATE TABLE IF NOT EXISTS bank_accounts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            label VARCHAR(100) NOT NULL DEFAULT '',
            bank_name VARCHAR(150) NOT NULL DEFAULT '',
            account_name VARCHAR(150) NOT NULL DEFAULT '',
            account_no VARCHAR(40) NOT NULL DEFAULT '',
            ifsc VARCHAR(20) NOT NULL DEFAULT '',
            branch VARCHAR(150) NOT NULL DEFAULT '',
            upi_id VARCHAR(100) NOT NULL DEFAULT '',
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL
        ) ENGINE=InnoDB");
        if (!(int) $pdo->query('SELECT COUNT(*) FROM bank_accounts')->fetchColumn()) {
            $info = is_file(dirname(__DIR__) . '/includes/payment-details.php') ? (array) require dirname(__DIR__) . '/includes/payment-details.php' : [];
            if (trim((string) ($info['account_no'] ?? '')) !== '') {
                $stmt = $pdo->prepare('INSERT INTO bank_accounts (label,bank_name,account_name,account_no,ifsc,upi_id,is_default) VALUES (?,?,?,?,?,?,1)');
                $stmt->execute([trim((string) ($info['bank_name'] ?? 'Main account')), trim((string) ($info['bank_name'] ?? '')), trim((string) ($info['account_name'] ?? '')), trim((string) $info['account_no']), trim((string) ($info['ifsc'] ?? '')), trim((string) ($info['upi_id'] ?? ''))]);
            }
        }
        // Chat with clients: the Managing Director / managers chat with clients; groups can mix employees and clients.
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (56)');
        // Chat messages raise a notification that opens the conversation (one per conversation until it is read).
        $addColumn('notifications', 'chat_conversation_id', 'BIGINT UNSIGNED NULL');
        if (!$pdo->query("SHOW INDEX FROM notifications WHERE Key_name='idx_notification_chat'")->fetch()) $pdo->exec('ALTER TABLE notifications ADD INDEX idx_notification_chat (recipient_id,chat_conversation_id,read_at)');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (57)');
        // Services for invoice / quotation lines, added by the Managing Director (no built-in list).
        $pdo->exec("CREATE TABLE IF NOT EXISTS invoice_services (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            description VARCHAR(500) NOT NULL DEFAULT '',
            rate DECIMAL(12,2) NULL,
            gst_rate DECIMAL(5,2) NOT NULL DEFAULT 18.00,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            deleted_at DATETIME NULL,
            INDEX idx_invoice_services_name (deleted_at,name)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (58)');
        // Track whether a client was added for project delivery or quotation only.
        $addColumn('clients', 'client_purpose', "VARCHAR(20) NOT NULL DEFAULT 'project'");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (59)');
        $addColumn('clients', 'development_services', 'TEXT NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (60)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_development_presets (
            preset_key VARCHAR(20) PRIMARY KEY,
            page_count INT UNSIGNED NULL,
            name VARCHAR(150) NOT NULL DEFAULT '',
            platform VARCHAR(20) NOT NULL DEFAULT '',
            description VARCHAR(500) NOT NULL DEFAULT '',
            rate DECIMAL(12,2) NOT NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (61)');
        $addColumn('client_references', 'source', 'VARCHAR(20) NULL');
        $addColumn('client_references', 'referrer_employee_id', 'BIGINT UNSIGNED NULL, ADD CONSTRAINT fk_reference_employee FOREIGN KEY (referrer_employee_id) REFERENCES users(id) ON DELETE SET NULL');
        $addColumn('client_payments', 'initiated_on', 'DATE NULL');
        $addColumn('client_payments', 'payment_method', "VARCHAR(80) NOT NULL DEFAULT ''");
        $addColumn('client_payments', 'payment_note', "VARCHAR(500) NOT NULL DEFAULT ''");
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_follow_ups (
            client_id BIGINT UNSIGNED PRIMARY KEY,
            requirement VARCHAR(5000) NOT NULL DEFAULT '',
            quoted_price DECIMAL(12,2) NULL,
            client_offer DECIMAL(12,2) NULL,
            services_taken VARCHAR(1000) NOT NULL DEFAULT '',
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_visits (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            requested_on DATE NULL,
            visited_on DATE NULL,
            meeting_on DATE NULL,
            meeting_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            employee_id BIGINT UNSIGNED NULL,
            employee_name VARCHAR(150) NOT NULL DEFAULT '',
            visitor_name VARCHAR(150) NOT NULL DEFAULT '',
            note VARCHAR(1000) NOT NULL DEFAULT '',
            request_key CHAR(32) NOT NULL,
            UNIQUE KEY uq_client_visit_request (client_id,request_key),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            FOREIGN KEY (employee_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_monthly_reviews (
            client_id BIGINT UNSIGNED NOT NULL,
            review_month DATE NOT NULL,
            score DECIMAL(5,2) NOT NULL CHECK (score BETWEEN 0 AND 100),
            feedback VARCHAR(1000) NOT NULL DEFAULT '',
            updated_by BIGINT UNSIGNED NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (client_id,review_month),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (62)');
        $addColumn('employee_profiles', 'is_marketing', 'TINYINT(1) NOT NULL DEFAULT 0');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (63)');
        $addColumn('clients', 'design_fonts', 'TEXT NULL');
        $addColumn('clients', 'design_colors', 'TEXT NULL');
        $addColumn('clients', 'intro_notes', 'TEXT NULL');
        $addColumn('clients', 'outro_notes', 'TEXT NULL');
        $addColumn('clients', 'design_rules', 'TEXT NULL');
        $addColumn('client_references', 'new_client_id', 'BIGINT UNSIGNED NULL, ADD UNIQUE KEY uq_reference_new_client (new_client_id), ADD FOREIGN KEY (new_client_id) REFERENCES clients(id) ON DELETE CASCADE');
        $addColumn('client_visits', 'initial_visit', 'TINYINT NULL, ADD UNIQUE KEY uq_client_initial_visit (client_id,initial_visit)');
        $addColumn('client_requirements', 'payment_proof_url', 'VARCHAR(2048) NULL');
        $addColumn('content_schedule', 'purpose', "ENUM('send','publish') NOT NULL DEFAULT 'send'");
        $addColumn('content_schedule', 'source_schedule_id', 'BIGINT UNSIGNED NULL, ADD UNIQUE KEY uq_schedule_source (source_schedule_id), ADD FOREIGN KEY (source_schedule_id) REFERENCES content_schedule(id) ON DELETE SET NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (64)');
        $addColumn('clients', 'ongoing_project', 'TEXT NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (65)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_extra_meetings (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            meeting_date DATE NOT NULL,
            purpose VARCHAR(1000) NOT NULL,
            request_key CHAR(32) NOT NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_extra_meeting_request (client_id,request_key),
            INDEX idx_extra_meeting_date (client_id,meeting_date),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_payment_images (
            payment_id BIGINT UNSIGNED PRIMARY KEY,
            mime_type VARCHAR(32) NOT NULL,
            image_data MEDIUMBLOB NOT NULL,
            FOREIGN KEY (payment_id) REFERENCES client_payments(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (66)');
        $addColumn('client_payments', 'follow_up_slot', 'TINYINT UNSIGNED NULL, ADD UNIQUE KEY uq_client_payment_follow_up (client_id,follow_up_slot)');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (67)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_prospects (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            business_name VARCHAR(150) NOT NULL,
            contact_person VARCHAR(150) NOT NULL DEFAULT '',
            phone VARCHAR(30) NOT NULL DEFAULT '',
            visited_on DATE NULL,
            next_follow_up_on DATE NULL,
            status ENUM('pending','on_hold','not_proceeding','confirmed') NOT NULL DEFAULT 'pending',
            requirements TEXT NOT NULL,
            quoted_price DECIMAL(12,2) NULL,
            notes VARCHAR(1000) NOT NULL DEFAULT '',
            client_id BIGINT UNSIGNED NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            request_key CHAR(32) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_prospect_request (request_key),
            UNIQUE KEY uq_prospect_client (client_id),
            FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (68)');
        $addColumn('client_extra_meetings', 'remarks', "VARCHAR(1000) NOT NULL DEFAULT ''");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (69)');
        $addColumn('clients', 'follow_up_create_key', 'CHAR(32) NULL, ADD UNIQUE KEY uq_client_follow_up_create (follow_up_create_key)');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (70)');
        $addColumn('client_payments', 'deleted_at', 'DATETIME NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (71)');
        $addColumn('clients', 'billing_status', 'VARCHAR(20) NULL');
        $addColumn('clients', 'billing_entries', 'MEDIUMTEXT NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (72)');
        // Managing Director logins: full (owner), records (Login 1: employees, clients, payments), work (Login 2: other work).
        $addColumn('users', 'admin_scope', "VARCHAR(10) NOT NULL DEFAULT 'full'");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (73)');
        // Client categories (Branding, Digital marketing, Website, App, Software, Printing, Other) and their details.
        $addColumn('clients', 'client_categories', 'TEXT NULL');
        $addColumn('clients', 'service_items', 'MEDIUMTEXT NULL');
        $addColumn('clients', 'printing_details', 'MEDIUMTEXT NULL');
        $addColumn('clients', 'service_guidelines', 'MEDIUMTEXT NULL');
        $addColumn('clients', 'status_remark', 'TEXT NULL');
        // Website / app / software / branding types the Managing Director picks from (and can add to).
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_service_types (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            service VARCHAR(20) NOT NULL,
            name VARCHAR(100) NOT NULL,
            sort_order INT NOT NULL DEFAULT 100,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_client_service_type (service,name)
        ) ENGINE=InnoDB");
        $defaultTypes = [
            'website' => ['Basic website', 'Static website', 'Dynamic website', 'Business / Corporate website', 'E-commerce website', 'Portfolio website', 'Landing page', 'Blog website', 'Booking / Appointment website', 'School / Education website', 'Real estate website', 'Custom web application'],
            'mobile_app' => ['Android app', 'iOS app', 'Android & iOS app', 'E-commerce app', 'Delivery app', 'Booking / Appointment app', 'Education app', 'Business app', 'Custom app'],
            'software' => ['Billing / POS software', 'CRM software', 'ERP software', 'HRMS / Payroll software', 'Inventory software', 'School management software', 'Hospital / Clinic software', 'Custom software'],
            'branding' => ['Logo design', 'Brand identity kit', 'Visiting cards', 'Letterhead', 'Brochure', 'Packaging design', 'Brand guidelines book', 'Social media kit'],
        ];
        $typeStmt = $pdo->prepare('INSERT IGNORE INTO client_service_types (service,name,sort_order) VALUES (?,?,?)');
        foreach ($defaultTypes as $service => $names) foreach ($names as $i => $typeName) $typeStmt->execute([$service, $typeName, $i + 1]);
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (74)');
        // Digital marketing paid ads: monthly budget + date-wise ad spend.
        $addColumn('clients', 'paid_ads', 'MEDIUMTEXT NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (75)');
        $addColumn('employee_profiles', 'marketing_target_leads', 'INT UNSIGNED NULL');
        $addColumn('employee_profiles', 'marketing_target_amount', 'DECIMAL(12,2) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (76)');
        $addColumn('employee_profiles', 'marketing_allowance_amount', 'DECIMAL(12,2) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (77)');
        $addColumn('employee_profiles', 'marketing_extra_fields', 'MEDIUMTEXT NULL');
        $marketingDepartment = $pdo->prepare('SELECT id,is_active FROM departments WHERE name=? LIMIT 1');
        $marketingDepartment->execute(['Marketing person']);
        $existingMarketingDepartment = $marketingDepartment->fetch(PDO::FETCH_ASSOC);
        if ($existingMarketingDepartment) {
            if (!(int)$existingMarketingDepartment['is_active']) $pdo->exec('UPDATE departments SET is_active=1 WHERE id='.(int)$existingMarketingDepartment['id']);
        } else {
            $marketingCode='marketing_person';
            $codeCheck=$pdo->prepare('SELECT id FROM departments WHERE code=? LIMIT 1');
            $codeCheck->execute([$marketingCode]);
            if ($codeCheck->fetchColumn()) $marketingCode.='_'.substr(hash('sha256',$database),0,8);
            $insertMarketingDepartment=$pdo->prepare('INSERT INTO departments (code,name) VALUES (?,?)');
            $insertMarketingDepartment->execute([$marketingCode,'Marketing person']);
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (78)');
        // An invoice or quotation can keep one privately stored PDF attachment.
        $addColumn('invoices', 'document_path', 'VARCHAR(1024) NULL');
        $addColumn('invoices', 'document_name', 'VARCHAR(255) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (79)');
        // Paid ads: one row per ad (date, platform, reel / poster, amount, who paid, payment status, results, creative file).
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_paid_ads (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            ad_date DATE NOT NULL,
            end_date DATE NULL,
            platform VARCHAR(20) NOT NULL DEFAULT 'meta',
            creative_type VARCHAR(20) NOT NULL DEFAULT 'poster',
            title VARCHAR(255) NOT NULL DEFAULT '',
            amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            paid_by ENUM('client','company') NOT NULL DEFAULT 'client',
            payment_status ENUM('paid','pending') NOT NULL DEFAULT 'paid',
            payment_done_at DATETIME NULL,
            payment_reminded_at DATETIME NULL,
            reach INT UNSIGNED NOT NULL DEFAULT 0,
            clicks INT UNSIGNED NOT NULL DEFAULT 0,
            leads INT UNSIGNED NOT NULL DEFAULT 0,
            notes TEXT NULL,
            creative_path VARCHAR(1024) NULL,
            creative_name VARCHAR(255) NULL,
            creative_mime VARCHAR(120) NULL,
            creative_size BIGINT UNSIGNED NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            deleted_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_paid_ads_client_date (client_id, ad_date),
            INDEX idx_paid_ads_pending (payment_status, deleted_at),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        // A month's work report / paid ads report sent to the client, and the client's answer (satisfied / okay / not satisfied).
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_report_feedback (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            report_month DATE NOT NULL,
            report_kind ENUM('work','paid_ads') NOT NULL,
            sent_at DATETIME NOT NULL,
            sent_by BIGINT UNSIGNED NOT NULL,
            md_note VARCHAR(1000) NOT NULL DEFAULT '',
            feedback ENUM('satisfied','okay','not_satisfied') NULL,
            feedback_note VARCHAR(1000) NOT NULL DEFAULT '',
            feedback_at DATETIME NULL,
            UNIQUE KEY uq_client_report_feedback (client_id, report_month, report_kind),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (sent_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        // Date-wise ads typed in the client form before this page existed move here once (who paid was not recorded: client).
        if (!(int) $pdo->query('SELECT COUNT(*) FROM portal_schema_versions WHERE version=80')->fetchColumn()) {
            $move = $pdo->prepare("INSERT INTO client_paid_ads (client_id,ad_date,platform,creative_type,title,amount,paid_by,payment_status,notes,created_by) VALUES (?,?,?,'other',?,?,'client','paid','',?)");
            foreach ($pdo->query("SELECT id,paid_ads,created_by FROM clients WHERE paid_ads IS NOT NULL AND paid_ads<>''")->fetchAll(PDO::FETCH_ASSOC) as $old) {
                $ads = json_decode((string) $old['paid_ads'], true);
                if (!is_array($ads) || empty($ads['entries']) || !is_array($ads['entries'])) continue;
                foreach ($ads['entries'] as $entry) {
                    $date = is_array($entry) && is_string($entry['date'] ?? null) ? $entry['date'] : '';
                    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                    if (!$parsed || $parsed->format('Y-m-d') !== $date || !is_numeric($entry['amount'] ?? null)) continue;
                    $platform = is_string($entry['platform'] ?? null) && in_array($entry['platform'], ['meta', 'google', 'youtube', 'linkedin', 'other'], true) ? $entry['platform'] : 'meta';
                    $move->execute([(int) $old['id'], $date, $platform, mb_substr(is_string($entry['note'] ?? null) ? $entry['note'] : '', 0, 255), round((float) $entry['amount'], 2), (int) $old['created_by']]);
                }
                unset($ads['entries']);
                $pdo->prepare('UPDATE clients SET paid_ads=? WHERE id=?')->execute([json_encode($ads, JSON_UNESCAPED_UNICODE), (int) $old['id']]);
            }
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (80)');
        // Money for a client's paid ads: who gave it (client or Bhavi Creations), how much, when and how.
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_funds (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            fund_date DATE NOT NULL,
            given_by ENUM('client','company') NOT NULL DEFAULT 'client',
            amount DECIMAL(12,2) NOT NULL,
            payment_mode VARCHAR(20) NOT NULL DEFAULT '',
            note VARCHAR(500) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NOT NULL,
            deleted_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ad_funds_client_date (client_id, fund_date),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        // Website, domain & GMB: whose account the domain is in (client or us).
        $addColumn('clients', 'domain_owner', 'VARCHAR(10) NULL');
        // Paid ads amount agreed with the client (they pay it in parts; remaining = amount − paid).
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_accounts (
            client_id BIGINT UNSIGNED PRIMARY KEY,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            note VARCHAR(500) NOT NULL DEFAULT '',
            updated_by BIGINT UNSIGNED NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB");
        // Next payment(s): on which date how much the client will pay; "received" once it comes in.
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_dues (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            due_date DATE NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            note VARCHAR(500) NOT NULL DEFAULT '',
            status ENUM('upcoming','received') NOT NULL DEFAULT 'upcoming',
            received_at DATETIME NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            deleted_at DATETIME NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ad_dues_client (client_id, status, due_date),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        // Link of the reel / poster the ad ran for (Instagram, Facebook, Drive…).
        $addColumn('client_paid_ads', 'creative_link', 'VARCHAR(2048) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (81)');
        // 82: re-run for databases that recorded 81 before the paid ads amount, next payments, reel / poster link and domain owner were added.
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (82)');
        // 83: each paid ad keeps how much the client has paid for it (balance = amount − paid) and the date the client will pay.
        $addColumn('client_paid_ads', 'client_paid_amount', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
        $addColumn('client_paid_ads', 'pay_by_date', 'DATE NULL');
        // A "paid" ad always has its full amount paid (safe to repeat: also covers ads moved by the 80 step later).
        $pdo->exec("UPDATE client_paid_ads SET client_paid_amount=amount WHERE payment_status='paid' AND client_paid_amount<>amount");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (83)');
        // 84: monthly paid ads planned in advance (budget, number of ads, who pays, date the client will pay).
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_month_plans (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            plan_month DATE NOT NULL,
            budget DECIMAL(12,2) NOT NULL DEFAULT 0,
            ad_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            paid_by ENUM('client','company') NOT NULL DEFAULT 'client',
            pay_by_date DATE NULL,
            note VARCHAR(500) NOT NULL DEFAULT '',
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_ad_month_plan (client_id, plan_month),
            INDEX idx_ad_month_plan_month (plan_month),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (84)');
        // 85: each payment the client makes for an ad, with its date (many per ad). The client sees a payment
        // once the Managing Director clicks Send (shared_at).
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ad_id BIGINT UNSIGNED NOT NULL,
            client_id BIGINT UNSIGNED NOT NULL,
            pay_date DATE NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            note VARCHAR(500) NOT NULL DEFAULT '',
            shared_at DATETIME NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ad_payments_ad (ad_id, pay_date),
            INDEX idx_ad_payments_client (client_id, shared_at),
            FOREIGN KEY (ad_id) REFERENCES client_paid_ads(id),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        {
            // What was already paid becomes one payment (already visible to the client, so shared). Safe to repeat:
            // only ads with a paid amount and no payment rows (also old entries moved by the 80 step later).
            $pdo->exec("INSERT INTO client_ad_payments (ad_id,client_id,pay_date,amount,note,shared_at,created_by)
                SELECT id,client_id,LEAST(COALESCE(DATE(payment_done_at),ad_date),CURDATE()),client_paid_amount,'',NOW(),created_by
                FROM client_paid_ads WHERE client_paid_amount>0 AND id NOT IN (SELECT ad_id FROM client_ad_payments)");
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (85)');
        // 86: "More details" can be added many times — extra reels / posters for an ad, and details for a monthly plan.
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_details (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            owner_type ENUM('ad','plan') NOT NULL,
            owner_id BIGINT UNSIGNED NOT NULL,
            client_id BIGINT UNSIGNED NOT NULL,
            end_date DATE NULL,
            platform VARCHAR(30) NOT NULL DEFAULT 'meta',
            creative_type VARCHAR(30) NOT NULL DEFAULT 'reel',
            title VARCHAR(255) NOT NULL DEFAULT '',
            reach INT UNSIGNED NOT NULL DEFAULT 0,
            clicks INT UNSIGNED NOT NULL DEFAULT 0,
            leads INT UNSIGNED NOT NULL DEFAULT 0,
            creative_link VARCHAR(2048) NULL,
            creative_path VARCHAR(255) NULL,
            creative_name VARCHAR(200) NULL,
            creative_mime VARCHAR(120) NULL,
            creative_size BIGINT UNSIGNED NULL,
            notes TEXT NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ad_details_owner (owner_type, owner_id),
            INDEX idx_ad_details_client (client_id),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (created_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (86)');
        // 87: dated ads and installments for a monthly budget, plus explicit sharing of ad links.
        $addColumn('client_ad_month_plans', 'schedule_version', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $pdo->exec("CREATE TABLE IF NOT EXISTS client_ad_schedule (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            plan_id BIGINT UNSIGNED NOT NULL,
            scheduled_date DATE NOT NULL,
            amount DECIMAL(12,2) NULL,
            title VARCHAR(255) NOT NULL DEFAULT '',
            INDEX idx_ad_schedule_plan (plan_id, scheduled_date),
            FOREIGN KEY (plan_id) REFERENCES client_ad_month_plans(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $addColumn('client_ad_dues', 'plan_id', 'BIGINT UNSIGNED NULL');
        $addColumn('client_ad_dues', 'received_fund_id', 'BIGINT UNSIGNED NULL UNIQUE');
        $addColumn('client_paid_ads', 'schedule_id', 'BIGINT UNSIGNED NULL UNIQUE');
        $addColumn('client_paid_ads', 'shared_creative_link', 'VARCHAR(2048) NULL');
        $addColumn('client_ad_payments', 'payment_mode', "VARCHAR(20) NOT NULL DEFAULT ''");
        if (!(int) $pdo->query('SELECT COUNT(*) FROM portal_schema_versions WHERE version=87')->fetchColumn()) {
            $pdo->exec('UPDATE client_paid_ads SET shared_creative_link=creative_link WHERE creative_link IS NOT NULL');
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (87)');
        // 88: actual views and the approved contents of each sent paid ads report.
        $addColumn('client_paid_ads', 'views', 'INT UNSIGNED NULL');
        $addColumn('client_ad_details', 'views', 'INT UNSIGNED NULL');
        $addColumn('client_report_feedback', 'paid_ads_snapshot', 'LONGTEXT NULL');
        if (!(int) $pdo->query('SELECT COUNT(*) FROM portal_schema_versions WHERE version=88')->fetchColumn()) {
            require_once dirname(__DIR__) . '/includes/paid-ads-report.php';
            $sentReports = $pdo->query("SELECT id,client_id,report_month,sent_at FROM client_report_feedback WHERE report_kind='paid_ads' AND paid_ads_snapshot IS NULL")->fetchAll(PDO::FETCH_ASSOC);
            $saveSnapshot = $pdo->prepare('UPDATE client_report_feedback SET paid_ads_snapshot=? WHERE id=? AND paid_ads_snapshot IS NULL');
            foreach ($sentReports as $report) {
                $month = new DateTimeImmutable($report['report_month']);
                $saveSnapshot->execute([paid_ads_report_snapshot($pdo, (int) $report['client_id'], $month, $report['sent_at']), $report['id']]);
            }
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (88)');
        // 89: link reassigned tasks to the previous employee's assignment and save the MD's remark.
        $addColumn('work_assignments', 'reassigned_from_id', 'BIGINT UNSIGNED NULL');
        $addColumn('work_assignments', 'reassignment_remark', 'TEXT NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (89)');
        // 90: monthly attendance totals verified by the Managing Director from the WhatsApp login group.
        $pdo->exec("CREATE TABLE IF NOT EXISTS employee_whatsapp_attendance (
            attendance_month DATE NOT NULL,
            employee_id BIGINT UNSIGNED NOT NULL,
            reviewed_through DATE NOT NULL,
            present_days TINYINT UNSIGNED NOT NULL,
            absent_days TINYINT UNSIGNED NOT NULL,
            updated_by BIGINT UNSIGNED NOT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (attendance_month, employee_id),
            FOREIGN KEY (employee_id) REFERENCES employee_profiles(user_id),
            FOREIGN KEY (updated_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (90)');
        if (!(int) $pdo->query('SELECT COUNT(*) FROM portal_schema_versions WHERE version=91')->fetchColumn()) {
            $pdo->exec("ALTER TABLE employee_attendance_days MODIFY status ENUM('pending','present','leave','off') NOT NULL");
        }
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (91)');
        $addColumn('employee_attendance_days', 'marked_remark', 'VARCHAR(500) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (92)');
        $addColumn('work_assignment_attachments', 'source_requirement_path', 'VARCHAR(255) NULL');
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (93)');
        $addColumn('chat_conversations', 'message_revision', 'BIGINT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('chat_messages', 'change_revision', 'BIGINT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('chat_messages', 'edited_at', 'DATETIME NULL');
        $addColumn('chat_messages', 'reply_to_message_id', 'BIGINT UNSIGNED NULL');
        $addColumn('chat_messages', 'mentions_json', 'TEXT NULL');
        $addColumn('chat_attachments', 'is_voice', 'TINYINT(1) NOT NULL DEFAULT 0');
        if (!$pdo->query("SHOW INDEX FROM chat_messages WHERE Key_name='idx_chat_message_revision'")->fetch()) {
            $pdo->exec('ALTER TABLE chat_messages ADD INDEX idx_chat_message_revision (conversation_id,change_revision)');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_message_reactions (
            message_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            emoji VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
            PRIMARY KEY (message_id,user_id),
            FOREIGN KEY (message_id) REFERENCES chat_messages(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (94)');
        // Keep the user's history cutoff even if they leave a group and are added back.
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_history_clears (
            conversation_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            through_message_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (conversation_id,user_id),
            FOREIGN KEY (conversation_id) REFERENCES chat_conversations(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (95)');
        $addColumn('daily_work_entries', 'pdf_key', 'CHAR(48) NULL');
        $addColumn('daily_work_entries', 'pdf_name', 'VARCHAR(255) NULL');
        $addColumn('notifications', 'seo_report_id', 'BIGINT UNSIGNED NULL');

        // The SEO brief shares the blog target already maintained on the client profile.
        $addColumn('clients', 'reply_to_comments', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('clients', 'seo_enabled', 'TINYINT(1) NOT NULL DEFAULT 0');
        $addColumn('clients', 'monthly_newsletters', 'INT UNSIGNED NOT NULL DEFAULT 0');
        $addColumn('clients', 'seo_brief', 'TEXT NULL');
        $addColumn('clients', 'seo_brief_updated_at', 'DATETIME NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS seo_monthly_reports (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id BIGINT UNSIGNED NOT NULL,
            report_month DATE NOT NULL,
            submitted_by BIGINT UNSIGNED NOT NULL,
            pdf_key CHAR(48) NOT NULL,
            pdf_name VARCHAR(255) NOT NULL,
            uploaded_at DATETIME NOT NULL,
            future_plan TEXT NOT NULL,
            result_days INT UNSIGNED NULL,
            result_reason TEXT NULL,
            revision INT UNSIGNED NOT NULL DEFAULT 1,
            approved_by BIGINT UNSIGNED NULL,
            approved_at DATETIME NULL,
            sent_by BIGINT UNSIGNED NULL,
            sent_at DATETIME NULL,
            UNIQUE KEY uq_seo_client_month (client_id, report_month),
            INDEX idx_seo_sent_month (sent_at, report_month),
            FOREIGN KEY (client_id) REFERENCES clients(id),
            FOREIGN KEY (submitted_by) REFERENCES users(id),
            FOREIGN KEY (approved_by) REFERENCES users(id),
            FOREIGN KEY (sent_by) REFERENCES users(id)
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (96)');
        $addColumn('chat_attachments', 'content_sha256', 'CHAR(64) NULL');
        $addColumn('chat_attachments', 'restored_at', 'DATETIME NULL');
        $pdo->exec("CREATE TABLE IF NOT EXISTS chat_attachment_chunks (
            attachment_id BIGINT UNSIGNED NOT NULL,
            seq INT UNSIGNED NOT NULL,
            data MEDIUMBLOB NOT NULL,
            PRIMARY KEY (attachment_id,seq),
            FOREIGN KEY (attachment_id) REFERENCES chat_attachments(id) ON DELETE CASCADE
        ) ENGINE=InnoDB");
        $pdo->exec('INSERT IGNORE INTO portal_schema_versions (version) VALUES (97)');
    } finally {
        $stmt = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([$lock]);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    require_once dirname(__DIR__) . '/includes/database.php';
    $config = require dirname(__DIR__) . '/config.php';
    $pdo = portal_connect($config, false);
    portal_install($pdo, $config['db_name']);
    echo 'Database ready (schema version ' . PORTAL_SCHEMA_VERSION . "). Existing records preserved. Open the portal to sign in, or setup.php for a new installation.\n";
}
