<?php

require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/user_notifications.php';

if (!function_exists('material_stock_non_stock_label')) {
    function material_stock_non_stock_label(): string
    {
        return 'Non-stock';
    }
}

if (!function_exists('material_stock_whole_count_units')) {
    function material_stock_whole_count_units(): array
    {
        return ['pcs', 'roll', 'box', 'pack', 'set', 'bundle', 'sheet', 'pair', 'tube'];
    }
}

if (!function_exists('material_stock_decimal_scale')) {
    function material_stock_decimal_scale(): int
    {
        return 2;
    }
}

if (!function_exists('material_stock_decimal_max')) {
    function material_stock_decimal_max(): string
    {
        return '9999999999.99';
    }
}

if (!function_exists('material_stock_unit_requires_whole_number')) {
    function material_stock_unit_requires_whole_number(string $unit): bool
    {
        return in_array(strtolower(trim($unit)), material_stock_whole_count_units(), true);
    }
}

if (!function_exists('material_stock_threshold_max_for_unit')) {
    function material_stock_threshold_max_for_unit(string $unit): string
    {
        if (material_stock_unit_requires_whole_number($unit)) {
            return strstr(material_stock_decimal_max(), '.', true) ?: material_stock_decimal_max();
        }

        return material_stock_decimal_max();
    }
}

if (!function_exists('material_stock_threshold_error')) {
    function material_stock_threshold_error(mixed $input, string $unit): ?string
    {
        if (!is_string($input) && !is_numeric($input)) {
            return 'Enter a valid number.';
        }

        $raw = trim((string)$input);
        if ($raw === '') {
            return 'Enter zero or a positive number.';
        }
        if (preg_match('/^-/', $raw) === 1) {
            return 'Enter zero or a positive number.';
        }
        if (preg_match('/^\d+(?:\.\d+)?$/', $raw) !== 1) {
            return 'Enter a valid number.';
        }

        [$integerPart, $fractionPart] = array_pad(explode('.', $raw, 2), 2, '');
        $scale = material_stock_decimal_scale();
        if (strlen($fractionPart) > $scale) {
            return 'For ' . $unit . ', use no more than ' . $scale . ' decimal places.';
        }
        if (material_stock_unit_requires_whole_number($unit)
            && $fractionPart !== ''
            && trim($fractionPart, '0') !== '') {
            return 'For ' . $unit . ', enter a whole number such as 0, 1, or 2.';
        }

        $normalizedInteger = ltrim($integerPart, '0');
        $normalizedInteger = $normalizedInteger === '' ? '0' : $normalizedInteger;
        $unitMaximum = material_stock_threshold_max_for_unit($unit);
        $maxInteger = strstr($unitMaximum, '.', true) ?: $unitMaximum;
        if (strlen($normalizedInteger) > strlen($maxInteger)
            || (strlen($normalizedInteger) === strlen($maxInteger) && strcmp($normalizedInteger, $maxInteger) > 0)) {
            $formattedMaximum = number_format(
                (float)$unitMaximum,
                material_stock_unit_requires_whole_number($unit) ? 0 : $scale
            );
            return 'Maximum allowed value is ' . $formattedMaximum . ' ' . $unit . '.';
        }

        return null;
    }
}

if (!function_exists('material_stock_issue_once_token')) {
    function material_stock_issue_once_token(string $scope): string
    {
        $scope = preg_replace('/[^a-z0-9_-]/i', '', $scope) ?: 'transaction';
        $_SESSION['material_stock_once_tokens'][$scope] ??= [];
        $now = time();
        foreach ($_SESSION['material_stock_once_tokens'][$scope] as $token => $createdAt) {
            if (($now - (int)$createdAt) > 1800) {
                unset($_SESSION['material_stock_once_tokens'][$scope][$token]);
            }
        }
        $token = bin2hex(random_bytes(24));
        $_SESSION['material_stock_once_tokens'][$scope][$token] = $now;
        return $token;
    }
}

if (!function_exists('material_stock_consume_once_token')) {
    function material_stock_consume_once_token(string $scope, mixed $token): bool
    {
        $scope = preg_replace('/[^a-z0-9_-]/i', '', $scope) ?: 'transaction';
        $token = is_string($token) ? $token : '';
        if ($token === '' || empty($_SESSION['material_stock_once_tokens'][$scope][$token])) {
            return false;
        }
        unset($_SESSION['material_stock_once_tokens'][$scope][$token]);
        return true;
    }
}

// Materials lang ito. Hiwalay ang reusable Asset at QR flow.

if (!function_exists('material_stock_is_ready')) {
    function material_stock_is_ready(mysqli $conn): bool
    {
        static $ready = null;

        if ($ready !== null) {
            return $ready;
        }

        $result = $conn->query("SHOW TABLES LIKE 'materials'");
        $ready = $result instanceof mysqli_result && $result->num_rows === 1;

        return $ready;
    }
}

if (!function_exists('material_stock_available_quantity')) {
    function material_stock_available_quantity(array $material): float
    {
        return max(0.0, (float)($material['physical_quantity'] ?? 0) - (float)($material['reserved_quantity'] ?? 0));
    }
}

