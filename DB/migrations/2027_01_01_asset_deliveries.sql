-- Back up the database before applying. Existing stock is unchanged.
CREATE TABLE IF NOT EXISTS asset_deliveries (
    id INT(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
    inventory_id INT(11) NOT NULL,
    expected_quantity INT NOT NULL,
    counted_quantity INT DEFAULT NULL,
    reference_note VARCHAR(500) NOT NULL,
    status ENUM('pending_count','pending_review','recount','approved') NOT NULL DEFAULT 'pending_count',
    created_by INT(11) NOT NULL,
    counted_by INT(11) DEFAULT NULL,
    reviewed_by INT(11) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    counted_at DATETIME DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    KEY idx_asset_delivery_status (status),
    CONSTRAINT fk_asset_delivery_inventory FOREIGN KEY (inventory_id) REFERENCES inventory(id) ON DELETE RESTRICT,
    CONSTRAINT fk_asset_delivery_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_asset_delivery_counter FOREIGN KEY (counted_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_asset_delivery_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
-- Rollback only after backup and after all delivery records are no longer needed:
-- DROP TABLE asset_deliveries;
