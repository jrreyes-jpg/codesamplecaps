-- Back up the database before applying this migration.
-- Existing assets are not changed by this migration.
CREATE TABLE IF NOT EXISTS asset_opening_counts (
    id INT(11) NOT NULL AUTO_INCREMENT,
    inventory_id INT(11) NOT NULL,
    expected_quantity INT(11) NOT NULL,
    available_quantity INT(11) DEFAULT NULL,
    maintenance_quantity INT(11) DEFAULT NULL,
    status ENUM('pending_count','pending_review','recount','approved') NOT NULL DEFAULT 'pending_count',
    counted_by INT(11) DEFAULT NULL,
    counted_at DATETIME DEFAULT NULL,
    reviewed_by INT(11) DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_asset_opening_inventory (inventory_id),
    KEY idx_asset_opening_status (status),
    CONSTRAINT fk_asset_opening_inventory FOREIGN KEY (inventory_id) REFERENCES inventory (id) ON DELETE RESTRICT,
    CONSTRAINT fk_asset_opening_counter FOREIGN KEY (counted_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_asset_opening_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Rollback only after backing up and verifying that no opening count is needed:
-- DROP TABLE asset_opening_counts;
