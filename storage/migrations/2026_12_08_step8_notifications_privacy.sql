-- RentNReturn Step 8 — notifications outbox and preferences, email change, account closure.
-- Back up the database and run on staging before production. Safe to re-run: php bin/migrate.php

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'notify_sms') = 0,
    'ALTER TABLE users ADD COLUMN notify_sms TINYINT(1) NOT NULL DEFAULT 0 AFTER contact_preference, ADD COLUMN marketing_opt_in_at DATETIME NULL AFTER notify_sms, ADD COLUMN pending_email VARCHAR(255) NULL AFTER email, ADD COLUMN closed_at DATETIME NULL AFTER suspension_reason',
    'DO 0'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Outbox: written in the same transaction as the change it reports, delivered just after the request (and retried
-- by bin/cleanup.php), so a notification is never lost and never sent for a change that was rolled back.
CREATE TABLE IF NOT EXISTS notifications (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    channel VARCHAR(8) NOT NULL DEFAULT 'email',
    type VARCHAR(48) NOT NULL,
    rental_request_id INT UNSIGNED NULL,
    data TEXT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    claim_token CHAR(16) NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_error VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    sent_at DATETIME NULL,
    INDEX idx_notifications_status (status, id),
    INDEX idx_notifications_user (user_id, id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('2026_12_08_step8_notifications_privacy');
