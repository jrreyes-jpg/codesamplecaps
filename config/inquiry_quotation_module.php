<?php
// Shared Inquiry Quotation helpers para system-generated quote galing sa Engineer costing.

require_once __DIR__ . '/project_history.php';
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/site_inspections.php';
require_once __DIR__ . '/user_notifications.php';
require_once __DIR__ . '/../services/EmailService.php';
require_once __DIR__ . '/../services/AuthService.php';
require_once __DIR__ . '/inquiry_project_guard.php';

function inquiry_quote_number_exists(mysqli $conn, string $number, int $excludeId = 0): bool
{
    $stmt = $conn->prepare('SELECT id FROM inquiry_quotation_drafts WHERE quotation_no = ? AND id <> ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Unable to check the quotation number.');
    }
    $stmt->bind_param('si', $number, $excludeId);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

function inquiry_quote_item_type_options(): array
{
    return [
        'material' => 'Materials',
        'labor' => 'Labor Cost',
        'misc_safety_temp' => 'Miscellaneous / Safety / Temporary Facilities',
        'transport' => 'Transport',
        'management_overhead_commission' => 'Management / Overhead / Commission',
    ];
}

function inquiry_quote_normalize_item_type(?string $itemType): string
{
    $normalized = strtolower(trim((string)$itemType));
    $legacyTypes = [
        'equipment' => 'misc_safety_temp',
        'service' => 'misc_safety_temp',
        'other' => 'misc_safety_temp',
        'custom_other' => 'misc_safety_temp',
    ];
    $normalized = $legacyTypes[$normalized] ?? $normalized;

    return array_key_exists($normalized, inquiry_quote_item_type_options()) ? $normalized : '';
}

function inquiry_quote_item_type_label(?string $itemType): string
{
    $normalized = inquiry_quote_normalize_item_type($itemType);
    return inquiry_quote_item_type_options()[$normalized] ?? 'Cost Item';
}

function inquiry_quote_editable_unit_cost(mixed $value): string
{
    $text = trim((string)$value);
    if ($text === '' || (is_numeric($text) && abs((float)$text) < 0.000001)) {
        return '';
    }

    return is_numeric($text) ? number_format((float)$text, 2, '.', '') : $text;
}

