<?php
// Admin expected delivery at Clerk actual count lang ang flow nito.
require_once __DIR__ . '/material_stock.php';
require_once __DIR__ . '/user_notifications.php';
require_once __DIR__ . '/audit_log.php';

if (!function_exists('material_delivery_verification_is_ready')) {
    function material_delivery_verification_is_ready(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $result = $conn->query("SHOW TABLES LIKE 'material_delivery_verifications'");
        $ready = $result instanceof mysqli_result && $result->num_rows === 1;
        return $ready;
    }
}

if (!function_exists('material_delivery_verification_has_delivery_date')) {
    function material_delivery_verification_has_delivery_date(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $result = $conn->query("SHOW COLUMNS FROM material_delivery_verifications LIKE 'delivery_date'");
        $ready = $result instanceof mysqli_result && $result->num_rows === 1;
        return $ready;
    }
}

if (!function_exists('material_delivery_verification_has_cancellation')) {
    function material_delivery_verification_has_cancellation(mysqli $conn): bool
    {
        static $ready = null;
        if ($ready !== null) {
            return $ready;
        }

        $result = $conn->query("SHOW COLUMNS FROM material_delivery_verifications LIKE 'cancelled_at'");
        $ready = $result instanceof mysqli_result && $result->num_rows === 1;
        return $ready;
    }
}

if (!function_exists('material_delivery_verification_format_quantity')) {
    function material_delivery_verification_format_quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 2, '.', ','), '0'), '.');
    }
}

if (!function_exists('material_delivery_verification_receipt_exists')) {
    function material_delivery_verification_receipt_exists(mysqli $conn, string $receiptNo): bool
    {
        $receiptNo = trim($receiptNo);
        if ($receiptNo === '' || !material_delivery_verification_is_ready($conn)) {
            return false;
        }
        $statement = $conn->prepare(
            'SELECT id FROM material_delivery_verifications
             WHERE LOWER(TRIM(delivery_receipt_no)) = LOWER(?) LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Unable to check delivery receipt number.');
        }
        $statement->bind_param('s', $receiptNo);
        $statement->execute();
        return (bool)$statement->get_result()->fetch_assoc();
    }
}

if (!function_exists('material_delivery_verification_supplier_names')) {
    function material_delivery_verification_supplier_names(mysqli $conn): array
    {
        if (!material_delivery_verification_is_ready($conn)) {
            return [];
        }
        $result = $conn->query(
            "SELECT MIN(TRIM(supplier_name)) AS supplier_name
             FROM material_delivery_verifications
             WHERE supplier_name IS NOT NULL AND TRIM(supplier_name) <> ''
             GROUP BY LOWER(TRIM(supplier_name))
             ORDER BY supplier_name ASC LIMIT 100"
        );
        return $result instanceof mysqli_result
            ? array_column($result->fetch_all(MYSQLI_ASSOC), 'supplier_name')
            : [];
    }
}

if (!function_exists('material_delivery_verification_pending_material_ids')) {
    function material_delivery_verification_pending_material_ids(mysqli $conn): array
    {
        if (!material_delivery_verification_is_ready($conn)) {
            return [];
        }
        $result = $conn->query(
            "SELECT DISTINCT material_id FROM material_delivery_verifications
             WHERE status = 'for_verification'"
        );
        return $result instanceof mysqli_result
            ? array_map('intval', array_column($result->fetch_all(MYSQLI_ASSOC), 'material_id'))
            : [];
    }
}

if (!function_exists('material_delivery_verification_validate_quantity')) {
    function material_delivery_verification_validate_quantity(mixed $input, string $unit, bool $allowZero = false): float
    {
        $raw = is_string($input) || is_numeric($input) ? trim((string)$input) : '';
        if ($raw === '' || !is_numeric($raw) || !is_finite((float)$raw)
            || ($allowZero ? (float)$raw < 0 : (float)$raw <= 0)) {
            throw new RuntimeException($allowZero ? 'Enter an actual count of 0 or more.' : 'Enter quantity above 0.');
        }

        $quantity = (float)$raw;
        if ($quantity > (float)material_stock_decimal_max()) {
            throw new RuntimeException('Quantity is above the allowed limit.');
        }
        if (material_stock_unit_requires_whole_number($unit) && $quantity !== floor($quantity)) {
            throw new RuntimeException('Use a whole ' . $unit . ' quantity.');
        }
        if (!material_stock_unit_requires_whole_number($unit)
            && abs(($quantity * 100) - round($quantity * 100)) > 0.000001) {
            throw new RuntimeException('Use up to 2 decimal places.');
        }

        return $quantity;
    }
}

