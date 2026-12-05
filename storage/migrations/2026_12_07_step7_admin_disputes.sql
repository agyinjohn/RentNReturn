-- RentNReturn Step 7 — admin role, account suspension, disputes with evidence, chargeback records, audit log.
-- Back up the database and run on staging before production. Safe to re-run: php bin/migrate.php

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'role') = 0,
    'ALTER TABLE users ADD COLUMN role VARCHAR(16) NOT NULL DEFAULT ''user'' AFTER contact_preference, ADD COLUMN suspended_at DATETIME NULL AFTER role, ADD COLUMN suspension_reason VARCHAR(255) NULL AFTER suspended_at',
    'DO 0'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Disputes between renter and owner (source 'user'), and card chargebacks reported by Stripe (source 'chargeback').
CREATE TABLE IF NOT EXISTS disputes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    source VARCHAR(16) NOT NULL DEFAULT 'user',
    opened_by_user_id INT UNSIGNED NULL,
    opened_by_role VARCHAR(16) NOT NULL,
    reason VARCHAR(32) NOT NULL,
    description TEXT NOT NULL,
    requested_amount_pence INT UNSIGNED NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'open',
    booking_status_before VARCHAR(32) NULL,
    provider_dispute_id VARCHAR(255) NULL,
    decision VARCHAR(24) NULL,
    resolved_amount_pence INT UNSIGNED NULL,
    decision_note TEXT NULL,
    resolved_by_user_id INT UNSIGNED NULL,
    resolved_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_disputes_provider (provider_dispute_id),
    INDEX idx_disputes_booking (booking_id),
    INDEX idx_disputes_status (status, created_at),
    FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE RESTRICT,
    FOREIGN KEY (opened_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY (resolved_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dispute_messages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dispute_id INT UNSIGNED NOT NULL,
    author_user_id INT UNSIGNED NULL,
    author_role VARCHAR(16) NOT NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_dispute_messages (dispute_id, id),
    FOREIGN KEY (dispute_id) REFERENCES disputes(id) ON DELETE CASCADE,
    FOREIGN KEY (author_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Evidence photos are stored outside the web root (storage/uploads/evidence) and served only to the parties and admins.
CREATE TABLE IF NOT EXISTS dispute_evidence (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    dispute_id INT UNSIGNED NOT NULL,
    uploaded_by_user_id INT UNSIGNED NULL,
    uploader_role VARCHAR(16) NOT NULL,
    file_path VARCHAR(512) NOT NULL,
    mime_type VARCHAR(32) NOT NULL,
    note VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_dispute_evidence (dispute_id),
    FOREIGN KEY (dispute_id) REFERENCES disputes(id) ON DELETE CASCADE,
    FOREIGN KEY (uploaded_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Every sensitive admin/operator action: who, what, why, and the state before and after. Append-only.
CREATE TABLE IF NOT EXISTS audit_log (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_user_id INT UNSIGNED NULL,
    actor_label VARCHAR(128) NOT NULL,
    action VARCHAR(64) NOT NULL,
    entity_type VARCHAR(32) NOT NULL,
    entity_id INT UNSIGNED NULL,
    reason VARCHAR(500) NULL,
    before_state TEXT NULL,
    after_state TEXT NULL,
    ip VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_entity (entity_type, entity_id, id),
    INDEX idx_audit_actor (actor_user_id, id)
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (version) VALUES ('2026_12_07_step7_admin_disputes');