function inquiry_quote_table_exists(mysqli $conn, string $tableName): bool
{
    $stmt = $conn->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('s', $tableName);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

function inquiry_quote_normalize_status(?string $status): string
{
    $status = strtolower(trim((string)$status));
    return str_replace(' ', '_', $status);
}

function inquiry_quote_status_label(?string $status): string
{
    $labels = [
        'draft' => 'Draft',
        'approved' => 'Approved',
        'sent' => 'Awaiting Client',
        'accepted' => 'Accepted',
        'revision_requested' => 'Revision Requested',
        'rejected' => 'Rejected',
    ];

    $normalized = inquiry_quote_normalize_status($status);
    return $labels[$normalized] ?? ucwords(str_replace('_', ' ', $normalized));
}

function inquiry_quote_status_class(?string $status): string
{
    $map = [
        'draft' => 'is-draft',
        'approved' => 'is-approved',
        'sent' => 'is-sent',
        'accepted' => 'is-accepted',
        'revision_requested' => 'is-sent',
        'rejected' => 'is-rejected',
    ];

    return $map[inquiry_quote_normalize_status($status)] ?? 'is-draft';
}

function inquiry_quote_status_indicator(?string $status, bool $engineerAssigned = false): ?array
{
    $normalized = inquiry_quote_normalize_status($status);
    $indicators = [
        'sent' => [
            'text' => 'FOR REVIEW ONLY',
            'class' => 'review',
        ],
        'revision_requested' => [
            'text' => 'REVISION REQUESTED – Awaiting Admin Update',
            'class' => 'revision',
        ],
        'for_revision' => [
            'text' => 'REVISION REQUESTED – Awaiting Admin Update',
            'class' => 'revision',
        ],
        'rejected' => [
            'text' => 'REJECTED – No further action until Admin contacts you',
            'class' => 'rejected',
        ],
        'accepted' => $engineerAssigned ? null : [
            'text' => 'APPROVED – Waiting for Admin to assign Engineer',
            'class' => 'approved-waiting',
        ],
    ];

    return $indicators[$normalized] ?? null;
}

function inquiry_quote_public_token_hash(string $token): string
{
    return hash('sha256', $token);
}

function inquiry_quote_public_link(string $token): string
{
    $appUrl = rtrim((string)Config::getInstance()->get('APP_URL', 'http://localhost/codesamplecaps'), '/');
    return $appUrl . '/LOGIN/php/inquiry_quotation.php?token=' . urlencode($token);
}

function inquiry_quote_add_history(mysqli $conn, int $draftId, ?string $fromStatus, string $toStatus, string $note, int $actorId, string $actorRole): void
{
    $stmt = $conn->prepare(
        'INSERT INTO inquiry_quotation_status_history (draft_id, from_status, to_status, note, actor_id, actor_role)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        return;
    }

    $from = $fromStatus !== null ? inquiry_quote_normalize_status($fromStatus) : null;
    $to = inquiry_quote_normalize_status($toStatus);
    $stmt->bind_param('isssis', $draftId, $from, $to, $note, $actorId, $actorRole);
    $stmt->execute();
}

function inquiry_quote_column_exists(mysqli $conn, string $tableName, string $columnName): bool
{
    $stmt = $conn->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ss', $tableName, $columnName);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

function inquiry_quote_project_status(mysqli $conn): string
{
    $stmt = $conn->prepare(
        'SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "projects" AND COLUMN_NAME = "status" LIMIT 1'
    );
    if (!$stmt) {
        return 'pending';
    }

    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $type = (string)($row['COLUMN_TYPE'] ?? '');

    if (str_contains($type, "'pending'")) {
        return 'pending';
    }

    return str_contains($type, "'draft'") ? 'draft' : 'ongoing';
}

function inquiry_quote_format_money(float $amount): string
{
    return 'PHP ' . number_format($amount, 2);
}

function inquiry_quote_payment_summary(array $quotation): array
{
    $total = (float)($quotation['grand_total'] ?? 0);
    $percent = (float)($quotation['down_payment_percent'] ?? 50);
    $downPayment = round($total * ($percent / 100), 2);

    return [
        'percent' => $percent,
        'down_payment' => $downPayment,
        'balance' => round($total - $downPayment, 2),
    ];
}

function inquiry_quote_valid_until(array $quotation): string
{
    $expiry = strtotime((string)($quotation['public_token_expires_at'] ?? ''));
    if (!$expiry && !empty($quotation['sent_at'])) {
        $expiry = strtotime((string)$quotation['sent_at'] . ' +14 days');
    }

    return $expiry ? date('M j, Y', $expiry) : 'Available after sending';
}

function inquiry_quote_client_price_items(array $items, float $grandTotal): array
{
    $subtotal = 0.0;
    $positiveIndexes = [];

    foreach ($items as $index => $item) {
        $lineTotal = max(0.0, (float)($item['line_total'] ?? 0));
        $subtotal += $lineTotal;
        if ($lineTotal > 0) {
            $positiveIndexes[] = $index;
        }
    }

    if ($subtotal <= 0 || !$positiveIndexes) {
        foreach ($items as &$item) {
            $item['client_unit_cost'] = (float)($item['unit_cost'] ?? 0);
            $item['client_line_total'] = (float)($item['line_total'] ?? 0);
        }
        unset($item);
        return $items;
    }

    $targetTotal = round(max(0.0, $grandTotal), 2);
    $priceFactor = $targetTotal / $subtotal;
    $allocatedTotal = 0.0;
    $lastPositiveIndex = $positiveIndexes[count($positiveIndexes) - 1];

    foreach ($items as $index => &$item) {
        $baseLineTotal = max(0.0, (float)($item['line_total'] ?? 0));
        $quantity = (float)($item['quantity'] ?? 0);

        if ($baseLineTotal <= 0) {
            $item['client_unit_cost'] = 0.0;
            $item['client_line_total'] = 0.0;
            continue;
        }

        $clientLineTotal = $index === $lastPositiveIndex
            ? round($targetTotal - $allocatedTotal, 2)
            : round($baseLineTotal * $priceFactor, 2);
        $allocatedTotal += $clientLineTotal;

        $item['client_line_total'] = $clientLineTotal;
        $item['client_unit_cost'] = $quantity > 0
            ? round($clientLineTotal / $quantity, 2)
            : round((float)($item['unit_cost'] ?? 0) * $priceFactor, 2);
    }
    unset($item);

    return $items;
}

function inquiry_quote_generate_number(): string
{
    return 'IQ-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

function inquiry_quote_is_system_placeholder_number(?string $quotationNo): bool
{
    return preg_match('/^IQ-\d{8}-[A-F0-9]{6}$/i', trim((string)$quotationNo)) === 1;
}

function inquiry_quote_fetch_by_inquiry(mysqli $conn): array
{
    $drafts = [];
    if (!inquiry_quote_table_exists($conn, 'inquiry_quotation_drafts')) {
        return $drafts;
    }

    $result = $conn->query(
        "SELECT q.*, u.full_name AS approved_by_name
         FROM inquiry_quotation_drafts q
         LEFT JOIN users u ON u.id = q.approved_by
         ORDER BY q.updated_at DESC, q.id DESC"
    );

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $inquiryId = (int)($row['inquiry_id'] ?? 0);
            if ($inquiryId > 0 && !isset($drafts[$inquiryId])) {
                $drafts[$inquiryId] = $row;
            }
        }
    }

    return $drafts;
}

function inquiry_quote_fetch_full(mysqli $conn, int $draftId): ?array
{
    $stmt = $conn->prepare(
        "SELECT
            q.*,
            si.scheduled_at,
            si.engineer_id,
            si.engineer_findings,
            si.risk_notes,
            si.client_requests,
            COALESCE(e.full_name, creator.full_name) AS engineer_name,
            creator.full_name AS preparer_name,
            a.full_name AS approved_by_name,
            inquiry.client_name,
            inquiry.company_name,
            inquiry.email,
            inquiry.contact_no,
            inquiry.province,
            inquiry.city_municipality,
            inquiry.barangay,
            inquiry.site_address,
            inquiry.service_category,
            inquiry.description,
            inquiry.preferred_inspection_date,
            inquiry.archived_at AS inquiry_archived_at
         FROM inquiry_quotation_drafts q
         INNER JOIN service_inquiries inquiry ON inquiry.id = q.inquiry_id
         LEFT JOIN site_inspections si ON si.id = q.inspection_id
         LEFT JOIN users e ON e.id = si.engineer_id
         LEFT JOIN users creator ON creator.id = q.created_by
         LEFT JOIN users a ON a.id = q.approved_by
         WHERE q.id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $draftId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();

    return $row ?: null;
}

function inquiry_quote_resolve_recipient(mysqli $conn, int $draftId): array
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation) {
        throw new RuntimeException('Quotation draft not found.');
    }

    $inquiryEmail = strtolower(trim((string)($quotation['email'] ?? '')));
    $inquiryName = trim((string)($quotation['client_name'] ?? ''));
    $inquiryContact = trim((string)($quotation['contact_no'] ?? ''));

    $client = null;
    if (inquiry_quote_column_exists($conn, 'service_inquiries', 'client_id')) {
        $stmt = $conn->prepare(
            'SELECT u.id, u.full_name, u.email, u.phone, u.status
             FROM service_inquiries si
             INNER JOIN users u ON u.id = si.client_id
             WHERE si.id = ? AND u.role = "client" AND u.status IN ("active", "pending_activation")
             LIMIT 1'
        );
        if ($stmt) {
            $inquiryId = (int)($quotation['inquiry_id'] ?? 0);
            $stmt->bind_param('i', $inquiryId);
            $stmt->execute();
            $client = $stmt->get_result()->fetch_assoc() ?: null;
        }
    }

    if (!$client && filter_var($inquiryEmail, FILTER_VALIDATE_EMAIL)) {
        $stmt = $conn->prepare(
            'SELECT id, full_name, email, phone, status
             FROM users
             WHERE LOWER(email) = ? AND role = "client" AND status IN ("active", "pending_activation")
             LIMIT 1'
        );
        if ($stmt) {
            $stmt->bind_param('s', $inquiryEmail);
            $stmt->execute();
            $client = $stmt->get_result()->fetch_assoc() ?: null;
        }
    }

    if ($client) {
        return [
            'client_id' => (int)$client['id'],
            'name' => trim((string)($client['full_name'] ?? '')) ?: $inquiryName,
            'email' => strtolower(trim((string)($client['email'] ?? ''))),
            'contact' => trim((string)($client['phone'] ?? '')) ?: $inquiryContact,
            'source' => 'existing_client',
            'source_label' => strtolower((string)($client['status'] ?? '')) === 'pending_activation'
                ? 'Pending Client Activation'
                : 'Existing Client Account',
            'client_status' => strtolower((string)($client['status'] ?? 'active')),
        ];
    }

    return [
        'client_id' => null,
        'name' => $inquiryName,
        'email' => $inquiryEmail,
        'contact' => $inquiryContact,
        'source' => 'inquiry',
        'source_label' => 'Inquiry',
        'client_status' => null,
    ];
}

function inquiry_quote_fetch_by_public_token(mysqli $conn, string $token): ?array
{
    $token = trim($token);
    if ($token === '') {
        return null;
    }

    $tokenHash = inquiry_quote_public_token_hash($token);
    $stmt = $conn->prepare(
        "SELECT id
         FROM inquiry_quotation_drafts
         WHERE public_access_token_hash = ?
         AND public_token_expires_at > NOW()
         AND status IN ('sent', 'accepted', 'revision_requested', 'rejected')
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('s', $tokenHash);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return null;
    }

    return inquiry_quote_fetch_full($conn, (int)$row['id']);
}

