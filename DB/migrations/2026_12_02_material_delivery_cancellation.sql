-- Run after a database backup.
-- Soft cancel lang para may history pa rin ang delivery.

ALTER TABLE material_delivery_verifications
    MODIFY COLUMN status ENUM('for_verification', 'verified', 'discrepancy', 'cancelled')
        NOT NULL DEFAULT 'for_verification',
    ADD COLUMN IF NOT EXISTS cancelled_by INT(11) NULL AFTER verified_by,
    ADD COLUMN IF NOT EXISTS cancelled_at TIMESTAMP NULL DEFAULT NULL AFTER verified_at,
    ADD KEY idx_material_delivery_cancelled_by (cancelled_by),
    ADD CONSTRAINT fk_material_delivery_cancelled_by
        FOREIGN KEY (cancelled_by) REFERENCES users (id) ON DELETE RESTRICT;

-- Rollback only when no row uses status = 'cancelled'.
-- ALTER TABLE material_delivery_verifications DROP FOREIGN KEY fk_material_delivery_cancelled_by;
-- ALTER TABLE material_delivery_verifications DROP KEY idx_material_delivery_cancelled_by;
-- ALTER TABLE material_delivery_verifications DROP COLUMN cancelled_at, DROP COLUMN cancelled_by;
-- ALTER TABLE material_delivery_verifications MODIFY COLUMN status ENUM('for_verification', 'verified', 'discrepancy') NOT NULL DEFAULT 'for_verification';
