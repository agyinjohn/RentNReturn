-- RentNReturn Step 5 — record how each payment was made (card, Apple Pay, Google Pay).
-- Brand and last 4 digits only: never the full card number (that stays at Stripe). Safe to re-run.

SET @sql = IF(
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'payment_method') = 0,
    'ALTER TABLE payments ADD COLUMN payment_method VARCHAR(32) NULL AFTER charge_id, ADD COLUMN card_brand VARCHAR(20) NULL AFTER payment_method, ADD COLUMN card_last4 CHAR(4) NULL AFTER card_brand',
    'DO 0'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO schema_migrations (version) VALUES ('2026_12_05_step5_wallets');
