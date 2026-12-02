<?php
// Admin expected delivery at Clerk actual count lang ang flow nito.
require_once __DIR__ . '/material_stock.php';
require_once __DIR__ . '/user_notifications.php';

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

if (!function_exists('material_delivery_verification_format_quantity')) {
    function material_delivery_verification_format_quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 2, '.', ','), '0'), '.');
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
        $materialStmt = $conn->prepare("SELECT id, unit FROM materials WHERE id IN ({$placeholders}) AND status = 'active'");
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
        foreach ($materialStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $material) {
            $units[(int)$material['id']] = (string)$material['unit'];
        }
        if (count($units) !== count($ids)) {
            throw new RuntimeException('Pick active materials only.');
        }

        $duplicate = $conn->prepare(
            'SELECT id FROM material_delivery_verifications
             WHERE LOWER(TRIM(supplier_name)) = LOWER(?)
               AND LOWER(TRIM(delivery_receipt_no)) = LOWER(?)
             LIMIT 1'
        );
        if (!$duplicate) {
            throw new RuntimeException('Unable to check delivery receipt number.');
        }
        $duplicate->bind_param('ss', $supplierName, $receiptNo);
        $duplicate->execute();
        if ($duplicate->get_result()->fetch_assoc()) {
            throw new RuntimeException('This DR number already exists for the selected supplier.');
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
