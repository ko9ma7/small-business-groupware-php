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
