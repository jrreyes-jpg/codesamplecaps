<?php

require_once __DIR__ . '/asset_stock.php';

function asset_opening_count_ready(mysqli $conn): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
    if (!$stmt) return false;
    $table = 'asset_opening_counts';
    $stmt->bind_param('s', $table);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_row();
}

function asset_opening_count_submit(mysqli $conn, int $id, mixed $availableInput, mixed $maintenanceInput, int $userId): void
{
    $availableRaw = trim((string)$availableInput);
    $maintenanceRaw = trim((string)$maintenanceInput);
    if (!preg_match('/^\d{1,3}$/', $availableRaw) || !preg_match('/^\d{1,3}$/', $maintenanceRaw)) {
        throw new RuntimeException('Enter whole numbers for both counts.');
    }
    $available = (int)$availableRaw;
    $maintenance = (int)$maintenanceRaw;
    if ($available + $maintenance > 100) {
        throw new RuntimeException('Total count cannot exceed 100.');
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT c.id, c.status FROM asset_opening_counts c JOIN inventory i ON i.id = c.inventory_id JOIN assets a ON a.id = i.asset_id WHERE c.id = ? AND a.deleted_at IS NULL FOR UPDATE");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row || !in_array($row['status'], ['pending_count', 'recount'], true)) {
            throw new RuntimeException('This count is no longer available. Refresh the page.');
        }
        $stmt = $conn->prepare("UPDATE asset_opening_counts SET available_quantity = ?, maintenance_quantity = ?, status = 'pending_review', counted_by = ?, counted_at = NOW() WHERE id = ?");
        $stmt->bind_param('iiii', $available, $maintenance, $userId, $id);
        if (!$stmt->execute()) throw new RuntimeException('Unable to save the count.');
        audit_log_event($conn, $userId, 'asset_opening_count_submitted', 'asset_opening_count', $id, null, ['available' => $available, 'maintenance' => $maintenance]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

function asset_opening_count_review(mysqli $conn, int $id, string $decision, int $userId): void
{
    if (!in_array($decision, ['accept', 'recount'], true)) throw new RuntimeException('Invalid review action.');
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT c.*, i.asset_id, i.quantity, i.min_stock, i.max_stock FROM asset_opening_counts c JOIN inventory i ON i.id = c.inventory_id JOIN assets a ON a.id = i.asset_id WHERE c.id = ? AND a.deleted_at IS NULL FOR UPDATE");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row || $row['status'] !== 'pending_review' || $row['available_quantity'] === null || $row['maintenance_quantity'] === null) {
            throw new RuntimeException('This count is no longer waiting for review.');
        }
        $inventoryId = (int)$row['inventory_id'];
        $available = (int)$row['available_quantity'];
        $maintenance = (int)$row['maintenance_quantity'];
        if ($decision === 'accept') {
            if ((int)$row['quantity'] !== 0 || asset_units_count_active_rows($conn, $inventoryId) !== 0) {
                throw new RuntimeException('Asset stock changed. Review it before accepting this count.');
            }
            $total = $available + $maintenance;
            asset_units_insert_new_rows($conn, $inventoryId, (int)$row['asset_id'], $total);
            if ($maintenance > 0) asset_units_mark_available_units($conn, $inventoryId, $maintenance, 'maintenance');
            $status = asset_stock_status($available, $row['min_stock'] === null ? null : (int)$row['min_stock']);
            $stmt = $conn->prepare('UPDATE inventory SET quantity = ?, status = ?, max_stock = CASE WHEN max_stock IS NOT NULL AND max_stock < ? THEN ? ELSE max_stock END, updated_at = NOW() WHERE id = ?');
            $stmt->bind_param('isiii', $available, $status, $total, $total, $inventoryId);
            if (!$stmt->execute()) throw new RuntimeException('Unable to update asset stock.');
            $assetStatus = $maintenance > 0 ? 'maintenance' : 'available';
            $assetId = (int)$row['asset_id'];
            $stmt = $conn->prepare('UPDATE assets SET asset_status = ? WHERE id = ?');
            $stmt->bind_param('si', $assetStatus, $assetId);
            if (!$stmt->execute()) throw new RuntimeException('Unable to update asset status.');
            if ($available > 0) {
                $remarks = 'Opening count approved';
                $stmt = $conn->prepare("INSERT INTO inventory_stock_movements (inventory_id, movement_type, quantity, previous_quantity, new_quantity, remarks, created_by) VALUES (?, 'stock_in', ?, 0, ?, ?, ?)");
                $stmt->bind_param('iiisi', $inventoryId, $available, $available, $remarks, $userId);
                if (!$stmt->execute()) throw new RuntimeException('Unable to save stock history.');
            }
        }
        $status = $decision === 'accept' ? 'approved' : 'recount';
        $stmt = $conn->prepare('UPDATE asset_opening_counts SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?');
        $stmt->bind_param('sii', $status, $userId, $id);
        if (!$stmt->execute()) throw new RuntimeException('Unable to save the review.');
        audit_log_event($conn, $userId, 'asset_opening_count_' . $decision, 'asset_opening_count', $id, ['status' => 'pending_review'], ['status' => $status, 'available' => $available, 'maintenance' => $maintenance]);
        $conn->commit();
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}
