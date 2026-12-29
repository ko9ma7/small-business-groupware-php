SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    nickname VARCHAR(100) NOT NULL,
    position VARCHAR(30) NOT NULL DEFAULT '사원',
    phone VARCHAR(30) NOT NULL DEFAULT '',
    email VARCHAR(190) NOT NULL DEFAULT '',
    birth_type VARCHAR(10) NOT NULL DEFAULT 'solar',
    birth_date DATE NULL,
    is_admin TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_users_position_name (position, nickname)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS report_tasks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    target_date DATE NOT NULL,
    company_name VARCHAR(100) NOT NULL DEFAULT '',
    task_category VARCHAR(50) NOT NULL DEFAULT '일반업무',
    plan_content TEXT NOT NULL,
    result_content LONGTEXT,
    task_type ENUM('plan', 'actual') NOT NULL DEFAULT 'actual',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_report_user_date (user_id, target_date),
    KEY idx_report_date (target_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS task_comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    task_id INT NOT NULL,
    user_id INT NOT NULL,
    content LONGTEXT NOT NULL,
    read_by VARCHAR(500) NOT NULL DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_comment_task_date (task_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS attachments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reference_type ENUM('task', 'document') NOT NULL,
    reference_id INT NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_size INT NOT NULL DEFAULT 0,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_attachment_reference (reference_type, reference_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS e_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    author_id INT NOT NULL,
    doc_type ENUM('proposal', 'draft', 'leave') NOT NULL,
    title VARCHAR(255) NOT NULL,
    content LONGTEXT NOT NULL,
    leave_start DATE NULL,
    leave_end DATE NULL,
    status ENUM('draft', 'pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_document_author_status (author_id, status),
    KEY idx_document_status_date (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS e_approvals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    document_id INT NOT NULL,
    approver_id INT NOT NULL,
    step_order INT NOT NULL,
    status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
    comment TEXT,
    assigned_at TIMESTAMP NULL DEFAULT NULL,
    processed_at TIMESTAMP NULL DEFAULT NULL,
    KEY idx_approval_document_step (document_id, step_order),
    KEY idx_approval_user_status (approver_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_templates (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    step1_id INT NULL,
    step2_id INT NULL,
    step3_id INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_relations (
    viewer_id INT NOT NULL,
    target_id INT NOT NULL,
    PRIMARY KEY (viewer_id, target_id),
    KEY idx_relation_target (target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS boards (
    id INT AUTO_INCREMENT PRIMARY KEY,
    board_type VARCHAR(30) NOT NULL DEFAULT '자료공유',
    title VARCHAR(255) NOT NULL,
    content LONGTEXT NOT NULL,
    author_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_board_type_date (board_type, created_at),
    KEY idx_board_author (author_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS schedules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    author_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_schedule_dates (start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS companies (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(100) NOT NULL,
    color CHAR(7) NOT NULL DEFAULT '#2563eb',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS departments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    parent_id INT UNSIGNED NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_department (company_id, name),
    KEY idx_department_company (company_id, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_org_assignments (
    user_id INT NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    department_id INT UNSIGNED NULL,
    is_primary TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, company_id),
    KEY idx_org_company_department (company_id, department_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS report_user_preferences (
    user_id INT PRIMARY KEY,
    input_mode ENUM('daily','weekly','monthly') NOT NULL DEFAULT 'daily',
    last_entry_mode ENUM('self','team') NOT NULL DEFAULT 'self',
    last_target_id INT NULL,
    last_company VARCHAR(100) NOT NULL DEFAULT '',
    last_category VARCHAR(50) NOT NULL DEFAULT '일반업무',
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS report_task_batches (
    task_id INT PRIMARY KEY,
    batch_key CHAR(32) NOT NULL,
    KEY idx_batch_key (batch_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS report_task_meta (
    task_id INT PRIMARY KEY,
    created_by INT NOT NULL,
    input_mode ENUM('classic','daily','weekly','monthly') NOT NULL DEFAULT 'classic',
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_meta_creator (created_by, created_at),
    KEY idx_meta_period (period_start, period_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS report_entry_presets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    preset_name VARCHAR(80) NOT NULL,
    payload LONGTEXT NOT NULL,
    deleted_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_report_preset_user (user_id, deleted_at, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS site_settings (
    setting_key VARCHAR(50) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(80) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    was_success TINYINT(1) NOT NULL DEFAULT 0,
    attempted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_username_time (username, attempted_at),
    KEY idx_login_ip_time (ip_hash, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id INT NULL,
    action VARCHAR(50) NOT NULL,
    target_type VARCHAR(50) NOT NULL,
    target_id INT NULL,
    summary VARCHAR(500) NOT NULL,
    ip_hash CHAR(64) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_created (created_at),
    KEY idx_audit_actor (actor_user_id, created_at),
    KEY idx_audit_target (target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES
    ('portal_name', 'GROUPWARE'),
    ('portal_company_label', ''),
    ('weekly_meeting_weekday', '1'),
    ('weekly_period_basis', 'previous_current'),
    ('registration_enabled', '1'),
    ('approval_timeout', '0'),
    ('bareun_api_key', ''),
    ('gemini_api_key', ''),
    ('gemini_model', 'gemini-2.5-flash');

-- Run once in the groupware database after installing users.
CREATE TABLE IF NOT EXISTS direct_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sender_id INT NOT NULL,
    recipient_id INT NOT NULL,
    request_id CHAR(32) CHARACTER SET ascii NOT NULL,
    body TEXT NOT NULL,
    sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_sender_request (sender_id, request_id),
    KEY idx_conversation (sender_id, recipient_id, id),
    KEY idx_inbox (recipient_id, read_at, sender_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS approval_forms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    company_id INT UNSIGNED NULL,
    doc_type ENUM('draft','proposal','leave') NOT NULL,
    template_id INT NULL,
    fields_json TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    KEY idx_approval_forms_active (is_active, company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS schedule_scopes (
    schedule_id INT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    KEY idx_schedule_scope_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS direct_message_files (
    message_id BIGINT UNSIGNED PRIMARY KEY,
    filename VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    payload MEDIUMBLOB NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_roles (
    user_id INT NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    access_level VARCHAR(12) NOT NULL,
    PRIMARY KEY (user_id, company_id),
    FOREIGN KEY (user_id, company_id) REFERENCES user_org_assignments (user_id, company_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_partners (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    code VARCHAR(32) NOT NULL,
    name VARCHAR(100) NOT NULL,
    contact VARCHAR(100) NOT NULL,
    phone VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL,
    biz_no VARCHAR(100) NOT NULL,
    address VARCHAR(255) NOT NULL,
    memo VARCHAR(255) NOT NULL,
    active TINYINT NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_partner_code (company_id,code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    code VARCHAR(32) NOT NULL,
    name VARCHAR(100) NOT NULL,
    spec VARCHAR(100) NOT NULL,
    unit VARCHAR(12) NOT NULL,
    cost BIGINT NOT NULL,
    price BIGINT NOT NULL,
    stock BIGINT NOT NULL DEFAULT 0,
    min_stock INT NOT NULL,
    tracked TINYINT NOT NULL,
    active TINYINT NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_item_code (company_id,code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_docs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    kind VARCHAR(12) NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'draft',
    partner_id INT UNSIGNED NOT NULL,
    partner_name VARCHAR(100) NOT NULL,
    doc_date DATE NOT NULL,
    due_date DATE NOT NULL,
    title VARCHAR(120) NOT NULL,
    memo TEXT NOT NULL,
    tax_rate TINYINT NOT NULL,
    subtotal BIGINT NOT NULL,
    tax BIGINT NOT NULL,
    total BIGINT NOT NULL,
    paid BIGINT NOT NULL DEFAULT 0,
    source_id INT UNSIGNED NULL,
    created_by INT NOT NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    posted_date DATE NULL,
    reason VARCHAR(150) NOT NULL DEFAULT '',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_conversion (company_id,source_id),
    KEY ix_docs (company_id,status,due_date),
    KEY ix_partner (company_id,partner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    doc_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    item_name VARCHAR(100) NOT NULL,
    item_code VARCHAR(32) NOT NULL,
    spec VARCHAR(100) NOT NULL,
    unit VARCHAR(12) NOT NULL,
    qty INT NOT NULL,
    price BIGINT NOT NULL,
    amount BIGINT NOT NULL,
    UNIQUE KEY uq_line (company_id,doc_id,item_id),
    KEY ix_item (company_id,item_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_moves (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    delta INT NOT NULL,
    balance BIGINT NOT NULL,
    doc_id INT UNSIGNED NULL,
    actor_id INT NOT NULL,
    reason VARCHAR(150) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY ix_moves (company_id,item_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    doc_id INT UNSIGNED NOT NULL,
    amount BIGINT NOT NULL,
    pay_date DATE NOT NULL,
    memo VARCHAR(150) NOT NULL,
    actor_id INT NOT NULL,
    cancelled TINYINT NOT NULL DEFAULT 0,
    cancel_reason VARCHAR(150) NOT NULL DEFAULT '',
    KEY ix_payments (company_id,doc_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_policy (
    company_id INT UNSIGNED PRIMARY KEY,
    allow_self TINYINT NOT NULL DEFAULT 0,
    closed_until DATE NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS erp_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    actor_id INT NOT NULL,
    actor_name VARCHAR(100) NOT NULL,
    action VARCHAR(24) NOT NULL,
    target_id INT UNSIGNED NOT NULL,
    summary VARCHAR(500) NOT NULL,
    request_key CHAR(32) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_request (company_id,request_key),
    KEY ix_history (company_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
