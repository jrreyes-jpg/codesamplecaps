<?php
// Temporary tables only; real asset records stay unchanged.
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/asset_delivery.php';
$queries = [
    "CREATE TEMPORARY TABLE assets (id INT PRIMARY KEY, asset_name VARCHAR(100), deleted_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE inventory (id INT PRIMARY KEY, asset_id INT, quantity INT, min_stock INT, status VARCHAR(30), updated_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE asset_units (id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT, inventory_id INT, unit_number INT, unit_code VARCHAR(190), qr_code_value VARCHAR(512), status VARCHAR(30))",
    "CREATE TEMPORARY TABLE inventory_stock_movements (id INT AUTO_INCREMENT PRIMARY KEY, inventory_id INT, movement_type VARCHAR(30), quantity INT, previous_quantity INT, new_quantity INT, remarks TEXT, created_by INT)",
    "CREATE TEMPORARY TABLE asset_opening_counts (id INT PRIMARY KEY, inventory_id INT, status VARCHAR(30))",
    "CREATE TEMPORARY TABLE asset_deliveries (id INT AUTO_INCREMENT PRIMARY KEY, inventory_id INT, expected_quantity INT, counted_quantity INT NULL, reference_note VARCHAR(500), status VARCHAR(30) DEFAULT 'pending_count', created_by INT, counted_by INT NULL, reviewed_by INT NULL, counted_at DATETIME NULL, reviewed_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, action VARCHAR(100), entity_type VARCHAR(50), entity_id INT NULL, old_values TEXT NULL, new_values TEXT NULL, ip_address VARCHAR(255) NULL)",
    "INSERT INTO assets VALUES (1, 'Drill', NULL)",
    "INSERT INTO inventory VALUES (1, 1, 0, 1, 'out-of-stock', NULL)",
];
foreach ($queries as $query) $conn->query($query);
function delivery_test(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
asset_delivery_create($conn, 1, 5, 'Receipt 1', 1);
asset_delivery_count($conn, 1, 4, 2);
delivery_test((int)$conn->query('SELECT quantity FROM inventory WHERE id = 1')->fetch_row()[0] === 0, 'Stock changed before review.');
asset_delivery_review($conn, 1, 'recount', 1);
asset_delivery_count($conn, 1, 5, 2);
asset_delivery_review($conn, 1, 'accept', 1);
delivery_test((int)$conn->query('SELECT quantity FROM inventory WHERE id = 1')->fetch_row()[0] === 5, 'Approved stock is wrong.');
delivery_test((int)$conn->query('SELECT COUNT(*) FROM asset_units')->fetch_row()[0] === 5, 'Units were not created.');
asset_delivery_create($conn, 1, 2, 'Receipt 2', 1);
asset_delivery_count($conn, 2, 2, 2);
asset_delivery_review($conn, 2, 'accept', 1);
delivery_test((int)$conn->query('SELECT quantity FROM inventory WHERE id = 1')->fetch_row()[0] === 7, 'Second delivery did not add to existing stock.');
delivery_test((int)$conn->query('SELECT COUNT(*) FROM inventory_stock_movements')->fetch_row()[0] === 2, 'Stock history is incomplete.');
try {
    asset_delivery_create($conn, 1, 101, 'Too many', 1);
    throw new RuntimeException('Invalid quantity succeeded.');
} catch (RuntimeException $exception) {
    delivery_test($exception->getMessage() !== 'Invalid quantity succeeded.', $exception->getMessage());
}
asset_delivery_create($conn, 1, 1, 'Receipt 3', 1);
asset_delivery_count($conn, 3, 0, 2);
asset_delivery_review($conn, 3, 'accept', 1);
delivery_test((int)$conn->query('SELECT quantity FROM inventory WHERE id = 1')->fetch_row()[0] === 7, 'Zero count changed stock.');
try {
    asset_delivery_review($conn, 1, 'accept', 1);
    throw new RuntimeException('Duplicate approval succeeded.');
} catch (RuntimeException $exception) {
    delivery_test($exception->getMessage() !== 'Duplicate approval succeeded.', $exception->getMessage());
}
echo "Asset delivery tests passed.\n";