if (!function_exists('material_stock_log_movement')) {
    function material_stock_log_movement(
        mysqli $conn,
        int $materialId,
        string $movementType,
        float $quantity,
        float $physicalBefore,
        float $physicalAfter,
        ?string $remarks,
        int $userId,
        ?int $reservationId = null
    ): void {
        $allowedTypes = ['stock_in', 'reserved', 'discrepancy', 'project_issue', 'manual_stock_out', 'adjustment_in', 'adjustment_out'];
        if (!in_array($movementType, $allowedTypes, true)) {
            throw new RuntimeException('Invalid stock history type.');
        }

        $stmt = $conn->prepare(
            'INSERT INTO material_stock_movements
                (material_id, reservation_id, movement_type, quantity, physical_before, physical_after, remarks, created_by)
             VALUES (?, ?, ?, ?, ?, ?, NULLIF(?, \'\'), ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare stock history.');
        }

        $cleanRemarks = substr(trim((string)$remarks), 0, 1000);
        $stmt->bind_param('iisdddsi', $materialId, $reservationId, $movementType, $quantity, $physicalBefore, $physicalAfter, $cleanRemarks, $userId);
        if (!$stmt->execute()) {
            throw new RuntimeException('Unable to save stock history.');
        }
    }
}

if (!function_exists('material_stock_history_filter_types')) {
    function material_stock_history_filter_types(): array
    {
        return ['stock_in', 'discrepancy', 'reserved'];
    }
}

if (!function_exists('material_stock_history_type_label')) {
    function material_stock_history_type_label(string $type): string
    {
        return match ($type) {
            'stock_in' => 'Stock-In',
            'reserved' => 'Reserved',
            'discrepancy' => 'Discrepancy',
            default => ucwords(str_replace('_', ' ', $type)),
        };
    }
}

if (!function_exists('material_stock_fetch_history')) {
    function material_stock_fetch_history(mysqli $conn, int $materialId = 0, string $type = '', int $limit = 200): array
    {
        $where = [];
        $params = [];
        $types = '';
        if ($materialId > 0) {
            $where[] = 'sm.material_id = ?';
            $params[] = $materialId;
            $types .= 'i';
        }
        if (in_array($type, material_stock_history_filter_types(), true)) {
            $where[] = 'sm.movement_type = ?';
            $params[] = $type;
            $types .= 's';
        }

        $sql = "SELECT sm.*, m.material_name, m.unit, u.full_name
                FROM material_stock_movements sm
                INNER JOIN materials m ON m.id = sm.material_id
                LEFT JOIN users u ON u.id = sm.created_by";
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $safeLimit = max(1, min($limit, 500));
        $sql .= ' ORDER BY sm.created_at DESC, sm.id DESC LIMIT ' . $safeLimit;

        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('Unable to load material history.');
        }
        if ($params !== []) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}

if (!function_exists('material_stock_alert_status')) {
    function material_stock_alert_status(array $material): string
    {
        $availableQuantity = material_stock_available_quantity($material);
        if ($availableQuantity <= 0) {
            return 'out-of-stock';
        }

        $reorderLevel = $material['reorder_level'] ?? null;
        if ($reorderLevel !== null && $reorderLevel !== '' && $availableQuantity <= (float)$reorderLevel) {
            return 'low-stock';
        }

        return 'available';
    }
}

if (!function_exists('material_stock_next_status')) {
    function material_stock_next_status(float $requiredQuantity, float $reservedQuantity, float $issuedQuantity, bool $cancelled = false): string
    {
        if ($cancelled) {
            return 'cancelled';
        }

        return $issuedQuantity >= $requiredQuantity && $reservedQuantity <= 0 ? 'fulfilled' : 'active';
    }
}

if (!function_exists('material_stock_fetch_active_materials')) {
    function material_stock_fetch_active_materials(mysqli $conn): array
    {
        return material_stock_fetch_materials($conn, 'active');
    }
}

if (!function_exists('material_stock_fetch_materials')) {
    function material_stock_fetch_materials(mysqli $conn, string $filter = 'active'): array
    {
        if (!material_stock_is_ready($conn)) {
            return [];
        }

        $where = match ($filter) {
            'inactive' => "WHERE status = 'inactive'",
            'all' => '',
            default => "WHERE status = 'active'",
        };
        $result = $conn->query(
            "SELECT id, material_code, material_name, description, category, specific_category, unit, physical_quantity, reserved_quantity, reorder_level, maximum_stock_level, stock_entry_type, opening_stock_expected, opening_stock_status, status,
                    GREATEST(physical_quantity - reserved_quantity, 0) AS available_quantity
             FROM materials
             {$where}
             ORDER BY material_name ASC, id ASC"
        );

        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('material_stock_fetch_archive_block_reasons')) {
    function material_stock_fetch_archive_block_reasons(mysqli $conn, array $materials): array
    {
        $materialIds = array_values(array_filter(array_map(
            static fn(array $material): int => (int)($material['id'] ?? 0),
            $materials
        )));
        if ($materialIds === []) {
            return [];
        }

        $idList = implode(',', $materialIds);
        $activeReservations = [];
        $reservationResult = $conn->query(
            "SELECT DISTINCT material_id FROM project_material_reservations
             WHERE status = 'active' AND material_id IN ({$idList})"
        );
        if ($reservationResult instanceof mysqli_result) {
            foreach ($reservationResult->fetch_all(MYSQLI_ASSOC) as $row) {
                $activeReservations[(int)$row['material_id']] = true;
            }
        }

        $pendingDeliveries = [];
        $deliveryTable = $conn->query("SHOW TABLES LIKE 'material_delivery_verifications'");
        if ($deliveryTable instanceof mysqli_result && $deliveryTable->num_rows === 1) {
            $deliveryResult = $conn->query(
                "SELECT DISTINCT material_id FROM material_delivery_verifications
                 WHERE status = 'for_verification' AND material_id IN ({$idList})"
            );
            if ($deliveryResult instanceof mysqli_result) {
                foreach ($deliveryResult->fetch_all(MYSQLI_ASSOC) as $row) {
                    $pendingDeliveries[(int)$row['material_id']] = true;
                }
            }
        }

        $reasons = [];
        foreach ($materials as $material) {
            $materialId = (int)$material['id'];
            $quantity = (float)($material['physical_quantity'] ?? 0);
            $reserved = (float)($material['reserved_quantity'] ?? 0);
            $unit = trim((string)($material['unit'] ?? ''));

            if ($quantity > 0) {
                $displayQuantity = rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
                $reasons[$materialId] = 'Cannot archive: ' . $displayQuantity . ' ' . $unit . ' in stock.';
            } elseif ($reserved > 0) {
                $reasons[$materialId] = 'Cannot archive: stock is reserved.';
            } elseif (isset($activeReservations[$materialId])) {
                $reasons[$materialId] = 'Cannot archive: used by an active project.';
            } elseif (isset($pendingDeliveries[$materialId])) {
                $reasons[$materialId] = 'Cannot archive: Clerk count is pending.';
            }
        }

        return $reasons;
    }
}

if (!function_exists('material_stock_fetch_project_issued_totals')) {
    function material_stock_fetch_project_issued_totals(mysqli $conn): array
    {
        if (!material_stock_is_ready($conn)) {
            return [];
        }

        // Lahat ng project issue mula sa stock movement history.
        $result = $conn->query(
            "SELECT material_id, SUM(quantity) AS issued_quantity
             FROM material_stock_movements
             WHERE movement_type = 'project_issue'
             GROUP BY material_id"
        );
        $issuedTotals = [];
        if ($result) {
            foreach ($result->fetch_all(MYSQLI_ASSOC) as $row) {
                $issuedTotals[(int)$row['material_id']] = (float)$row['issued_quantity'];
            }
        }

        return $issuedTotals;
    }
}

if (!function_exists('material_stock_archive_material')) {
    function material_stock_archive_material(mysqli $conn, int $materialId): void
    {
        if ($materialId <= 0) {
            throw new RuntimeException('Material not found.');
        }

        $conn->begin_transaction();
        try {
            $materialStmt = $conn->prepare(
                "SELECT id, status, unit, physical_quantity, reserved_quantity
                 FROM materials
                 WHERE id = ?
                 FOR UPDATE"
            );
            if (!$materialStmt) {
                throw new RuntimeException('Unable to check material.');
            }
            $materialStmt->bind_param('i', $materialId);
            $materialStmt->execute();
            $material = $materialStmt->get_result()->fetch_assoc();
            if (!$material || (string)$material['status'] !== 'active') {
                throw new RuntimeException('Active material not found.');
            }

            $reservationStmt = $conn->prepare(
                "SELECT id
                 FROM project_material_reservations
                 WHERE material_id = ? AND status = 'active'
                 FOR UPDATE"
            );
            if (!$reservationStmt) {
                throw new RuntimeException('Unable to check material reservations.');
            }
            $reservationStmt->bind_param('i', $materialId);
            $reservationStmt->execute();
            $hasActiveReservation = (bool)$reservationStmt->get_result()->fetch_assoc();

            $hasPendingDelivery = false;
            $deliveryTable = $conn->query("SHOW TABLES LIKE 'material_delivery_verifications'");
            if ($deliveryTable instanceof mysqli_result && $deliveryTable->num_rows === 1) {
                $deliveryStmt = $conn->prepare(
                    "SELECT id FROM material_delivery_verifications
                     WHERE material_id = ? AND status = 'for_verification'
                     LIMIT 1 FOR UPDATE"
                );
                if (!$deliveryStmt) {
                    throw new RuntimeException('Unable to check pending deliveries.');
                }
                $deliveryStmt->bind_param('i', $materialId);
                $deliveryStmt->execute();
                $hasPendingDelivery = (bool)$deliveryStmt->get_result()->fetch_assoc();
            }

            if ((float)$material['physical_quantity'] > 0) {
                $quantity = rtrim(rtrim(number_format((float)$material['physical_quantity'], 2, '.', ''), '0'), '.');
                throw new RuntimeException($quantity . ' ' . (string)$material['unit'] . ' remain in stock. Issue or adjust the remaining stock before archiving.');
            }
            if ((float)$material['reserved_quantity'] > 0) {
                throw new RuntimeException('Reserved stock must be 0 before archiving.');
            }
            if ($hasActiveReservation) {
                throw new RuntimeException('This material still has an active project reservation.');
            }
            if ($hasPendingDelivery) {
                throw new RuntimeException('This material has a supplier delivery waiting for Clerk verification.');
            }

            $archiveStmt = $conn->prepare("UPDATE materials SET status = 'inactive' WHERE id = ? AND status = 'active'");
            if (!$archiveStmt) {
                throw new RuntimeException('Unable to archive material.');
            }
            $archiveStmt->bind_param('i', $materialId);
            if (!$archiveStmt->execute() || $archiveStmt->affected_rows !== 1) {
                throw new RuntimeException('Material status changed. Please try again.');
            }
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_stock_restore_material')) {
    function material_stock_restore_material(mysqli $conn, int $materialId): void
    {
        if ($materialId <= 0) {
            throw new RuntimeException('Material not found.');
        }

        $stmt = $conn->prepare("UPDATE materials SET status = 'active' WHERE id = ? AND status = 'inactive'");
        if (!$stmt) {
            throw new RuntimeException('Unable to restore material.');
        }
        $stmt->bind_param('i', $materialId);
        if (!$stmt->execute() || $stmt->affected_rows !== 1) {
            throw new RuntimeException('Archived material not found.');
        }
    }
}

if (!function_exists('material_stock_has_usage_reference')) {
    function material_stock_has_usage_reference(mysqli $conn, int $materialId, bool $forUpdate = false): bool
    {
        // Ito lang ang lahat ng current database tables na may material_id reference.
        $tables = [
            'material_stock_movements',
            'project_material_reservations',
            'inquiry_quotation_items',
            'site_inspection_cost_items',
        ];

        $countTable = $conn->query("SHOW TABLES LIKE 'material_physical_counts'");
        if ($countTable instanceof mysqli_result && $countTable->num_rows === 1) {
            $tables[] = 'material_physical_counts';
        }

        $deliveryTable = $conn->query("SHOW TABLES LIKE 'material_delivery_verifications'");
        if ($deliveryTable instanceof mysqli_result && $deliveryTable->num_rows === 1) {
            $tables[] = 'material_delivery_verifications';
        }

        foreach ($tables as $table) {
            $sql = "SELECT id FROM {$table} WHERE material_id = ? LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : '');
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                throw new RuntimeException('Unable to check material usage.');
            }
            $stmt->bind_param('i', $materialId);
            $stmt->execute();
            if ($stmt->get_result()->fetch_assoc()) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('material_stock_fetch_deletable_material_ids')) {
    function material_stock_fetch_deletable_material_ids(mysqli $conn): array
    {
        $countTable = $conn->query("SHOW TABLES LIKE 'material_physical_counts'");
        $countGuard = $countTable instanceof mysqli_result && $countTable->num_rows === 1
            ? ' AND NOT EXISTS (SELECT 1 FROM material_physical_counts mpc WHERE mpc.material_id = m.id)'
            : '';
        $result = $conn->query(
            'SELECT m.id
             FROM materials m
             WHERE m.physical_quantity = 0
               AND m.reserved_quantity = 0
               AND NOT EXISTS (SELECT 1 FROM material_stock_movements sm WHERE sm.material_id = m.id)
               AND NOT EXISTS (SELECT 1 FROM project_material_reservations pmr WHERE pmr.material_id = m.id)
               AND NOT EXISTS (SELECT 1 FROM inquiry_quotation_items iqi WHERE iqi.material_id = m.id)
               AND NOT EXISTS (SELECT 1 FROM site_inspection_cost_items sici WHERE sici.material_id = m.id)'
            . $countGuard
        );
        if (!$result) {
            return [];
        }

        return array_map('intval', array_column($result->fetch_all(MYSQLI_ASSOC), 'id'));
    }
}

if (!function_exists('material_stock_permanently_delete_material')) {
    function material_stock_permanently_delete_material(mysqli $conn, int $materialId): void
    {
        $unsafeMessage = 'This material can no longer be permanently deleted because it has usage or inventory history.';
        if ($materialId <= 0) {
            throw new RuntimeException($unsafeMessage);
        }

        $conn->begin_transaction();
        try {
            $materialStmt = $conn->prepare(
                'SELECT id, status, physical_quantity, reserved_quantity
                 FROM materials
                 WHERE id = ?
                 FOR UPDATE'
            );
            if (!$materialStmt) {
                throw new RuntimeException('Unable to check material.');
            }
            $materialStmt->bind_param('i', $materialId);
            $materialStmt->execute();
            $material = $materialStmt->get_result()->fetch_assoc();

            if (!$material
                || (string)$material['status'] !== 'inactive'
                || (float)$material['physical_quantity'] !== 0.0
                || (float)$material['reserved_quantity'] !== 0.0
                || material_stock_has_usage_reference($conn, $materialId, true)) {
                throw new RuntimeException($unsafeMessage);
            }

            $deleteStmt = $conn->prepare(
                'DELETE FROM materials
                 WHERE id = ? AND physical_quantity = 0 AND reserved_quantity = 0'
            );
            if (!$deleteStmt) {
                throw new RuntimeException('Unable to permanently delete material.');
            }
            $deleteStmt->bind_param('i', $materialId);
            if (!$deleteStmt->execute() || $deleteStmt->affected_rows !== 1) {
                throw new RuntimeException($unsafeMessage);
            }

            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_stock_create_material')) {
    function material_stock_create_material(mysqli $conn, string $name, ?string $category, string $specificCategory, string $unit, ?float $reorderLevel, ?float $maximumStockLevel, ?string $description = null, string $stockEntryType = 'new', ?float $openingStockExpected = null): string
    {
        $name = trim($name);
        $category = trim((string)$category);
        $specificCategory = trim($specificCategory);
        $unit = trim($unit);
        $description = trim((string)$description);
        $stockEntryType = $stockEntryType === 'existing' ? 'existing' : 'new';

        if ($name === '' || $unit === '') {
            throw new RuntimeException('Material name and unit are required.');
        }

        if ($reorderLevel !== null && $reorderLevel < 0) {
            throw new RuntimeException('Reorder level cannot be negative.');
        }
        if ($maximumStockLevel !== null && $maximumStockLevel <= 0) {
            throw new RuntimeException('Maximum stock level must be greater than zero.');
        }
        if ($maximumStockLevel !== null && $reorderLevel !== null && $maximumStockLevel <= $reorderLevel) {
            throw new RuntimeException('Maximum stock level must be greater than the low stock alert level.');
        }
        if ($stockEntryType === 'existing' && ($openingStockExpected === null || $openingStockExpected <= 0)) {
            throw new RuntimeException('Expected opening stock must be greater than zero.');
        }
        if ($stockEntryType === 'existing' && $maximumStockLevel !== null && $openingStockExpected > $maximumStockLevel) {
            throw new RuntimeException('Expected opening stock cannot exceed the maximum stock level.');
        }

        $conn->begin_transaction();
        try {
            // Temporary code lang ito habang kumukuha ng auto-increment ID.
            require_once __DIR__ . '/material_category_service.php';
            material_category_lock_for_use($conn, $category, $specificCategory);
            $temporaryCode = 'MAT-TEMP-' . bin2hex(random_bytes(12));
            $reorderValue = $reorderLevel === null ? '' : (string)$reorderLevel;
            $maximumValue = $maximumStockLevel === null ? '' : (string)$maximumStockLevel;
            $openingValue = $stockEntryType === 'existing' ? (string)$openingStockExpected : '';
            $openingStatus = $stockEntryType === 'existing' ? 'pending_count' : 'not_applicable';
            $insert = $conn->prepare(
                'INSERT INTO materials (material_code, material_name, description, category, specific_category, unit, reorder_level, maximum_stock_level, stock_entry_type, opening_stock_expected, opening_stock_status)
                 VALUES (?, ?, NULLIF(?, \'\'), NULLIF(?, \'\'), NULLIF(?, \'\'), ?, NULLIF(?, \'\'), NULLIF(?, \'\'), ?, NULLIF(?, \'\'), ?)'
            );
            if (!$insert) {
                throw new RuntimeException('Unable to create material.');
            }
            $insert->bind_param('sssssssssss', $temporaryCode, $name, $description, $category, $specificCategory, $unit, $reorderValue, $maximumValue, $stockEntryType, $openingValue, $openingStatus);
            if (!$insert->execute()) {
                throw new RuntimeException('Unable to create material.');
            }

            $materialId = (int)$conn->insert_id;
            if ($materialId <= 0) {
                throw new RuntimeException('Unable to generate material code.');
            }

            $materialCode = 'MAT-' . str_pad((string)$materialId, 6, '0', STR_PAD_LEFT);
            $update = $conn->prepare('UPDATE materials SET material_code = ? WHERE id = ? AND material_code = ?');
            if (!$update) {
                throw new RuntimeException('Unable to save material code.');
            }
            $update->bind_param('sis', $materialCode, $materialId, $temporaryCode);
            if (!$update->execute() || $update->affected_rows !== 1) {
                throw new RuntimeException('Unable to save material code.');
            }

            if ($stockEntryType === 'existing') {
                $clerkResult = $conn->query(
                    "SELECT id FROM users
                     WHERE role = 'inventory_clerk'
                       AND status = 'active'
                       AND deleted_at IS NULL
                     ORDER BY id ASC"
                );
                if ($clerkResult instanceof mysqli_result) {
                    foreach ($clerkResult->fetch_all(MYSQLI_ASSOC) as $clerk) {
                        $clerkId = (int)($clerk['id'] ?? 0);
                        user_notifications_create_if_missing(
                            $conn,
                            $clerkId,
                            'material_physical_count_ready',
                            $materialId,
                            'New Physical Count',
                            'New physical count request: ' . $name . '.',
                            '/codesamplecaps/INVENTORY_CLERK/dashboards/materials.php',
                            'physical-count-ready-' . $materialId . '-user-' . $clerkId
                        );
                    }
                }
            }

            $conn->commit();
            return $materialCode;
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_stock_update_material')) {
    function material_stock_update_material(
        mysqli $conn,
        int $materialId,
        string $name,
        string $category,
        string $specificCategory,
        string $unit,
        float $reorderLevel,
        ?float $maximumStockLevel,
        string $description,
        int $userId
    ): void {
        if ($materialId <= 0) {
            throw new RuntimeException('Material not found. Refresh the report and try again.');
        }

        $conn->begin_transaction();
        try {
            require_once __DIR__ . '/material_category_service.php';
            material_category_lock_for_use($conn, $category, $specificCategory);
            $lock = $conn->prepare(
                "SELECT id, material_name, description, category, specific_category, unit, reorder_level, maximum_stock_level, physical_quantity, reserved_quantity
                 FROM materials
                 WHERE id = ? AND status = 'active'
                 FOR UPDATE"
            );
            if (!$lock) {
                throw new RuntimeException('Unable to load the material.');
            }
            $lock->bind_param('i', $materialId);
            $lock->execute();
            $current = $lock->get_result()->fetch_assoc();
            if (!$current) {
                throw new RuntimeException('Material not found. Refresh the report and try again.');
            }

            if ((string)$current['unit'] !== $unit
                && ((float)$current['physical_quantity'] !== 0.0
                    || (float)$current['reserved_quantity'] !== 0.0
                    || material_stock_has_usage_reference($conn, $materialId, true))) {
                throw new RuntimeException('Unit cannot be changed because this material has stock or history.');
            }
            if ($maximumStockLevel !== null && $maximumStockLevel <= $reorderLevel) {
                throw new RuntimeException('Maximum stock level must be greater than the low stock alert level.');
            }

            $update = $conn->prepare(
                'UPDATE materials
                 SET material_name = ?, description = NULLIF(?, \'\'), category = ?, specific_category = NULLIF(?, \'\'), unit = ?, reorder_level = ?, maximum_stock_level = ?
                 WHERE id = ? AND status = \'active\''
            );
            if (!$update) {
                throw new RuntimeException('Unable to update the material.');
            }
            $update->bind_param('sssssddi', $name, $description, $category, $specificCategory, $unit, $reorderLevel, $maximumStockLevel, $materialId);
            if (!$update->execute()) {
                throw new RuntimeException('Unable to update the material.');
            }

            $oldValues = [
                'material_name' => (string)$current['material_name'],
                'description' => (string)($current['description'] ?? ''),
                'category' => (string)($current['category'] ?? ''),
                'specific_category' => (string)($current['specific_category'] ?? ''),
                'unit' => (string)$current['unit'],
                'reorder_level' => (string)($current['reorder_level'] ?? ''),
                'maximum_stock_level' => (string)($current['maximum_stock_level'] ?? ''),
            ];
            $newValues = [
                'material_name' => $name,
                'description' => $description,
                'category' => $category,
                'specific_category' => $specificCategory,
                'unit' => $unit,
                'reorder_level' => $reorderLevel,
                'maximum_stock_level' => $maximumStockLevel,
            ];
            if ($oldValues != $newValues) {
                audit_log_event($conn, $userId, 'material_updated', 'material', $materialId, $oldValues, $newValues);
            }

            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_stock_material_exists')) {
    function material_stock_material_exists(mysqli $conn, int $materialId): bool
    {
        if ($materialId <= 0 || !material_stock_is_ready($conn)) {
            return false;
        }

        $stmt = $conn->prepare('SELECT id FROM materials WHERE id = ? AND status = \'active\' LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $materialId);
        $stmt->execute();

        return (bool)$stmt->get_result()->fetch_assoc();
    }
}

if (!function_exists('material_stock_reserve_approved_inspection_requirements')) {
    function material_stock_reserve_approved_inspection_requirements(mysqli $conn, int $projectId, int $inspectionId, int $userId): array
    {
        if (!material_stock_is_ready($conn)) {
            throw new RuntimeException('Materials setup is not available yet.');
        }

        $requirementsStmt = $conn->prepare(
            "SELECT material_id, SUM(quantity) AS required_quantity
             FROM site_inspection_cost_items
             WHERE inspection_id = ?
               AND item_type = 'material'
               AND material_id IS NOT NULL
             GROUP BY material_id
             ORDER BY material_id ASC"
        );
        if (!$requirementsStmt) {
            throw new RuntimeException('Unable to load approved material requirements.');
        }

        $requirementsStmt->bind_param('i', $inspectionId);
        $requirementsStmt->execute();
        $requirements = $requirementsStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $summary = ['reserved_now' => 0.0, 'shortage_count' => 0, 'material_count' => 0];
        foreach ($requirements as $requirement) {
            $materialId = (int)$requirement['material_id'];
            $requiredQuantity = max(0.0, (float)$requirement['required_quantity']);
            if ($materialId <= 0 || $requiredQuantity <= 0) {
                continue;
            }

            $materialStmt = $conn->prepare(
                "SELECT id, physical_quantity, reserved_quantity
                 FROM materials
                 WHERE id = ? AND status = 'active'
                 FOR UPDATE"
            );
            if (!$materialStmt) {
                throw new RuntimeException('Unable to lock material stock.');
            }
            $materialStmt->bind_param('i', $materialId);
            $materialStmt->execute();
            $material = $materialStmt->get_result()->fetch_assoc();
            if (!$material) {
                throw new RuntimeException('A selected material no longer exists.');
            }

            $reservationStmt = $conn->prepare(
                'SELECT id, required_quantity, reserved_quantity, issued_quantity, status
                 FROM project_material_reservations
                 WHERE project_id = ? AND material_id = ?
                 FOR UPDATE'
            );
            if (!$reservationStmt) {
                throw new RuntimeException('Unable to lock project material reservation.');
            }
            $reservationStmt->bind_param('ii', $projectId, $materialId);
            $reservationStmt->execute();
            $reservation = $reservationStmt->get_result()->fetch_assoc();

            if ($reservation && (string)$reservation['status'] === 'cancelled') {
                continue;
            }

            $currentReserved = (float)($reservation['reserved_quantity'] ?? 0);
            $currentIssued = (float)($reservation['issued_quantity'] ?? 0);
            $remainingNeed = max(0.0, $requiredQuantity - $currentReserved - $currentIssued);
            $availableQuantity = material_stock_available_quantity($material);
            $reserveNow = min($remainingNeed, $availableQuantity);
            $nextReserved = $currentReserved + $reserveNow;
            $nextStatus = material_stock_next_status($requiredQuantity, $nextReserved, $currentIssued);

            if (!$reservation) {
                $insertReservation = $conn->prepare(
                    'INSERT INTO project_material_reservations
                     (project_id, material_id, required_quantity, reserved_quantity, issued_quantity, status, created_by)
                     VALUES (?, ?, ?, ?, 0, ?, ?)'
                );
                if (!$insertReservation) {
                    throw new RuntimeException('Unable to create project material reservation.');
                }
                $insertReservation->bind_param('iiddsi', $projectId, $materialId, $requiredQuantity, $nextReserved, $nextStatus, $userId);
                if (!$insertReservation->execute()) {
                    throw new RuntimeException('Unable to save project material reservation.');
                }
                $reservationId = (int)$conn->insert_id;
            } else {
                $updateReservation = $conn->prepare(
                    'UPDATE project_material_reservations
                     SET required_quantity = ?, reserved_quantity = ?, status = ?
                     WHERE id = ?'
                );
                if (!$updateReservation) {
                    throw new RuntimeException('Unable to update project material reservation.');
                }
                $reservationId = (int)$reservation['id'];
                $updateReservation->bind_param('ddsi', $requiredQuantity, $nextReserved, $nextStatus, $reservationId);
                if (!$updateReservation->execute()) {
                    throw new RuntimeException('Unable to update project material reservation.');
                }
            }

            if ($reserveNow > 0) {
                $updateMaterial = $conn->prepare(
                    'UPDATE materials
                     SET reserved_quantity = reserved_quantity + ?
                     WHERE id = ?
                       AND physical_quantity - reserved_quantity >= ?'
                );
                if (!$updateMaterial) {
                    throw new RuntimeException('Unable to reserve material stock.');
                }
                $updateMaterial->bind_param('did', $reserveNow, $materialId, $reserveNow);
                if (!$updateMaterial->execute() || $updateMaterial->affected_rows !== 1) {
                    throw new RuntimeException('Material stock changed. Please try again.');
                }

                material_stock_log_movement(
                    $conn,
                    $materialId,
                    'reserved',
                    $reserveNow,
                    (float)$material['physical_quantity'],
                    (float)$material['physical_quantity'],
                    'Reserved for project #' . $projectId,
                    $userId,
                    $reservationId
                );
            }

            $shortage = max(0.0, $requiredQuantity - $nextReserved - $currentIssued);
            $summary['reserved_now'] += $reserveNow;
            $summary['material_count']++;
            if ($shortage > 0) {
                $summary['shortage_count']++;
            }
        }

        return $summary;
    }
}

if (!function_exists('material_stock_add_stock_in')) {
    function material_stock_add_stock_in(mysqli $conn, int $materialId, mixed $quantityInput, ?string $remarks, int $userId): array
    {
        $rawQuantity = is_string($quantityInput) ? trim($quantityInput) : (string)$quantityInput;
        if ($rawQuantity === '') {
            throw new RuntimeException('Quantity In is required.');
        }
        if (!is_numeric($rawQuantity)) {
            throw new RuntimeException('Enter a quantity greater than zero.');
        }

        $quantity = (float)$rawQuantity;
        if (!is_finite($quantity) || $quantity <= 0) {
            throw new RuntimeException('Enter a quantity greater than zero.');
        }

        $conn->begin_transaction();
        try {
            $lock = $conn->prepare("SELECT material_name, unit, physical_quantity FROM materials WHERE id = ? AND status = 'active' FOR UPDATE");
            if (!$lock) {
                throw new RuntimeException('Unable to lock material.');
            }
            $lock->bind_param('i', $materialId);
            $lock->execute();
            $material = $lock->get_result()->fetch_assoc();
            if (!$material) {
                throw new RuntimeException('Material not found.');
            }

            if (material_stock_unit_requires_whole_number((string)$material['unit']) && $quantity !== floor($quantity)) {
                throw new RuntimeException('Quantity In must be a whole number for ' . $material['unit'] . '.');
            }

            $before = (float)$material['physical_quantity'];
            $after = $before + $quantity;
            $update = $conn->prepare('UPDATE materials SET physical_quantity = ? WHERE id = ?');
            $update->bind_param('di', $after, $materialId);
            $update->execute();

            material_stock_log_movement($conn, $materialId, 'stock_in', $quantity, $before, $after, $remarks, $userId);
            $conn->commit();

            return [
                'material_name' => (string)$material['material_name'],
                'unit' => (string)$material['unit'],
                'quantity' => $quantity,
            ];
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_stock_issue_reserved')) {
    function material_stock_issue_reserved(mysqli $conn, int $reservationId, float $quantity, ?string $remarks, int $userId): void
    {
        if ($quantity <= 0) {
            throw new RuntimeException('Issue quantity must be greater than zero.');
        }

        $conn->begin_transaction();
        try {
            $reservationStmt = $conn->prepare(
                'SELECT r.id, r.material_id, r.required_quantity, r.reserved_quantity, r.issued_quantity, r.status,
                        m.physical_quantity, m.reserved_quantity AS material_reserved_quantity
                 FROM project_material_reservations r
                 INNER JOIN materials m ON m.id = r.material_id
                 WHERE r.id = ?
                 FOR UPDATE'
            );
            if (!$reservationStmt) {
                throw new RuntimeException('Unable to lock material reservation.');
            }
            $reservationStmt->bind_param('i', $reservationId);
            $reservationStmt->execute();
            $reservation = $reservationStmt->get_result()->fetch_assoc();
            if (!$reservation || (string)$reservation['status'] === 'cancelled') {
                throw new RuntimeException('Active material reservation not found.');
            }

            $reserved = (float)$reservation['reserved_quantity'];
            $physical = (float)$reservation['physical_quantity'];
            if ($quantity > $reserved || $quantity > $physical) {
                throw new RuntimeException('Issue quantity is higher than reserved physical stock.');
            }

            $materialId = (int)$reservation['material_id'];
            $physicalAfter = $physical - $quantity;
            $materialReservedAfter = (float)$reservation['material_reserved_quantity'] - $quantity;
            $reservationReservedAfter = $reserved - $quantity;
            $issuedAfter = (float)$reservation['issued_quantity'] + $quantity;
            $status = material_stock_next_status((float)$reservation['required_quantity'], $reservationReservedAfter, $issuedAfter);

            $updateMaterial = $conn->prepare(
                'UPDATE materials
                 SET physical_quantity = ?, reserved_quantity = ?
                 WHERE id = ? AND physical_quantity >= ? AND reserved_quantity >= ?'
            );
            $updateMaterial->bind_param('ddidd', $physicalAfter, $materialReservedAfter, $materialId, $quantity, $quantity);
            if (!$updateMaterial->execute() || $updateMaterial->affected_rows !== 1) {
                throw new RuntimeException('Material stock changed. Please try again.');
            }

            $updateReservation = $conn->prepare(
                'UPDATE project_material_reservations
                 SET reserved_quantity = ?, issued_quantity = ?, status = ?
                 WHERE id = ? AND reserved_quantity >= ?'
            );
            if (!$updateReservation) {
                throw new RuntimeException('Unable to update project material reservation.');
            }
            $updateReservation->bind_param('ddsid', $reservationReservedAfter, $issuedAfter, $status, $reservationId, $quantity);
            if (!$updateReservation->execute() || $updateReservation->affected_rows !== 1) {
                throw new RuntimeException('Material reservation changed. Please try again.');
            }

            $movement = $conn->prepare(
                "INSERT INTO material_stock_movements
                 (material_id, reservation_id, movement_type, quantity, physical_before, physical_after, remarks, created_by)
                 VALUES (?, ?, 'project_issue', ?, ?, ?, ?, ?)"
            );
            if (!$movement) {
                throw new RuntimeException('Unable to save material issue history.');
            }
            $movement->bind_param('iidddsi', $materialId, $reservationId, $quantity, $physical, $physicalAfter, $remarks, $userId);
            if (!$movement->execute()) {
                throw new RuntimeException('Unable to save material issue history.');
            }

            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_stock_manual_stock_out')) {
    function material_stock_manual_stock_out(mysqli $conn, int $materialId, float $quantity, ?string $remarks, int $userId): void
    {
        if ($quantity <= 0) {
            throw new RuntimeException('Stock Out quantity must be greater than zero.');
        }

        $conn->begin_transaction();
        try {
            $lock = $conn->prepare("SELECT physical_quantity, reserved_quantity FROM materials WHERE id = ? AND status = 'active' FOR UPDATE");
            if (!$lock) {
                throw new RuntimeException('Unable to lock material.');
            }
            $lock->bind_param('i', $materialId);
            $lock->execute();
            $material = $lock->get_result()->fetch_assoc();
            if (!$material) {
                throw new RuntimeException('Material not found.');
            }

            $before = (float)$material['physical_quantity'];
            if ($quantity > material_stock_available_quantity($material)) {
                throw new RuntimeException('Stock Out cannot use material already reserved for a project.');
            }
            $after = $before - $quantity;
            $update = $conn->prepare(
                'UPDATE materials
                 SET physical_quantity = ?
                 WHERE id = ? AND physical_quantity - reserved_quantity >= ?'
            );
            $update->bind_param('did', $after, $materialId, $quantity);
            if (!$update->execute() || $update->affected_rows !== 1) {
                throw new RuntimeException('Material stock changed. Please try again.');
            }

            $movement = $conn->prepare(
                "INSERT INTO material_stock_movements
                 (material_id, movement_type, quantity, physical_before, physical_after, remarks, created_by)
                 VALUES (?, 'manual_stock_out', ?, ?, ?, ?, ?)"
            );
            $movement->bind_param('idddsi', $materialId, $quantity, $before, $after, $remarks, $userId);
            $movement->execute();
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}
