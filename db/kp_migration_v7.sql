-- ============================================================
-- GabayBatas — Migration v7: filing fee payment (GCash, checked by staff)
-- ADDITIVE ONLY; safe to re-run. The site also creates these tables on first use
-- (config/payments.php).
-- ============================================================

-- Admin settings: filing_fee_amount, gcash_account_name, gcash_number, gcash_qr_file.
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key   VARCHAR(80) NOT NULL PRIMARY KEY,
    setting_value TEXT NULL,
    updated_by    INT NULL,
    updated_at    DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One row per payment attempt: submitted -> verified | rejected.
CREATE TABLE IF NOT EXISTS kp_payments (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    case_id           INT NOT NULL,
    user_id           INT NULL,
    amount            DECIMAL(10,2) NOT NULL,
    method            VARCHAR(20) NOT NULL DEFAULT 'gcash',
    reference_number  VARCHAR(64) NULL,
    screenshot_file   VARCHAR(255) NULL,
    screenshot_mime   VARCHAR(80) NULL,
    status            VARCHAR(20) NOT NULL DEFAULT 'submitted',
    reject_reason     TEXT NULL,
    or_number         VARCHAR(50) NULL,
    submitted_at      DATETIME NOT NULL,
    reviewed_by       INT NULL,
    reviewed_at       DATETIME NULL,
    KEY idx_case (case_id),
    KEY idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
