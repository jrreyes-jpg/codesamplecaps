<?php
require_once __DIR__ . '/asset_stock.php';
require_once __DIR__ . '/asset_opening_count.php';

function asset_delivery_ready(mysqli $conn): bool
{
    $result = $conn->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'asset_deliveries' LIMIT 1");
    return $result instanceof mysqli_result && (bool)$result->fetch_row();
}

function asset_delivery_quantity(mixed $value, bool $allowZero = false): int
{
    $raw = trim((string)$value);
    if (!preg_match('/^\d{1,3}$/', $raw) || (int)$raw > 100 || (!$allowZero && (int)$raw < 1)) {
        throw new RuntimeException($allowZero ? 'Enter a count from 0 to 100.' : 'Enter a quantity from 1 to 100.');
    }
    return (int)$raw;
}

function asset_delivery_create(mysqli $conn, int $inventoryId, mixed $input, string $reference, int $userId): void
{
    $quantity = asset_delivery_quantity($input);
    $reference = trim($reference);
    if ($reference === '' || strlen($reference) > 500) throw new RuntimeException('Enter a reference or note (up to 500 characters).');
    $stmt = $conn->prepare('SELECT i.id FROM inventory i JOIN assets a ON a.id = i.asset_id WHERE i.id = ? AND a.deleted_at IS NULL');
    $stmt->bind_param('i', $inventoryId);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) throw new RuntimeException('Asset not found.');
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('INSERT INTO asset_deliveries (inventory_id, expected_quantity, reference_note, created_by) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('iisi', $inventoryId, $quantity, $reference, $userId);
        if (!$stmt->execute()) throw new RuntimeException('Unable to save the delivery.');
        audit_log_event($conn, $userId, 'asset_delivery_created', 'asset_delivery', (int)$stmt->insert_id, null, ['inventory_id' => $inventoryId, 'expected_quantity' => $quantity]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

function asset_delivery_count(mysqli $conn, int $id, mixed $input, int $userId): void
{
    $quantity = asset_delivery_quantity($input, true);
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("UPDATE asset_deliveries SET counted_quantity = ?, counted_by = ?, counted_at = NOW(), status = 'pending_review' WHERE id = ? AND status IN ('pending_count', 'recount')");
        $stmt->bind_param('iii', $quantity, $userId, $id);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) throw new RuntimeException('This delivery is no longer waiting for a count.');
        audit_log_event($conn, $userId, 'asset_delivery_counted', 'asset_delivery', $id, null, ['counted_quantity' => $quantity]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

function asset_delivery_review(mysqli $conn, int $id, string $decision, int $userId): void
{
    if (!in_array($decision, ['accept', 'recount'], true)) throw new RuntimeException('Invalid action.');
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare('SELECT d.*, i.asset_id, i.quantity, i.min_stock, a.asset_name FROM asset_deliveries d JOIN inventory i ON i.id = d.inventory_id JOIN assets a ON a.id = i.asset_id WHERE d.id = ? AND a.deleted_at IS NULL FOR UPDATE');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row || $row['status'] !== 'pending_review' || $row['counted_quantity'] === null) throw new RuntimeException('This delivery is no longer waiting for review.');
        if ($decision === 'accept') {
            $inventoryId = (int)$row['inventory_id'];
            if (asset_opening_count_ready($conn)) {
                $pending = $conn->prepare("SELECT id FROM asset_opening_counts WHERE inventory_id = ? AND status <> 'approved' LIMIT 1");
                $pending->bind_param('i', $inventoryId);
                $pending->execute();
                if ($pending->get_result()->fetch_assoc()) throw new RuntimeException('Complete the opening count before accepting a delivery.');
            }
            $before = (int)$row['quantity'];
            $added = (int)$row['counted_quantity'];
            if ($before > 0 && asset_units_count_active_rows($conn, $inventoryId) === 0) throw new RuntimeException('This asset needs unit rebuilding before stock can be added.');
            $after = $before + $added;
            if ($added > 0) {
                asset_units_insert_new_rows($conn, $inventoryId, (int)$row['asset_id'], $added);
                $status = asset_stock_status($after, $row['min_stock'] === null ? null : (int)$row['min_stock']);
                $stmt = $conn->prepare('UPDATE inventory SET quantity = ?, status = ?, updated_at = NOW() WHERE id = ?');
                $stmt->bind_param('isi', $after, $status, $inventoryId);
                if (!$stmt->execute()) throw new RuntimeException('Unable to update stock.');
                $remarks = 'Delivery #' . $id . ': ' . $row['reference_note'];
                $stmt = $conn->prepare("INSERT INTO inventory_stock_movements (inventory_id, movement_type, quantity, previous_quantity, new_quantity, remarks, created_by) VALUES (?, 'stock_in', ?, ?, ?, ?, ?)");
                $stmt->bind_param('iiiisi', $inventoryId, $added, $before, $after, $remarks, $userId);
                if (!$stmt->execute()) throw new RuntimeException('Unable to save stock history.');
            }
        }
        $status = $decision === 'accept' ? 'approved' : 'recount';
        $stmt = $conn->prepare('UPDATE asset_deliveries SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?');
        $stmt->bind_param('sii', $status, $userId, $id);
        if (!$stmt->execute()) throw new RuntimeException('Unable to save review.');
        audit_log_event($conn, $userId, 'asset_delivery_' . $decision, 'asset_delivery', $id, null, ['counted_quantity' => (int)$row['counted_quantity'], 'status' => $status]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}
