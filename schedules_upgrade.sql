CREATE TABLE IF NOT EXISTS schedule_scopes (
    schedule_id INT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    KEY idx_schedule_scope_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