if (!function_exists('material_delivery_verification_create')) {
    function material_delivery_verification_create(
        mysqli $conn,
        int $materialId,
        mixed $expectedInput,
        string $supplierName,
        string $receiptNo,
        string $adminNotes,
        int $adminUserId
    ): void {
        material_delivery_verification_create_batch(
            $conn,
            [['material_id' => $materialId, 'expected_quantity' => $expectedInput]],
            $supplierName,
            $receiptNo,
            $adminNotes,
            $adminUserId,
            date('Y-m-d')
        );
    }
}

if (!function_exists('material_delivery_verification_create_batch')) {
    function material_delivery_verification_create_batch(
        mysqli $conn,
        array $materialRows,
        string $supplierName,
        string $receiptNo,
        string $adminNotes,
        int $adminUserId,
        string $deliveryDate = ''
    ): int {
        if (!material_delivery_verification_is_ready($conn)) {
            throw new RuntimeException('Delivery verification setup is not ready.');
        }

        $supplierName = trim($supplierName);
        $receiptNo = trim($receiptNo);
        $adminNotes = trim($adminNotes);
        $textLength = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($supplierName === '') {
            throw new RuntimeException('Enter supplier name.');
        }
        if ($textLength(preg_replace('/\s+/u', '', $supplierName) ?? '') < 2) {
            throw new RuntimeException('Supplier name must have at least 2 characters.');
        }
        if ($textLength($supplierName) > 180 || !preg_match('/^[\p{L}\p{N} &.,-]+$/u', $supplierName) || !preg_match('/[\p{L}\p{N}]/u', $supplierName)) {
            throw new RuntimeException('Supplier may use letters, numbers, spaces, &, period, dash, and comma only.');
        }
        if ($receiptNo === '') {
            throw new RuntimeException('Enter delivery receipt number.');
        }
        if ($textLength(preg_replace('/\s+/u', '', $receiptNo) ?? '') < 3) {
            throw new RuntimeException('DR number must have at least 3 characters.');
        }
        if ($textLength($receiptNo) > 120 || !preg_match('/^[\p{L}\p{N}\/-]+$/u', $receiptNo) || !preg_match('/[\p{L}\p{N}]/u', $receiptNo)) {
            throw new RuntimeException('DR number may use letters, numbers, dash, and slash only.');
        }
        if ($textLength($adminNotes) > 500 || preg_match('/\p{C}/u', $adminNotes)) {
            throw new RuntimeException('Notes must be 500 characters or less and contain valid text only.');
        }
        $deliveryDate = trim($deliveryDate);
        $parsedDeliveryDate = DateTimeImmutable::createFromFormat('!Y-m-d', $deliveryDate);
        if (!$parsedDeliveryDate || $parsedDeliveryDate->format('Y-m-d') !== $deliveryDate) {
            throw new RuntimeException('Enter a valid delivery date.');
        }
        if ($deliveryDate > date('Y-m-d')) {
            throw new RuntimeException('Delivery date cannot be in the future.');
        }
        $earliestDeliveryDate = (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d');
        if ($deliveryDate < $earliestDeliveryDate) {
            throw new RuntimeException('Delivery date cannot be more than 30 days old.');
        }
        if (!material_delivery_verification_has_delivery_date($conn)) {
            throw new RuntimeException('Delivery date setup is not ready. Run the latest database migration first.');
        }
        if ($materialRows === [] || count($materialRows) > 50) {
            throw new RuntimeException('Add 1 to 50 materials only.');
        }

        $materialIds = [];
        foreach ($materialRows as $row) {
            $materialId = filter_var($row['material_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            if ($materialId === 0) {
                throw new RuntimeException('Pick an active material for every row.');
            }
            if (isset($materialIds[$materialId])) {
                throw new RuntimeException('Do not add the same material twice.');
            }
            $materialIds[$materialId] = true;
        }

        $ids = array_keys($materialIds);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $materialStmt = $conn->prepare("SELECT id, material_name, unit FROM materials WHERE id IN ({$placeholders}) AND status = 'active'");
        if (!$materialStmt) {
            throw new RuntimeException('Unable to check material.');
        }
        $bindValues = [str_repeat('i', count($ids))];
        foreach ($ids as $index => $id) {
            $bindValues[] = &$ids[$index];
        }
        call_user_func_array([$materialStmt, 'bind_param'], $bindValues);
        $materialStmt->execute();
        $units = [];
        $materialNames = [];
        foreach ($materialStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $material) {
            $units[(int)$material['id']] = (string)$material['unit'];
            $materialNames[(int)$material['id']] = (string)$material['material_name'];
        }
        if (count($units) !== count($ids)) {
            throw new RuntimeException('Pick active materials only.');
        }

        $pendingIds = array_intersect($ids, material_delivery_verification_pending_material_ids($conn));
        if ($pendingIds !== []) {
            $pendingId = (int)reset($pendingIds);
            throw new RuntimeException(($materialNames[$pendingId] ?? 'Selected material') . ' is still pending Clerk verification.');
        }

        if (material_delivery_verification_receipt_exists($conn, $receiptNo)) {
            throw new RuntimeException('This DR number already exists.');
        }

        $conn->begin_transaction();
        try {
            $insert = $conn->prepare(
                "INSERT INTO material_delivery_verifications
                    (material_id, expected_quantity, supplier_name, delivery_receipt_no, delivery_date, admin_notes, status, created_by)
                 VALUES (?, ?, NULLIF(?, ''), ?, ?, NULLIF(?, ''), 'for_verification', ?)"
            );
            if (!$insert) {
                throw new RuntimeException('Unable to save delivery records.');
            }

            $firstDeliveryId = 0;
            foreach ($materialRows as $row) {
                $materialId = (int)$row['material_id'];
                $expectedQuantity = material_delivery_verification_validate_quantity(
                    $row['expected_quantity'] ?? '',
                    $units[$materialId]
                );
                $insert->bind_param('idssssi', $materialId, $expectedQuantity, $supplierName, $receiptNo, $deliveryDate, $adminNotes, $adminUserId);
                if (!$insert->execute()) {
                    throw new RuntimeException('Unable to save delivery records.');
                }
                if ($firstDeliveryId === 0) {
                    $firstDeliveryId = (int)$insert->insert_id;
                }
            }

            // Isang alert lang bawat DR kahit maraming material ang laman.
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
                        'material_delivery_count_ready',
                        $firstDeliveryId,
                        'New Delivery Count',
                        'New delivery is ready for counting. ' . $receiptNo . '.',
                        '/codesamplecaps/INVENTORY_CLERK/dashboards/delivery_verification.php',
                        'delivery-count-ready-' . $firstDeliveryId . '-user-' . $clerkId
                    );
                }
            }

            $conn->commit();
            return count($materialRows);
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_delivery_verification_summarize')) {
    function material_delivery_verification_summarize(array $deliveries): array
    {
        $summaries = [];
        foreach ($deliveries as $delivery) {
            $key = (string)$delivery['supplier_name'] . '|' . (string)$delivery['delivery_receipt_no'] . '|' . (string)($delivery['delivery_date'] ?? '');
            if (!isset($summaries[$key])) {
                $summaries[$key] = [
                    'delivery_receipt_no' => (string)$delivery['delivery_receipt_no'],
                    'supplier_name' => (string)$delivery['supplier_name'],
                    'delivery_date' => (string)($delivery['delivery_date'] ?? substr((string)$delivery['created_at'], 0, 10)),
                    'status' => 'verified',
                    'admin_notes' => (string)($delivery['admin_notes'] ?? ''),
                    'items' => [],
                ];
            }

            $summaries[$key]['items'][] = $delivery;
            if ((string)$delivery['status'] === 'for_verification') {
                $summaries[$key]['status'] = 'for_verification';
            } elseif ((string)$delivery['status'] === 'discrepancy' && $summaries[$key]['status'] !== 'for_verification') {
                $summaries[$key]['status'] = 'discrepancy';
            }
        }

        return array_values($summaries);
    }
}

if (!function_exists('material_delivery_verification_update_pending')) {
    function material_delivery_verification_update_pending(
        mysqli $conn,
        string $originalReceiptNo,
        string $receiptNo,
        string $supplierName,
        string $deliveryDate,
        string $adminNotes,
        array $materialRows,
        int $adminUserId
    ): void {
        $originalReceiptNo = trim($originalReceiptNo);
        $receiptNo = trim($receiptNo);
        $supplierName = trim($supplierName);
        $adminNotes = trim($adminNotes);
        $textLength = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);

        if ($originalReceiptNo === '') {
            throw new RuntimeException('Delivery record was not found.');
        }
        if ($textLength(preg_replace('/\s+/u', '', $receiptNo) ?? '') < 3
            || $textLength($receiptNo) > 120
            || !preg_match('/^[\p{L}\p{N}\/-]+$/u', $receiptNo)) {
            throw new RuntimeException('Enter a valid DR number with at least 3 characters.');
        }
        if ($textLength(preg_replace('/\s+/u', '', $supplierName) ?? '') < 2
            || $textLength($supplierName) > 180
            || !preg_match('/^[\p{L}\p{N} &.,-]+$/u', $supplierName)) {
            throw new RuntimeException('Enter a valid supplier name with at least 2 characters.');
        }
        if ($textLength($adminNotes) > 500 || preg_match('/\p{C}/u', $adminNotes)) {
            throw new RuntimeException('Notes must be 500 characters or less.');
        }
        $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $deliveryDate);
        $earliestDate = (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d');
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $deliveryDate || $deliveryDate > date('Y-m-d') || $deliveryDate < $earliestDate) {
            throw new RuntimeException('Enter a delivery date within the last 30 days.');
        }

        $conn->begin_transaction();
        try {
            $statement = $conn->prepare(
                "SELECT d.id, d.material_id, d.expected_quantity, d.supplier_name, d.delivery_date,
                        d.admin_notes, d.status, d.created_by, m.unit, m.material_name
                 FROM material_delivery_verifications d
                 INNER JOIN materials m ON m.id = d.material_id
                 WHERE LOWER(TRIM(d.delivery_receipt_no)) = LOWER(?)
                 ORDER BY d.id ASC
                 FOR UPDATE"
            );
            $statement->bind_param('s', $originalReceiptNo);
            $statement->execute();
            $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
            if ($rows === []) {
                throw new RuntimeException('This delivery is no longer pending verification.');
            }
            foreach ($rows as $row) {
                if ((string)$row['status'] !== 'for_verification') {
                    throw new RuntimeException('This receipt already has a Clerk result and can no longer be edited.');
                }
            }
            if ($materialRows === [] || count($materialRows) > 50) {
                throw new RuntimeException('Keep 1 to 50 materials in the receipt.');
            }

            if (strcasecmp($receiptNo, $originalReceiptNo) !== 0 && material_delivery_verification_receipt_exists($conn, $receiptNo)) {
                throw new RuntimeException('This DR number already exists.');
            }

            $submittedIds = [];
            foreach ($materialRows as $materialRow) {
                $materialId = filter_var($materialRow['material_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
                if ($materialId === 0) {
                    throw new RuntimeException('Pick an active material for every row.');
                }
                if (isset($submittedIds[$materialId])) {
                    throw new RuntimeException('Do not add the same material twice.');
                }
                $submittedIds[$materialId] = true;
            }

            $ids = array_keys($submittedIds);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $materialStatement = $conn->prepare("SELECT id, material_name, unit FROM materials WHERE id IN ({$placeholders}) AND status = 'active'");
            if (!$materialStatement) {
                throw new RuntimeException('Unable to check the receipt materials.');
            }
            $bindValues = [str_repeat('i', count($ids))];
            foreach ($ids as $index => $id) {
                $bindValues[] = &$ids[$index];
            }
            call_user_func_array([$materialStatement, 'bind_param'], $bindValues);
            $materialStatement->execute();
            $availableMaterials = [];
            foreach ($materialStatement->get_result()->fetch_all(MYSQLI_ASSOC) as $material) {
                $availableMaterials[(int)$material['id']] = $material;
            }
            if (count($availableMaterials) !== count($ids)) {
                throw new RuntimeException('Pick active materials only.');
            }

            $pendingStatement = $conn->prepare(
                "SELECT DISTINCT material_id FROM material_delivery_verifications
                 WHERE status = 'for_verification'
                   AND LOWER(TRIM(delivery_receipt_no)) <> LOWER(?)"
            );
            if (!$pendingStatement) {
                throw new RuntimeException('Unable to check pending materials.');
            }
            $pendingStatement->bind_param('s', $originalReceiptNo);
            $pendingStatement->execute();
            $pendingIds = array_fill_keys(array_map('intval', array_column($pendingStatement->get_result()->fetch_all(MYSQLI_ASSOC), 'material_id')), true);
            foreach ($ids as $id) {
                if (isset($pendingIds[$id])) {
                    throw new RuntimeException((string)$availableMaterials[$id]['material_name'] . ' is still pending Clerk verification.');
                }
            }

            $oldValues = [
                'receipt_no' => $originalReceiptNo,
                'supplier_name' => (string)$rows[0]['supplier_name'],
                'delivery_date' => (string)$rows[0]['delivery_date'],
                'admin_notes' => (string)$rows[0]['admin_notes'],
                'materials' => array_map(static fn(array $row): array => [
                    'material_id' => (int)$row['material_id'],
                    'expected_quantity' => (float)$row['expected_quantity'],
                ], $rows),
            ];
            $update = $conn->prepare(
                "UPDATE material_delivery_verifications
                 SET delivery_receipt_no = ?, supplier_name = ?, delivery_date = ?, admin_notes = NULLIF(?, ''),
                     material_id = ?, expected_quantity = ?
                 WHERE id = ? AND status = 'for_verification'"
            );
            $insert = $conn->prepare(
                "INSERT INTO material_delivery_verifications
                    (material_id, expected_quantity, supplier_name, delivery_receipt_no, delivery_date, admin_notes, status, created_by)
                 VALUES (?, ?, ?, ?, ?, NULLIF(?, ''), 'for_verification', ?)"
            );
            if (!$update || !$insert) {
                throw new RuntimeException('Unable to prepare the receipt update.');
            }
            foreach ($materialRows as $index => $materialRow) {
                $materialId = (int)$materialRow['material_id'];
                $quantity = material_delivery_verification_validate_quantity($materialRow['expected_quantity'] ?? '', (string)$availableMaterials[$materialId]['unit']);
                if (isset($rows[$index])) {
                    $rowId = (int)$rows[$index]['id'];
                    $update->bind_param('ssssidi', $receiptNo, $supplierName, $deliveryDate, $adminNotes, $materialId, $quantity, $rowId);
                    if (!$update->execute() || $update->affected_rows > 1) {
                        throw new RuntimeException('Unable to update the receipt materials.');
                    }
                } else {
                    $createdBy = (int)$rows[0]['created_by'];
                    $insert->bind_param('idssssi', $materialId, $quantity, $supplierName, $receiptNo, $deliveryDate, $adminNotes, $createdBy);
                    if (!$insert->execute()) {
                        throw new RuntimeException('Unable to add the receipt material.');
                    }
                }
            }

            if (count($rows) > count($materialRows)) {
                $delete = $conn->prepare("DELETE FROM material_delivery_verifications WHERE id = ? AND status = 'for_verification'");
                if (!$delete) {
                    throw new RuntimeException('Unable to prepare material removal.');
                }
                for ($index = count($materialRows); $index < count($rows); $index++) {
                    $rowId = (int)$rows[$index]['id'];
                    $delete->bind_param('i', $rowId);
                    if (!$delete->execute() || $delete->affected_rows !== 1) {
                        throw new RuntimeException('Unable to remove the receipt material.');
                    }
                }
            }

            if ($update->errno || $insert->errno) {
                    throw new RuntimeException('Unable to update the delivery.');
            }

            audit_log_event($conn, $adminUserId, 'delivery_updated', 'material_delivery', (int)$rows[0]['id'], $oldValues, [
                'receipt_no' => $receiptNo,
                'supplier_name' => $supplierName,
                'delivery_date' => $deliveryDate,
                'admin_notes' => $adminNotes,
                'materials' => $materialRows,
            ]);
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_delivery_verification_cancel_pending')) {
    function material_delivery_verification_cancel_pending(mysqli $conn, string $receiptNo, int $adminUserId): void
    {
        if (!material_delivery_verification_has_cancellation($conn)) {
            throw new RuntimeException('Run the latest delivery cancellation migration first.');
        }
        $receiptNo = trim($receiptNo);
        $conn->begin_transaction();
        try {
            $find = $conn->prepare(
                "SELECT id FROM material_delivery_verifications
                 WHERE LOWER(TRIM(delivery_receipt_no)) = LOWER(?) AND status = 'for_verification'
                 FOR UPDATE"
            );
            $find->bind_param('s', $receiptNo);
            $find->execute();
            $rows = $find->get_result()->fetch_all(MYSQLI_ASSOC);
            if ($rows === []) {
                throw new RuntimeException('This delivery is no longer pending verification.');
            }
            $update = $conn->prepare(
                "UPDATE material_delivery_verifications
                 SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = ?
                 WHERE LOWER(TRIM(delivery_receipt_no)) = LOWER(?) AND status = 'for_verification'"
            );
            $update->bind_param('is', $adminUserId, $receiptNo);
            if (!$update->execute() || $update->affected_rows !== count($rows)) {
                throw new RuntimeException('Unable to cancel the delivery.');
            }
            audit_log_event($conn, $adminUserId, 'delivery_cancelled', 'material_delivery', (int)$rows[0]['id'], ['status' => 'for_verification'], ['status' => 'cancelled', 'receipt_no' => $receiptNo]);
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_delivery_verification_fetch')) {
    function material_delivery_verification_fetch(mysqli $conn, string $status = ''): array
    {
        if (!material_delivery_verification_is_ready($conn)) {
            return [];
        }

        $allowedStatuses = ['for_verification', 'verified', 'discrepancy'];
        $where = in_array($status, $allowedStatuses, true) ? "WHERE d.status = '" . $status . "'" : '';
        $result = $conn->query(
            "SELECT d.*, m.material_name, m.material_code, m.unit,
                    creator.full_name AS created_by_name, verifier.full_name AS verified_by_name
             FROM material_delivery_verifications d
             INNER JOIN materials m ON m.id = d.material_id
             INNER JOIN users creator ON creator.id = d.created_by
             LEFT JOIN users verifier ON verifier.id = d.verified_by
             {$where}
             ORDER BY CASE WHEN d.status = 'for_verification' THEN 0 ELSE 1 END, d.created_at DESC
             LIMIT 50"
        );

        return $result instanceof mysqli_result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }
}

if (!function_exists('material_delivery_verification_confirm')) {
    function material_delivery_verification_confirm(mysqli $conn, int $deliveryId, mixed $verifiedInput, string $clerkNotes, int $clerkUserId): array
    {
        if (!material_delivery_verification_is_ready($conn)) {
            throw new RuntimeException('Delivery verification setup is not ready.');
        }

        $conn->begin_transaction();
        try {
            $deliveryStmt = $conn->prepare(
                "SELECT d.id, d.material_id, d.expected_quantity, d.delivery_receipt_no, m.material_name, m.unit, m.physical_quantity
                 FROM material_delivery_verifications d
                 INNER JOIN materials m ON m.id = d.material_id
                 WHERE d.id = ? AND d.status = 'for_verification' AND m.status = 'active'
                 FOR UPDATE"
            );
            if (!$deliveryStmt) {
                throw new RuntimeException('Unable to open delivery record.');
            }
            $deliveryStmt->bind_param('i', $deliveryId);
            $deliveryStmt->execute();
            $delivery = $deliveryStmt->get_result()->fetch_assoc();
            if (!$delivery) {
                throw new RuntimeException('Delivery record is no longer waiting.');
            }

            $verifiedQuantity = material_delivery_verification_validate_quantity($verifiedInput, (string)$delivery['unit'], true);
            $before = (float)$delivery['physical_quantity'];
            $expectedQuantity = (float)$delivery['expected_quantity'];
            $isVerified = abs($verifiedQuantity - $expectedQuantity) < 0.005;
            $status = $isVerified ? 'verified' : 'discrepancy';
            $after = $isVerified ? $before + $verifiedQuantity : $before;
            $clerkNotes = substr(trim($clerkNotes), 0, 255);
            $remarks = 'DR ' . (string)$delivery['delivery_receipt_no']
                . ' | Expected: ' . material_delivery_verification_format_quantity((float)$delivery['expected_quantity'])
                . ' | Verified: ' . material_delivery_verification_format_quantity($verifiedQuantity);
            if ($clerkNotes !== '') {
                $remarks .= ' | ' . $clerkNotes;
            }

            if ($isVerified) {
                $materialUpdate = $conn->prepare('UPDATE materials SET physical_quantity = ? WHERE id = ?');
                $materialUpdate->bind_param('di', $after, $delivery['material_id']);
                if (!$materialUpdate->execute()) {
                    throw new RuntimeException('Unable to update stock.');
                }
            }

            material_stock_log_movement(
                $conn,
                (int)$delivery['material_id'],
                $isVerified ? 'stock_in' : 'discrepancy',
                $verifiedQuantity,
                $before,
                $after,
                $remarks,
                $clerkUserId
            );

            $deliveryUpdate = $conn->prepare(
                "UPDATE material_delivery_verifications
                 SET status = ?, verified_quantity = ?, clerk_notes = NULLIF(?, ''), verified_by = ?, verified_at = NOW()
                 WHERE id = ? AND status = 'for_verification'"
            );
            $deliveryUpdate->bind_param('sdsii', $status, $verifiedQuantity, $clerkNotes, $clerkUserId, $deliveryId);
            if (!$deliveryUpdate->execute() || $deliveryUpdate->affected_rows !== 1) {
                throw new RuntimeException('Delivery record changed. Please try again.');
            }

            if (!$isVerified) {
                $adminResult = $conn->query(
                    "SELECT id FROM users
                     WHERE role = 'admin' AND status = 'active' AND deleted_at IS NULL
                     ORDER BY id ASC LIMIT 1"
                );
                $adminId = $adminResult instanceof mysqli_result
                    ? (int)($adminResult->fetch_assoc()['id'] ?? 0)
                    : 0;
                user_notifications_create_if_missing(
                    $conn,
                    $adminId,
                    'material_delivery_count_mismatch',
                    $deliveryId,
                    'Delivery count needs review',
                    (string)$delivery['material_name'] . ' for DR ' . (string)$delivery['delivery_receipt_no']
                        . ' — Expected: ' . material_delivery_verification_format_quantity($expectedQuantity) . ' ' . (string)$delivery['unit']
                        . ', Actual: ' . material_delivery_verification_format_quantity($verifiedQuantity) . ' ' . (string)$delivery['unit'] . '.',
                    '/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?view=history#delivery-count-history',
                    'delivery-count-mismatch-' . $deliveryId . '-' . date('YmdHis')
                );
            }

            $conn->commit();
            return [
                'material_name' => (string)$delivery['material_name'],
                'unit' => (string)$delivery['unit'],
                'expected_quantity' => (float)$delivery['expected_quantity'],
                'verified_quantity' => $verifiedQuantity,
                'status' => $status,
            ];
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_delivery_verification_accept_discrepancy')) {
    function material_delivery_verification_accept_discrepancy(mysqli $conn, int $deliveryId, int $adminUserId): void
    {
        if (!material_delivery_verification_is_ready($conn)) {
            throw new RuntimeException('Delivery verification setup is not ready.');
        }

        $conn->begin_transaction();
        try {
            $find = $conn->prepare(
                "SELECT d.id, d.material_id, d.delivery_receipt_no, d.expected_quantity,
                        d.verified_quantity, m.material_name, m.unit, m.physical_quantity
                 FROM material_delivery_verifications d
                 INNER JOIN materials m ON m.id = d.material_id
                 WHERE d.id = ? AND d.status = 'discrepancy' AND m.status = 'active'
                 FOR UPDATE"
            );
            if (!$find) {
                throw new RuntimeException('Unable to open the delivery count.');
            }
            $find->bind_param('i', $deliveryId);
            $find->execute();
            $delivery = $find->get_result()->fetch_assoc();
            if (!$delivery || $delivery['verified_quantity'] === null) {
                throw new RuntimeException('This delivery count is no longer waiting for review.');
            }

            $before = (float)$delivery['physical_quantity'];
            $actual = (float)$delivery['verified_quantity'];
            $after = $before + $actual;
            $materialUpdate = $conn->prepare('UPDATE materials SET physical_quantity = ? WHERE id = ?');
            if (!$materialUpdate) {
                throw new RuntimeException('Unable to update stock.');
            }
            $materialId = (int)$delivery['material_id'];
            $materialUpdate->bind_param('di', $after, $materialId);
            if (!$materialUpdate->execute()) {
                throw new RuntimeException('Unable to update stock.');
            }

            material_stock_log_movement(
                $conn,
                $materialId,
                'stock_in',
                $actual,
                $before,
                $after,
                'DR ' . (string)$delivery['delivery_receipt_no'] . ' | Admin accepted actual Clerk count.',
                $adminUserId
            );

            $update = $conn->prepare(
                "UPDATE material_delivery_verifications
                 SET status = 'verified'
                 WHERE id = ? AND status = 'discrepancy'"
            );
            $update->bind_param('i', $deliveryId);
            if (!$update->execute() || $update->affected_rows !== 1) {
                throw new RuntimeException('Delivery count changed. Please try again.');
            }

            audit_log_event($conn, $adminUserId, 'delivery_count_accepted', 'material_delivery', $deliveryId, [
                'status' => 'discrepancy',
                'expected_quantity' => (float)$delivery['expected_quantity'],
                'actual_quantity' => $actual,
            ], [
                'status' => 'verified',
                'stock_before' => $before,
                'stock_after' => $after,
            ]);
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}

if (!function_exists('material_delivery_verification_request_recount')) {
    function material_delivery_verification_request_recount(mysqli $conn, int $deliveryId, int $adminUserId): void
    {
        if (!material_delivery_verification_is_ready($conn)) {
            throw new RuntimeException('Delivery verification setup is not ready.');
        }

        $conn->begin_transaction();
        try {
            $find = $conn->prepare(
                "SELECT d.id, d.delivery_receipt_no, d.expected_quantity, d.verified_quantity, d.verified_by,
                        d.clerk_notes, d.material_id, m.material_name
                 FROM material_delivery_verifications d
                 INNER JOIN materials m ON m.id = d.material_id
                 WHERE d.id = ? AND d.status = 'discrepancy'
                 FOR UPDATE"
            );
            if (!$find) {
                throw new RuntimeException('Unable to open the delivery count.');
            }
            $find->bind_param('i', $deliveryId);
            $find->execute();
            $delivery = $find->get_result()->fetch_assoc();
            if (!$delivery) {
                throw new RuntimeException('This delivery count is no longer waiting for review.');
            }

            $update = $conn->prepare(
                "UPDATE material_delivery_verifications
                 SET status = 'for_verification', verified_quantity = NULL, clerk_notes = NULL,
                     verified_by = NULL, verified_at = NULL
                 WHERE id = ? AND status = 'discrepancy'"
            );
            $update->bind_param('i', $deliveryId);
            if (!$update->execute() || $update->affected_rows !== 1) {
                throw new RuntimeException('Delivery count changed. Please try again.');
            }

            $clerkResult = $conn->query(
                "SELECT id FROM users
                 WHERE role = 'inventory_clerk' AND status = 'active' AND deleted_at IS NULL
                 ORDER BY id ASC"
            );
            if ($clerkResult instanceof mysqli_result) {
                foreach ($clerkResult->fetch_all(MYSQLI_ASSOC) as $clerk) {
                    $clerkId = (int)$clerk['id'];
                    user_notifications_create_if_missing(
                        $conn,
                        $clerkId,
                        'material_delivery_recount',
                        $deliveryId,
                        'Delivery Recount Needed',
                        (string)$delivery['material_name'] . ' needs another count for DR ' . (string)$delivery['delivery_receipt_no'] . '.',
                        '/codesamplecaps/INVENTORY_CLERK/dashboards/delivery_verification.php',
                        'delivery-recount-' . $deliveryId . '-user-' . $clerkId . '-' . time()
                    );
                }
            }

            audit_log_event($conn, $adminUserId, 'delivery_recount_requested', 'material_delivery', $deliveryId, [
                'status' => 'discrepancy',
                'actual_quantity' => $delivery['verified_quantity'] !== null ? (float)$delivery['verified_quantity'] : null,
                'clerk_notes' => (string)($delivery['clerk_notes'] ?? ''),
                'verified_by' => $delivery['verified_by'] !== null ? (int)$delivery['verified_by'] : null,
            ], ['status' => 'for_verification']);
            $conn->commit();
        } catch (Throwable $exception) {
            $conn->rollback();
            throw $exception;
        }
    }
}