function inquiry_quote_fetch_history(mysqli $conn, int $draftId): array
{
    if (!inquiry_quote_table_exists($conn, 'inquiry_quotation_status_history')) {
        return [];
    }

    $stmt = $conn->prepare(
        "SELECT h.*,
                COALESCE(u.full_name, CASE WHEN h.actor_role = 'prospect' THEN 'Client' ELSE 'System' END) AS full_name
         FROM inquiry_quotation_status_history h
         LEFT JOIN users u ON u.id = h.actor_id
         WHERE h.draft_id = ?
         ORDER BY h.created_at ASC, h.id ASC"
    );
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $draftId);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function inquiry_quote_fetch_for_client(mysqli $conn, int $clientId): array
{
    $stmt = $conn->prepare('SELECT email FROM users WHERE id = ? AND role = "client" LIMIT 1');
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $clientId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $email = strtolower(trim((string)($user['email'] ?? '')));
    if ($email === '') {
        return [];
    }

    $stmt = $conn->prepare(
        "SELECT
            q.*,
            inquiry.client_name,
            inquiry.email,
            inquiry.service_category,
            inquiry.site_address,
            si.engineer_id,
            COALESCE(e.full_name, creator.full_name) AS engineer_name
         FROM inquiry_quotation_drafts q
         INNER JOIN service_inquiries inquiry ON inquiry.id = q.inquiry_id
         LEFT JOIN site_inspections si ON si.id = q.inspection_id
         LEFT JOIN users e ON e.id = si.engineer_id
         LEFT JOIN users creator ON creator.id = q.created_by
         WHERE LOWER(inquiry.email) = ?
         AND q.status IN ('sent', 'accepted', 'revision_requested', 'rejected')
         ORDER BY q.updated_at DESC, q.id DESC"
    );
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('s', $email);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function inquiry_quote_client_can_access(mysqli $conn, int $draftId, int $clientId): bool
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation) {
        return false;
    }

    $stmt = $conn->prepare('SELECT email FROM users WHERE id = ? AND role = "client" LIMIT 1');
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('i', $clientId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();

    $allowedClientStatuses = ['sent', 'accepted', 'revision_requested', 'rejected'];
    $emailMatches = strtolower(trim((string)($user['email'] ?? ''))) === strtolower(trim((string)($quotation['email'] ?? '')));

    return $emailMatches && in_array(inquiry_quote_normalize_status((string)($quotation['status'] ?? '')), $allowedClientStatuses, true);
}

