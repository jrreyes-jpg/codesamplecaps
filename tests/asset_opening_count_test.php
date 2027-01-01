<?php
// Temporary tables lang ang gagamitin; walang babaguhin sa tunay na records.
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/asset_opening_count.php';

$queries = [
    "CREATE TEMPORARY TABLE assets (id INT PRIMARY KEY, asset_status VARCHAR(30), deleted_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE inventory (id INT PRIMARY KEY, asset_id INT, quantity INT NOT NULL DEFAULT 0, min_stock INT NULL, max_stock INT NULL, status VARCHAR(30), updated_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE asset_units (id INT AUTO_INCREMENT PRIMARY KEY, asset_id INT, inventory_id INT, unit_number INT, unit_code VARCHAR(190), qr_code_value VARCHAR(512), status VARCHAR(30))",
    "CREATE TEMPORARY TABLE inventory_stock_movements (id INT AUTO_INCREMENT PRIMARY KEY, inventory_id INT, movement_type VARCHAR(30), quantity INT, previous_quantity INT, new_quantity INT, remarks TEXT, created_by INT)",
    "CREATE TEMPORARY TABLE asset_opening_counts (id INT PRIMARY KEY, inventory_id INT, expected_quantity INT, available_quantity INT NULL, maintenance_quantity INT NULL, status VARCHAR(30), counted_by INT NULL, counted_at DATETIME NULL, reviewed_by INT NULL, reviewed_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE project_inventory_deployments (id INT PRIMARY KEY, inventory_id INT, quantity INT, deployed_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE project_inventory_return_logs (deployment_id INT, quantity INT)",
    "CREATE TEMPORARY TABLE project_inventory_deployment_units (deployment_id INT, asset_unit_id INT, returned_at DATETIME NULL)",
    "CREATE TEMPORARY TABLE audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, action VARCHAR(100), entity_type VARCHAR(50), entity_id INT NULL, old_values TEXT NULL, new_values TEXT NULL, ip_address VARCHAR(255) NULL)",
    "INSERT INTO assets VALUES (1, 'available', NULL)",
    "INSERT INTO inventory VALUES (1, 1, 0, 1, 3, 'out-of-stock', NULL)",
    "INSERT INTO asset_opening_counts VALUES (1, 1, 3, NULL, NULL, 'pending_count', NULL, NULL, NULL, NULL)",
];
foreach ($queries as $query) $conn->query($query);

function check_opening_test(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

try {
    asset_opening_count_submit($conn, 1, '-1', '0', 1);
    throw new RuntimeException('Invalid count was accepted.');
} catch (RuntimeException $exception) {
    check_opening_test($exception->getMessage() !== 'Invalid count was accepted.', $exception->getMessage());
}
asset_opening_count_submit($conn, 1, '3', '1', 1);
$row = $conn->query('SELECT quantity FROM inventory WHERE id = 1')->fetch_assoc();
check_opening_test((int)$row['quantity'] === 0, 'Stock changed before Admin approval.');
asset_opening_count_review($conn, 1, 'recount', 1);
$row = $conn->query('SELECT status FROM asset_opening_counts WHERE id = 1')->fetch_assoc();
check_opening_test($row['status'] === 'recount', 'Recount was not requested.');
asset_opening_count_submit($conn, 1, '3', '1', 1);
asset_opening_count_review($conn, 1, 'accept', 1);
$row = $conn->query('SELECT quantity, max_stock FROM inventory WHERE id = 1')->fetch_assoc();
check_opening_test((int)$row['quantity'] === 3 && (int)$row['max_stock'] === 4, 'Available count or max stock is wrong.');
$counts = asset_units_fetch_status_counts($conn, 1);
check_opening_test($counts['available'] === 3 && $counts['maintenance'] === 1, 'Asset unit statuses are wrong.');
asset_units_sync_for_inventory($conn, 1, null, false);
$counts = asset_units_fetch_status_counts($conn, 1);
check_opening_test($counts['available'] === 3 && $counts['maintenance'] === 1, 'Sync changed available or maintenance units.');
$row = $conn->query('SELECT COUNT(*) AS total FROM asset_units WHERE qr_code_value NOT LIKE \'pending:%\'')->fetch_assoc();
check_opening_test((int)$row['total'] === 4, 'Unit QR values were not created.');
$conn->query("UPDATE asset_units SET status = 'lost' WHERE id = (SELECT id FROM (SELECT id FROM asset_units WHERE status = 'available' LIMIT 1) AS picked)");
$conn->query('UPDATE inventory SET quantity = 2 WHERE id = 1');
asset_units_sync_for_inventory($conn, 1, null, false);
$counts = asset_units_fetch_status_counts($conn, 1);
check_opening_test($counts['available'] === 2 && $counts['maintenance'] === 1 && $counts['lost'] === 1, 'Sync changed maintenance or lost units.');
try {
    asset_opening_count_review($conn, 1, 'accept', 1);
    throw new RuntimeException('Duplicate review was accepted.');
} catch (RuntimeException $exception) {
    check_opening_test($exception->getMessage() !== 'Duplicate review was accepted.', $exception->getMessage());
}
echo "Asset opening count tests passed.\n";
