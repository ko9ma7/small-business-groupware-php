<?php
// Executed only on initial entry by a portal administrator. Keep erp_events last.
function erp_install(mysqli $db): void
{
    $sql = <<<'SQL'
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
SQL;
    foreach (explode(';', $sql) as $ddl) {
        if (trim($ddl) !== '') $db->query($ddl);
    }
}