function inquiry_quote_fetch_items(mysqli $conn, int $draftId): array
{
    $stmt = $conn->prepare(
        'SELECT item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes
         FROM inquiry_quotation_items
         WHERE draft_id = ?
         ORDER BY id ASC'
    );
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('i', $draftId);
    $stmt->execute();

    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function inquiry_quote_fetch_post_inspection_decision(mysqli $conn, int $inspectionId): ?array
{
    if ($inspectionId <= 0 || !inquiry_quote_table_exists($conn, 'inspection_quotation_decisions')) {
        return null;
    }

    $stmt = $conn->prepare(
        'SELECT * FROM inspection_quotation_decisions WHERE inspection_id = ? LIMIT 1'
    );
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $inspectionId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function inquiry_quote_fetch_approved_inspection_for_project(mysqli $conn, int $inquiryId, int $draftId): ?array
{
    if ($inquiryId <= 0 || $draftId <= 0) {
        return null;
    }

    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation || (int)($quotation['inquiry_id'] ?? 0) !== $inquiryId) {
        return null;
    }

    $inspectionId = (int)($quotation['inspection_id'] ?? 0);
    if ($inspectionId > 0) {
        $stmt = $conn->prepare(
            "SELECT id, inquiry_id, admin_review_status
             FROM site_inspections
             WHERE id = ? AND inquiry_id = ? AND admin_review_status = 'Approved'
             LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('ii', $inspectionId, $inquiryId);
    } else {
        $stmt = $conn->prepare(
            "SELECT id, inquiry_id, admin_review_status
             FROM site_inspections
             WHERE inquiry_id = ? AND admin_review_status = 'Approved'
             ORDER BY COALESCE(admin_reviewed_at, submitted_at, created_at) DESC, id DESC
             LIMIT 1"
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('i', $inquiryId);
    }

    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function inquiry_quote_is_final_client_accepted(mysqli $conn, int $draftId): bool
{
    if ($draftId <= 0 || !inquiry_quote_table_exists($conn, 'inspection_quotation_decisions')) {
        return false;
    }

    $stmt = $conn->prepare(
        "SELECT 1
         FROM inspection_quotation_decisions decision_record
         INNER JOIN inquiry_quotation_drafts quotation
             ON quotation.id = decision_record.final_quotation_draft_id
         WHERE decision_record.final_quotation_draft_id = ?
           AND decision_record.revised_quotation_draft_id = ?
           AND decision_record.decision = 'create_revised_quotation'
           AND LOWER(quotation.status) = 'accepted'
           AND quotation.client_decision_at IS NOT NULL
         LIMIT 1"
    );
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ii', $draftId, $draftId);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

function inquiry_quote_create_post_inspection_revision(
    mysqli $conn,
    int $inquiryId,
    int $inspectionId,
    int $initialDraftId,
    int $adminId
): int {
    $conn->begin_transaction();

    try {
        $quoteStmt = $conn->prepare(
            'SELECT id, inquiry_id, parent_draft_id, revision_no, status, grand_total, profit_margin_percent
             FROM inquiry_quotation_drafts
             WHERE id = ? FOR UPDATE'
        );
        if (!$quoteStmt) {
            throw new RuntimeException('Unable to check the original quotation.');
        }
        $quoteStmt->bind_param('i', $initialDraftId);
        $quoteStmt->execute();
        $initialQuote = $quoteStmt->get_result()->fetch_assoc();
        if (
            !$initialQuote
            || (int)$initialQuote['inquiry_id'] !== $inquiryId
            || !empty($initialQuote['parent_draft_id'])
            || (int)$initialQuote['revision_no'] !== 0
            || inquiry_quote_normalize_status((string)$initialQuote['status']) !== 'accepted'
        ) {
            throw new RuntimeException('The original accepted quotation was not found.');
        }

        $inspectionStmt = $conn->prepare(
            "SELECT id FROM site_inspections
             WHERE id = ? AND inquiry_id = ? AND admin_review_status = 'Approved'
             FOR UPDATE"
        );
        if (!$inspectionStmt) {
            throw new RuntimeException('Unable to check the inspection costing.');
        }
        $inspectionStmt->bind_param('ii', $inspectionId, $inquiryId);
        $inspectionStmt->execute();
        if (!$inspectionStmt->get_result()->fetch_assoc()) {
            throw new RuntimeException('Approve the inspection costing before creating a revised quotation.');
        }

        if (inquiry_quote_fetch_post_inspection_decision($conn, $inspectionId)) {
            throw new RuntimeException('A post-inspection quotation decision already exists.');
        }

        $costStmt = $conn->prepare(
            'SELECT item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes
             FROM site_inspection_cost_items
             WHERE inspection_id = ? ORDER BY id ASC'
        );
        if (!$costStmt) {
            throw new RuntimeException('Unable to load approved inspection costing.');
        }
        $costStmt->bind_param('i', $inspectionId);
        $costStmt->execute();
        $costItems = $costStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        if ($costItems === []) {
            throw new RuntimeException('Approved inspection costing is required for a revised quotation.');
        }

        $costingTotal = 0.0;
        foreach ($costItems as $item) {
            $costingTotal += (float)$item['line_total'];
        }
        $marginPercent = (float)$initialQuote['profit_margin_percent'];
        $profitAmount = round($costingTotal * ($marginPercent / 100), 2);
        $grandTotal = round($costingTotal + $profitAmount, 2);
        $variance = round($costingTotal - (float)$initialQuote['grand_total'], 2);

        $revisionStmt = $conn->prepare(
            'SELECT COALESCE(MAX(revision_no), 0) AS latest_revision
             FROM inquiry_quotation_drafts WHERE parent_draft_id = ? FOR UPDATE'
        );
        if (!$revisionStmt) {
            throw new RuntimeException('Unable to prepare quotation revision.');
        }
        $revisionStmt->bind_param('i', $initialDraftId);
        $revisionStmt->execute();
        $revisionNo = (int)($revisionStmt->get_result()->fetch_assoc()['latest_revision'] ?? 0) + 1;
        $quotationNo = inquiry_quote_generate_number() . '-R' . $revisionNo;
        $draftStatus = 'Draft';

        $insertDraft = $conn->prepare(
            'INSERT INTO inquiry_quotation_drafts
             (parent_draft_id, revision_no, inquiry_id, inspection_id, quotation_no, subtotal, profit_margin_percent, profit_amount, grand_total, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$insertDraft) {
            throw new RuntimeException('Unable to create the revised quotation.');
        }
        $insertDraft->bind_param(
            'iiiisddddsi',
            $initialDraftId,
            $revisionNo,
            $inquiryId,
            $inspectionId,
            $quotationNo,
            $costingTotal,
            $marginPercent,
            $profitAmount,
            $grandTotal,
            $draftStatus,
            $adminId
        );
        $insertDraft->execute();
        $revisedDraftId = (int)$conn->insert_id;

        $itemStmt = $conn->prepare(
            'INSERT INTO inquiry_quotation_items
             (draft_id, item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$itemStmt) {
            throw new RuntimeException('Unable to copy inspection costing.');
        }
        foreach ($costItems as $item) {
            $type = (string)$item['item_type'];
            $materialId = isset($item['material_id']) ? (int)$item['material_id'] : null;
            $name = (string)$item['item_name'];
            $quantity = (float)$item['quantity'];
            $unit = (string)$item['unit'];
            $unitCost = (float)$item['unit_cost'];
            $lineTotal = (float)$item['line_total'];
            $notes = (string)($item['notes'] ?? '');
            $itemStmt->bind_param('isisdsdds', $revisedDraftId, $type, $materialId, $name, $quantity, $unit, $unitCost, $lineTotal, $notes);
            $itemStmt->execute();
        }

        $decision = 'create_revised_quotation';
        $decisionStmt = $conn->prepare(
            'INSERT INTO inspection_quotation_decisions
             (inquiry_id, inspection_id, initial_quotation_draft_id, revised_quotation_draft_id, inspection_costing_total, variance_amount, decision, decided_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$decisionStmt) {
            throw new RuntimeException('Unable to save the quotation decision.');
        }
        $decisionStmt->bind_param('iiiiddsi', $inquiryId, $inspectionId, $initialDraftId, $revisedDraftId, $costingTotal, $variance, $decision, $adminId);
        $decisionStmt->execute();

        inquiry_quote_add_history($conn, $revisedDraftId, null, 'draft', 'Created from approved inspection costing.', $adminId, 'admin');
        $conn->commit();
        return $revisedDraftId;
    } catch (Throwable $exception) {
        $conn->rollback();
        throw $exception;
    }
}

function inquiry_quote_mark_revision_as_final(mysqli $conn, int $draftId): void
{
    $stmt = $conn->prepare(
        'UPDATE inspection_quotation_decisions
         SET final_quotation_draft_id = ?
         WHERE revised_quotation_draft_id = ? AND decision = "create_revised_quotation"'
    );
    if ($stmt) {
        $stmt->bind_param('ii', $draftId, $draftId);
        $stmt->execute();
    }
}

function inquiry_quote_create_from_inspection(mysqli $conn, int $inquiryId, int $inspectionId, int $adminId, float $marginPercent = 15.0): int
{
    $inspectionStmt = $conn->prepare(
        "SELECT status, admin_review_status
         FROM site_inspections
         WHERE id = ? AND inquiry_id = ?
         LIMIT 1"
    );
    if (!$inspectionStmt) {
        throw new RuntimeException('Unable to check the submitted Engineer Costing.');
    }
    $inspectionStmt->bind_param('ii', $inspectionId, $inquiryId);
    $inspectionStmt->execute();
    $inspection = $inspectionStmt->get_result()->fetch_assoc();
    if (!$inspection || (string)($inspection['status'] ?? '') !== 'Submitted') {
        throw new RuntimeException('Only submitted Engineer Costing can be used for a quotation.');
    }
    if ((string)($inspection['admin_review_status'] ?? 'Pending') !== 'Approved') {
        throw new RuntimeException('Approve the Engineer Costing before creating a quotation.');
    }

    $existingStmt = $conn->prepare(
        'SELECT id FROM inquiry_quotation_drafts
         WHERE inquiry_id = ? AND inspection_id = ?
         ORDER BY id DESC LIMIT 1'
    );
    if (!$existingStmt) {
        throw new RuntimeException('Unable to check the quotation draft.');
    }
    $existingStmt->bind_param('ii', $inquiryId, $inspectionId);
    $existingStmt->execute();
    if ($existingStmt->get_result()->fetch_assoc()) {
        throw new RuntimeException('A quotation draft already exists for this Engineer Costing.');
    }

    $itemStmt = $conn->prepare(
        'SELECT item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes
         FROM site_inspection_cost_items
         WHERE inspection_id = ?
         ORDER BY id ASC'
    );
    if (!$itemStmt) {
        throw new RuntimeException('Unable to load costing items.');
    }

    $itemStmt->bind_param('i', $inspectionId);
    $itemStmt->execute();
    $items = $itemStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (empty($items)) {
        throw new RuntimeException('Engineer costing is empty.');
    }

    $subtotal = 0.0;
    foreach ($items as $item) {
        $subtotal += (float)($item['line_total'] ?? 0);
    }

    if ($subtotal <= 0) {
        throw new RuntimeException('Engineer costing total must be greater than zero.');
    }

    $profitAmount = round($subtotal * ($marginPercent / 100), 2);
    $grandTotal = round($subtotal + $profitAmount, 2);
    $quotationNo = '';

    $conn->begin_transaction();

    try {
        $draftStmt = $conn->prepare(
            'INSERT INTO inquiry_quotation_drafts
             (inquiry_id, inspection_id, quotation_no, subtotal, profit_margin_percent, profit_amount, grand_total, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$draftStmt) {
            throw new RuntimeException('Unable to prepare quotation draft.');
        }

        $draftStmt->bind_param('iisddddi', $inquiryId, $inspectionId, $quotationNo, $subtotal, $marginPercent, $profitAmount, $grandTotal, $adminId);
        $draftStmt->execute();
        $draftId = (int)$conn->insert_id;

        // Linisin ang lumang orphan rows bago kopyahin ang Engineer costing.
        $clearItems = $conn->prepare('DELETE FROM inquiry_quotation_items WHERE draft_id = ?');
        if (!$clearItems) {
            throw new RuntimeException('Unable to prepare the quotation item cleanup.');
        }
        $clearItems->bind_param('i', $draftId);
        $clearItems->execute();

        // Parehong draft id puwedeng may lumang orphan history sa demo database.
        if (inquiry_quote_table_exists($conn, 'inquiry_quotation_status_history')) {
            $clearHistory = $conn->prepare('DELETE FROM inquiry_quotation_status_history WHERE draft_id = ?');
            if (!$clearHistory) {
                throw new RuntimeException('Unable to prepare the quotation history cleanup.');
            }
            $clearHistory->bind_param('i', $draftId);
            $clearHistory->execute();
        }

        $insertItem = $conn->prepare(
            'INSERT INTO inquiry_quotation_items
             (draft_id, item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$insertItem) {
            throw new RuntimeException('Unable to prepare quotation items.');
        }

        foreach ($items as $item) {
            $itemType = (string)($item['item_type'] ?? 'material');
            $materialId = isset($item['material_id']) ? (int)$item['material_id'] : null;
            $itemName = (string)($item['item_name'] ?? '');
            $quantity = (float)($item['quantity'] ?? 0);
            $unit = (string)($item['unit'] ?? 'unit');
            $unitCost = (float)($item['unit_cost'] ?? 0);
            $lineTotal = (float)($item['line_total'] ?? 0);
            $notes = (string)($item['notes'] ?? '');
            $insertItem->bind_param('isisdsdds', $draftId, $itemType, $materialId, $itemName, $quantity, $unit, $unitCost, $lineTotal, $notes);
            $insertItem->execute();
        }

        inquiry_quote_add_history($conn, $draftId, null, 'draft', 'Admin created the quotation draft from approved Engineer Costing.', $adminId, 'admin');

        $reviewStmt = $conn->prepare(
            "UPDATE site_inspections
             SET admin_reviewed_by = CASE WHEN admin_review_status = 'Pending' THEN ? ELSE admin_reviewed_by END,
                 admin_reviewed_at = CASE WHEN admin_review_status = 'Pending' THEN NOW() ELSE admin_reviewed_at END,
                 admin_review_status = 'Approved'
             WHERE id = ? AND inquiry_id = ? AND status = 'Submitted'
               AND admin_review_status IN ('Pending', 'Approved')"
        );
        if (!$reviewStmt) {
            throw new RuntimeException('Unable to mark the Engineer Costing as used.');
        }
        $reviewStmt->bind_param('iii', $adminId, $inspectionId, $inquiryId);
        $reviewStmt->execute();

        $conn->commit();
        return $draftId;
    } catch (Throwable $throwable) {
        $conn->rollback();
        throw $throwable;
    }
}

function inquiry_quote_send_to_client(mysqli $conn, int $draftId, int $adminId): void
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation) {
        throw new RuntimeException('Quotation draft not found.');
    }

    $fromStatus = inquiry_quote_normalize_status($quotation['status'] ?? '');
    if (!in_array($fromStatus, ['draft', 'approved'], true)) {
        throw new RuntimeException('Only draft or approved quotations can be sent to client.');
    }

    $recipient = inquiry_quote_resolve_recipient($conn, $draftId);
    $recipientName = trim((string)$recipient['name']);
    $recipientEmail = strtolower(trim((string)$recipient['email']));
    $recipientContact = trim((string)$recipient['contact']);
    $recipientSource = (string)$recipient['source'];
    $recipientClientId = $recipient['client_id'] !== null ? (int)$recipient['client_id'] : null;

    if ($recipientName === '') {
        throw new RuntimeException('Recipient name is missing.');
    }

    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Recipient email is missing or invalid.');
    }

    $publicToken = bin2hex(random_bytes(32));
    $publicTokenHash = inquiry_quote_public_token_hash($publicToken);
    $publicLink = inquiry_quote_public_link($publicToken);
    $emailService = new EmailService();

    $conn->begin_transaction();
    try {
        $lockStmt = $conn->prepare('SELECT status FROM inquiry_quotation_drafts WHERE id = ? FOR UPDATE');
        if (!$lockStmt) {
            throw new RuntimeException('Unable to lock quotation for sending.');
        }
        $lockStmt->bind_param('i', $draftId);
        $lockStmt->execute();
        $lockedRow = $lockStmt->get_result()->fetch_assoc();
        $lockedStatus = inquiry_quote_normalize_status((string)($lockedRow['status'] ?? ''));
        if (!in_array($lockedStatus, ['draft', 'approved'], true)) {
            throw new RuntimeException('This quotation can no longer be sent.');
        }

        try {
            $emailSent = $emailService->sendInquiryQuotationLink(
                $recipientEmail,
                $recipientName,
                (string)$quotation['quotation_no'],
                (float)($quotation['grand_total'] ?? 0),
                $publicLink,
                14
            );
        } catch (Throwable $throwable) {
            error_log('Inquiry quotation email failed for draft #' . $draftId . ': ' . $throwable->getMessage());
            throw new RuntimeException('Quotation email service failed.', 503, $throwable);
        }

        if (!$emailSent) {
            error_log('Inquiry quotation email failed for draft #' . $draftId . ': ' . $emailService->getError());
            throw new RuntimeException('Quotation email service failed.', 503);
        }

        $stmt = $conn->prepare(
            "UPDATE inquiry_quotation_drafts
             SET status = 'sent',
                 approved_by = COALESCE(approved_by, ?),
                 approved_at = COALESCE(approved_at, NOW()),
                 sent_by = ?,
                 sent_to_client_id = ?,
                 sent_to_name = ?,
                 sent_to_email = ?,
                 sent_to_contact = ?,
                 recipient_source = ?,
                 public_access_token_hash = ?,
                 public_token_expires_at = DATE_ADD(NOW(), INTERVAL 14 DAY),
                 sent_at = NOW(),
                 client_decision_note = NULL,
                 client_decision_at = NULL
             WHERE id = ? AND status IN ('Draft', 'draft', 'Approved', 'approved')"
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare quotation send.');
        }

        $stmt->bind_param(
            'iiisssssi',
            $adminId,
            $adminId,
            $recipientClientId,
            $recipientName,
            $recipientEmail,
            $recipientContact,
            $recipientSource,
            $publicTokenHash,
            $draftId
        );
        $stmt->execute();
        if ($stmt->affected_rows <= 0) {
            throw new RuntimeException('This quotation can no longer be sent.');
        }

        inquiry_quote_add_history($conn, $draftId, $lockedStatus, 'sent', 'Admin sent quotation to ' . $recipientName . '.', $adminId, 'admin');
        $conn->commit();
    } catch (Throwable $throwable) {
        $conn->rollback();
        throw $throwable;
    }
}

function inquiry_quote_client_respond(mysqli $conn, int $draftId, int $clientId, string $decision, string $note): void
{
    $decision = inquiry_quote_normalize_status($decision);
    if (!in_array($decision, ['accepted', 'revision_requested', 'rejected'], true)) {
        throw new RuntimeException('Invalid client quotation decision.');
    }

    if (!inquiry_quote_client_can_access($conn, $draftId, $clientId)) {
        throw new RuntimeException('Quotation not found in your account.');
    }

    $note = trim($note);
    if (in_array($decision, ['revision_requested', 'rejected'], true) && strlen($note) < 5) {
        throw new RuntimeException('Please enter a clear reason before submitting this decision.');
    }

    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    $fromStatus = inquiry_quote_normalize_status($quotation['status'] ?? '');
    if ($fromStatus !== 'sent') {
        throw new RuntimeException('Client decision is only allowed after Admin sends the quotation.');
    }

    $stmt = $conn->prepare(
        "UPDATE inquiry_quotation_drafts
         SET status = ?, client_decision_note = ?, client_decision_at = NOW()
         WHERE id = ? AND status = 'sent'"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare client quotation decision.');
    }

    $stmt->bind_param('ssi', $decision, $note, $draftId);
    $stmt->execute();
    if ($stmt->affected_rows <= 0) {
        throw new RuntimeException('This quotation can no longer be changed.');
    }

    inquiry_quote_add_history($conn, $draftId, $fromStatus, $decision, $note, $clientId, 'client');
    if ($decision === 'accepted') {
        inquiry_quote_mark_revision_as_final($conn, $draftId);
    }
}

function inquiry_quote_public_respond(mysqli $conn, string $token, string $decision, string $note): void
{
    $quotation = inquiry_quote_fetch_by_public_token($conn, $token);
    if (!$quotation) {
        throw new RuntimeException('Quotation link is invalid or expired.');
    }

    $decision = inquiry_quote_normalize_status($decision);
    if (!in_array($decision, ['accepted', 'revision_requested', 'rejected'], true)) {
        throw new RuntimeException('Invalid quotation decision.');
    }

    $note = trim($note);
    if (in_array($decision, ['revision_requested', 'rejected'], true) && strlen($note) < 5) {
        throw new RuntimeException('Please enter a clear reason before submitting this decision.');
    }

    $draftId = (int)$quotation['id'];
    $fromStatus = inquiry_quote_normalize_status($quotation['status'] ?? '');
    if ($fromStatus !== 'sent') {
        throw new RuntimeException('This quotation can no longer be changed.');
    }

    $stmt = $conn->prepare(
        "UPDATE inquiry_quotation_drafts
         SET status = ?, client_decision_note = ?, client_decision_at = NOW()
         WHERE id = ? AND public_access_token_hash = ? AND status = 'sent'"
    );
    if (!$stmt) {
        throw new RuntimeException('Unable to prepare quotation decision.');
    }

    $tokenHash = inquiry_quote_public_token_hash($token);
    $stmt->bind_param('ssis', $decision, $note, $draftId, $tokenHash);
    $stmt->execute();
    if ($stmt->affected_rows <= 0) {
        throw new RuntimeException('This quotation can no longer be changed.');
    }

    inquiry_quote_add_history($conn, $draftId, $fromStatus, $decision, $note, 0, 'prospect');

    // Magpadala lang ng notification sa Admin na nag-send ng quotation.
    $recipientAdminId = (int)($quotation['sent_by'] ?? 0);
    if ($recipientAdminId <= 0) {
        $recipientAdminId = (int)($quotation['created_by'] ?? 0);
    }

    if ($recipientAdminId > 0 && user_notifications_table_exists($conn)) {
        $adminStmt = $conn->prepare('SELECT id FROM users WHERE id = ? AND role = ? LIMIT 1');
        if ($adminStmt) {
            $adminRole = 'admin';
            $adminStmt->bind_param('is', $recipientAdminId, $adminRole);
            $adminStmt->execute();
            $adminRecipient = $adminStmt->get_result()->fetch_assoc();

            $createdById = (int)($quotation['created_by'] ?? 0);
            if (!$adminRecipient && $createdById > 0 && $createdById !== $recipientAdminId) {
                $recipientAdminId = $createdById;
                $adminStmt->bind_param('is', $recipientAdminId, $adminRole);
                $adminStmt->execute();
                $adminRecipient = $adminStmt->get_result()->fetch_assoc();
            }

            if ($adminRecipient) {
                $clientName = trim((string)($quotation['client_name'] ?? '')) ?: 'Client';
                $service = trim((string)($quotation['service_category'] ?? '')) ?: 'Service request';
                $notePreview = trim(preg_replace('/\s+/', ' ', $note) ?? '');
                if (strlen($notePreview) > 140) {
                    $notePreview = substr($notePreview, 0, 137) . '...';
                }

                $titleMap = [
                    'accepted' => 'Quotation Accepted by Client',
                    'revision_requested' => 'Quotation Revision Requested',
                    'rejected' => 'Quotation Rejected by Client',
                ];
                $responseMap = [
                    'accepted' => 'accepted the quotation.',
                    'revision_requested' => 'requested a quotation revision.',
                    'rejected' => 'rejected the quotation.',
                ];

                $message = $clientName . ' • ' . $service . ': ' . ($responseMap[$decision] ?? 'responded to the quotation.');
                if ($notePreview !== '' && in_array($decision, ['revision_requested', 'rejected'], true)) {
                    $message .= ' Note: ' . $notePreview;
                }

                $inquiryId = (int)($quotation['inquiry_id'] ?? 0);
                $targetUrl = '/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?open=inquiryModal'
                    . $inquiryId . '&tab=quotation';
                $dedupeKey = 'client_quotation_response:' . $draftId . ':' . $decision;

                user_notifications_create_if_missing(
                    $conn,
                    $recipientAdminId,
                    'client_quotation_response',
                    $draftId,
                    $titleMap[$decision] ?? 'Client Quotation Response',
                    $message,
                    $targetUrl,
                    $dedupeKey
                );
            }
        }
    }

    if ($decision === 'accepted') {
        inquiry_quote_mark_revision_as_final($conn, $draftId);
    }
}

function inquiry_quote_send_final_confirmation(mysqli $conn, int $draftId): void
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation || inquiry_quote_normalize_status((string)($quotation['status'] ?? '')) !== 'accepted') {
        throw new RuntimeException('Only an accepted quotation can have an inspection schedule confirmed.');
    }
    if (empty($quotation['scheduled_at']) || empty($quotation['engineer_name'])) {
        throw new RuntimeException('Save the Engineer and inspection schedule before notifying the client about the accepted quotation.');
    }

    $recipientEmail = strtolower(trim((string)($quotation['sent_to_email'] ?? '')));
    if ($recipientEmail === '') {
        $recipientEmail = strtolower(trim((string)($quotation['email'] ?? '')));
    }
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        error_log('Inquiry quotation approval email skipped: invalid recipient for draft #' . (int)($quotation['id'] ?? 0));
        throw new RuntimeException('The client email is invalid. Update it before sending the schedule notice.');
    }

    $recipientName = trim((string)($quotation['sent_to_name'] ?? ''));
    if ($recipientName === '') {
        $recipientName = trim((string)($quotation['client_name'] ?? 'Client'));
    }

    $publicToken = bin2hex(random_bytes(32));
    $publicTokenHash = inquiry_quote_public_token_hash($publicToken);
    $finalQuotationLink = inquiry_quote_public_link($publicToken);
    $emailService = new EmailService();

    $conn->begin_transaction();
    try {
        $lockStmt = $conn->prepare("SELECT status FROM inquiry_quotation_drafts WHERE id = ? FOR UPDATE");
        if (!$lockStmt) {
            throw new RuntimeException('Unable to lock the accepted quotation.');
        }
        $lockStmt->bind_param('i', $draftId);
        $lockStmt->execute();
        $lockedRow = $lockStmt->get_result()->fetch_assoc();
        if (inquiry_quote_normalize_status((string)($lockedRow['status'] ?? '')) !== 'accepted') {
            throw new RuntimeException('This accepted quotation can no longer receive a schedule notice.');
        }

        $tokenStmt = $conn->prepare(
            'UPDATE inquiry_quotation_drafts
             SET public_access_token_hash = ?, public_token_expires_at = DATE_ADD(NOW(), INTERVAL 14 DAY)
             WHERE id = ? AND status = "accepted"'
        );
        if (!$tokenStmt) {
            throw new RuntimeException('Unable to prepare the accepted quotation link.');
        }
        $tokenStmt->bind_param('si', $publicTokenHash, $draftId);
        if (!$tokenStmt->execute() || $tokenStmt->affected_rows <= 0) {
            throw new RuntimeException('Unable to save the accepted quotation link.');
        }

        if (!$emailService->sendInquiryQuotationFinalConfirmation(
            $recipientEmail,
            $recipientName,
            (string)($quotation['quotation_no'] ?? ''),
            (float)($quotation['grand_total'] ?? 0),
            (string)$quotation['engineer_name'],
            site_inspection_format_date($quotation['scheduled_at']),
            $finalQuotationLink
        )) {
            throw new RuntimeException('Inspection was saved, but the final email could not be sent. Please try again.');
        }

        $conn->commit();
    } catch (Throwable $throwable) {
        $conn->rollback();
        error_log('Inquiry final quotation email failed for draft #' . $draftId . ': ' . $throwable->getMessage());
        throw $throwable;
    }
}

function inquiry_quote_reopen_for_revision(mysqli $conn, int $draftId, int $adminId): int
{
    $conn->begin_transaction();
    try {
        $sourceStmt = $conn->prepare(
            'SELECT id, parent_draft_id, revision_no, inquiry_id, inspection_id, status, quotation_no,
                    subtotal, profit_margin_percent, profit_amount, grand_total
             FROM inquiry_quotation_drafts
             WHERE id = ? FOR UPDATE'
        );
        if (!$sourceStmt) {
            throw new RuntimeException('Unable to prepare quotation revision.');
        }
        $sourceStmt->bind_param('i', $draftId);
        $sourceStmt->execute();
        $source = $sourceStmt->get_result()->fetch_assoc();
        if (!$source || inquiry_quote_normalize_status((string)$source['status']) !== 'revision_requested') {
            throw new RuntimeException('Only revision-requested quotations can create a new version.');
        }

        $rootDraftId = !empty($source['parent_draft_id'])
            ? (int)$source['parent_draft_id']
            : (int)$source['id'];
        $versionStmt = $conn->prepare(
            'SELECT COALESCE(MAX(revision_no), 0) AS latest_revision
             FROM inquiry_quotation_drafts
             WHERE id = ? OR parent_draft_id = ?'
        );
        if (!$versionStmt) {
            throw new RuntimeException('Unable to check the latest quotation version.');
        }
        $versionStmt->bind_param('ii', $rootDraftId, $rootDraftId);
        $versionStmt->execute();
        $revisionNo = (int)($versionStmt->get_result()->fetch_assoc()['latest_revision'] ?? 0) + 1;
        $rootNumberStmt = $conn->prepare(
            'SELECT quotation_no FROM inquiry_quotation_drafts WHERE id = ? LIMIT 1'
        );
        if (!$rootNumberStmt) {
            throw new RuntimeException('Unable to load the original quotation number.');
        }
        $rootNumberStmt->bind_param('i', $rootDraftId);
        $rootNumberStmt->execute();
        $rootNumberRow = $rootNumberStmt->get_result()->fetch_assoc();
        $baseQuotationNo = trim((string)($rootNumberRow['quotation_no'] ?? $source['quotation_no'] ?? ''));
        $baseQuotationNo = preg_replace('/-(?:R|V)\d+$/i', '', $baseQuotationNo) ?: $baseQuotationNo;
        if ($baseQuotationNo === '') {
            throw new RuntimeException('Original quotation number is missing.');
        }
        $quotationNo = $baseQuotationNo . '-R' . $revisionNo;
        $status = 'Draft';
        $inquiryId = (int)$source['inquiry_id'];
        $inspectionId = !empty($source['inspection_id']) ? (int)$source['inspection_id'] : null;
        $subtotal = (float)$source['subtotal'];
        $marginPercent = (float)$source['profit_margin_percent'];
        $profitAmount = (float)$source['profit_amount'];
        $grandTotal = (float)$source['grand_total'];

        $insertDraft = $conn->prepare(
            'INSERT INTO inquiry_quotation_drafts
             (parent_draft_id, revision_no, inquiry_id, inspection_id, quotation_no,
              subtotal, profit_margin_percent, profit_amount, grand_total, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$insertDraft) {
            throw new RuntimeException('Unable to create the new quotation version.');
        }
        $insertDraft->bind_param(
            'iiiisddddsi',
            $rootDraftId,
            $revisionNo,
            $inquiryId,
            $inspectionId,
            $quotationNo,
            $subtotal,
            $marginPercent,
            $profitAmount,
            $grandTotal,
            $status,
            $adminId
        );
        $insertDraft->execute();
        $newDraftId = (int)$conn->insert_id;

        $copyItems = $conn->prepare(
            'INSERT INTO inquiry_quotation_items
             (draft_id, item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes)
             SELECT ?, item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes
             FROM inquiry_quotation_items WHERE draft_id = ? ORDER BY id ASC'
        );
        if (!$copyItems) {
            throw new RuntimeException('Unable to copy the quotation items.');
        }
        $copyItems->bind_param('ii', $newDraftId, $draftId);
        $copyItems->execute();

        inquiry_quote_add_history($conn, $newDraftId, null, 'draft', 'Created after the Client requested a revision.', $adminId, 'admin');
        $conn->commit();
        return $newDraftId;
    } catch (Throwable $throwable) {
        $conn->rollback();
        throw $throwable;
    }
}

function inquiry_quote_generate_project_code(mysqli $conn): string
{
    $year = date('Y');
    for ($i = 1; $i <= 9999; $i++) {
        $code = 'EDGE-' . $year . '-' . str_pad((string)$i, 4, '0', STR_PAD_LEFT);
        $stmt = $conn->prepare('SELECT 1 FROM projects WHERE project_code = ? LIMIT 1');
        if (!$stmt) {
            return $code;
        }

        $stmt->bind_param('s', $code);
        $stmt->execute();
        if (!$stmt->get_result()->fetch_assoc()) {
            return $code;
        }
    }

    return 'EDGE-' . $year . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
}

function inquiry_quote_build_project_title(array $quotation): string
{
    $service = trim((string)($quotation['service_category'] ?? 'Project'));
    $client = trim((string)($quotation['client_name'] ?? ''));
    $city = trim((string)($quotation['city_municipality'] ?? ''));
    $parts = array_filter([$service, $client, $city], static fn($part) => $part !== '');

    return implode(' - ', $parts);
}

function inquiry_quote_project_name_exists(mysqli $conn, string $projectName): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM projects WHERE LOWER(TRIM(project_name)) = LOWER(TRIM(?)) LIMIT 1');
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('s', $projectName);
    $stmt->execute();

    return (bool)$stmt->get_result()->fetch_assoc();
}

function inquiry_quote_unique_project_title(mysqli $conn, array $quotation): string
{
    $baseTitle = inquiry_quote_build_project_title($quotation);
    $quotationNo = trim((string)($quotation['quotation_no'] ?? ''));
    $fallbackTitle = $quotationNo !== '' ? $baseTitle . ' - ' . $quotationNo : $baseTitle;

    if (!inquiry_quote_project_name_exists($conn, $baseTitle)) {
        return $baseTitle;
    }

    if (!inquiry_quote_project_name_exists($conn, $fallbackTitle)) {
        return $fallbackTitle;
    }

    return $baseTitle . ' - ' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
}

function inquiry_quote_link_client_account(mysqli $conn, int $draftId, int $clientId): void
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation || $clientId <= 0) {
        throw new RuntimeException('Unable to link the Client account.');
    }

    $clientStmt = $conn->prepare(
        "SELECT id FROM users WHERE id = ? AND role = 'client' AND status IN ('active', 'pending_activation') LIMIT 1"
    );
    if (!$clientStmt) {
        throw new RuntimeException('Unable to verify the Client account.');
    }
    $clientStmt->bind_param('i', $clientId);
    $clientStmt->execute();
    if (!$clientStmt->get_result()->fetch_assoc()) {
        throw new RuntimeException('The selected Client account cannot be linked.');
    }

    $conn->begin_transaction();
    try {
        if (inquiry_quote_column_exists($conn, 'service_inquiries', 'client_id')) {
            $inquiryId = (int)$quotation['inquiry_id'];
            $inquiryStmt = $conn->prepare('UPDATE service_inquiries SET client_id = ? WHERE id = ?');
            $inquiryStmt->bind_param('ii', $clientId, $inquiryId);
            if (!$inquiryStmt->execute()) {
                throw new RuntimeException('Unable to save the Inquiry Client link.');
            }
        }

        $draftStmt = $conn->prepare('UPDATE inquiry_quotation_drafts SET sent_to_client_id = ? WHERE id = ?');
        $draftStmt->bind_param('ii', $clientId, $draftId);
        if (!$draftStmt->execute()) {
            throw new RuntimeException('Unable to save the quotation Client link.');
        }
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function inquiry_quote_prepare_client_account(mysqli $conn, int $draftId, int $adminId, bool $sendActivationEmail = true): array
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation) {
        throw new RuntimeException('Accepted quotation not found.');
    }

    $authService = new AuthService();
    $result = $authService->linkOrInviteClient(
        trim((string)($quotation['client_name'] ?? '')),
        trim((string)($quotation['email'] ?? '')),
        trim((string)($quotation['contact_no'] ?? '')),
        $adminId,
        $sendActivationEmail
    );
    if (empty($result['success'])) {
        throw new RuntimeException((string)($result['error'] ?? 'Unable to prepare the Client account.'));
    }

    $clientId = (int)($result['client_id'] ?? 0);
    if ($clientId <= 0) {
        throw new RuntimeException('Unable to prepare the Client account.');
    }

    inquiry_quote_link_client_account($conn, $draftId, $clientId);
    return $result;
}

function inquiry_quote_create_project(mysqli $conn, int $draftId, int $adminId): int
{
    $quotation = inquiry_quote_fetch_full($conn, $draftId);
    if (!$quotation) {
        throw new RuntimeException('Quotation draft not found.');
    }

    if (inquiry_quote_normalize_status($quotation['status'] ?? '') !== 'accepted') {
        throw new RuntimeException('Client must accept the quotation before creating a project.');
    }

    if (!empty($quotation['project_id'])) {
        return (int)$quotation['project_id'];
    }

    $recipient = inquiry_quote_resolve_recipient($conn, $draftId);
    $clientId = (int)($recipient['client_id'] ?? 0);
    if ($clientId <= 0) {
        throw new RuntimeException('Create or link a Client account before creating a project from this accepted quotation.');
    }

    $projectCode = inquiry_quote_generate_project_code($conn);
    $projectName = inquiry_quote_unique_project_title($conn, $quotation);
    $description = trim((string)($quotation['engineer_findings'] ?: $quotation['description'] ?? ''));
    $contactPerson = trim((string)($quotation['client_name'] ?? ''));
    $contactNumber = trim((string)($quotation['contact_no'] ?? ''));
    $projectSite = trim((string)($quotation['city_municipality'] ?? ''));
    $projectAddress = trim((string)($quotation['site_address'] ?? ''));
    $projectEmail = trim((string)($quotation['email'] ?? ''));
    $startDate = date('Y-m-d');
    $status = inquiry_quote_project_status($conn);

    $conn->begin_transaction();

    try {
        inquiry_project_lock_active_inquiry($conn, $draftId);
        $stmt = $conn->prepare(
            'INSERT INTO projects
             (project_name, description, client_id, contact_person, contact_number, project_site, project_address, project_email, project_code, start_date, project_start_date, estimated_completion_date, end_date, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            throw new RuntimeException('Unable to prepare project creation.');
        }

        $estimatedCompletion = date('Y-m-d', strtotime('+7 days'));
        $endDate = null;
        $stmt->bind_param(
            'ssisssssssssssi',
            $projectName,
            $description,
            $clientId,
            $contactPerson,
            $contactNumber,
            $projectSite,
            $projectAddress,
            $projectEmail,
            $projectCode,
            $startDate,
            $startDate,
            $estimatedCompletion,
            $endDate,
            $status,
            $adminId
        );
        $stmt->execute();
        $projectId = (int)$conn->insert_id;
        $projectSource = 'inquiry_quotation';
        $quotationNo = (string)$quotation['quotation_no'];
        $budgetAmount = (float)($quotation['grand_total'] ?? 0);
        $engineerId = (int)($quotation['engineer_id'] ?? 0);
        $engineerName = trim((string)($quotation['engineer_name'] ?? 'Engineer'));
        $engineerWasAssigned = false;

        $assignment = $conn->prepare(
            'INSERT IGNORE INTO project_assignments (project_id, engineer_id, assigned_by)
             VALUES (?, ?, ?)'
        );
        if ($assignment) {
            if ($engineerId > 0) {
                $assignment->bind_param('iii', $projectId, $engineerId, $adminId);
                $assignment->execute();
                $engineerWasAssigned = $assignment->affected_rows > 0;
            }
        }

        $sourceUpdate = $conn->prepare('UPDATE projects SET project_source = ? WHERE id = ?');
        if ($sourceUpdate) {
            $sourceUpdate->bind_param('si', $projectSource, $projectId);
            $sourceUpdate->execute();
        }

        $budget = $conn->prepare(
            'INSERT INTO project_budget_profiles (project_id, budget_amount, budget_notes, created_by, updated_by)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE budget_amount = VALUES(budget_amount), budget_notes = VALUES(budget_notes), updated_by = VALUES(updated_by)'
        );
        if ($budget) {
            $budgetNotes = 'Auto-created from accepted quotation ' . $quotationNo;
            $budget->bind_param('idsii', $projectId, $budgetAmount, $budgetNotes, $adminId, $adminId);
            $budget->execute();
        }

        $link = $conn->prepare('UPDATE inquiry_quotation_drafts SET project_id = ? WHERE id = ?');
        if ($link) {
            $link->bind_param('ii', $projectId, $draftId);
            $link->execute();
        }

        if (
            inquiry_quote_column_exists($conn, 'service_inquiries', 'admin_notes') &&
            inquiry_quote_column_exists($conn, 'service_inquiries', 'reviewed_at')
        ) {
            $note = 'Project created from quotation ' . (string)$quotation['quotation_no'] . ' as ' . $projectCode . '.';
            $inquiryId = (int)($quotation['inquiry_id'] ?? 0);
            $inquiryUpdate = $conn->prepare(
                "UPDATE service_inquiries
                 SET status = 'For Inspection',
                     reviewed_at = COALESCE(reviewed_at, NOW()),
                     admin_notes = TRIM(CONCAT(COALESCE(admin_notes, ''), CASE WHEN COALESCE(admin_notes, '') = '' THEN '' ELSE '\n' END, ?))
                 WHERE id = ?"
            );
            if ($inquiryUpdate && $inquiryId > 0) {
                $inquiryUpdate->bind_param('si', $note, $inquiryId);
                $inquiryUpdate->execute();
            }
        }

        project_history_add(
            $conn,
            $projectId,
            $adminId,
            'Project Created',
            'Project was created from accepted quotation ' . $quotationNo . '.',
            null,
            $projectCode,
            'inquiry_quotation',
            $draftId
        );

        project_history_add(
            $conn,
            $projectId,
            $adminId,
            'Quotation Accepted',
            'Accepted quotation ' . $quotationNo . ' was used as the project source.',
            null,
            inquiry_quote_format_money($budgetAmount),
            'inquiry_quotation',
            $draftId
        );

        project_history_add(
            $conn,
            $projectId,
            $adminId,
            'Project Budget Created',
            'Initial project budget was copied from the accepted quotation total.',
            null,
            inquiry_quote_format_money($budgetAmount),
            'inquiry_quotation',
            $draftId
        );

        if ($engineerWasAssigned) {
            project_history_add(
                $conn,
                $projectId,
                $adminId,
                'Engineer Assigned',
                $engineerName . ' was assigned from the approved site inspection.',
                null,
                $engineerName,
                'site_inspection',
                (int)($quotation['inspection_id'] ?? 0)
            );

            user_notifications_create_if_missing(
                $conn,
                $engineerId,
                'project_assignment',
                $projectId,
                'New Project Assignment',
                'Project: ' . $projectName . ' • Code: ' . $projectCode,
                '/codesamplecaps/ENGINEER/dashboards/projects.php',
                'project_assignment:' . $engineerId . ':' . $projectId
            );
        }

        $conn->commit();
        return $projectId;
    } catch (Throwable $throwable) {
        $conn->rollback();
        throw $throwable;
    }
}
