<?php
require_once __DIR__ . '/../../config/auth_middleware.php';
auth_start_session();
$requestedInspectionId = filter_var($_GET['inspection_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!auth_session_is_valid_for_roles(['engineer'])) {
    $loginQuery = ['return_to' => 'engineer_inspection'];
    if ($requestedInspectionId !== false) {
        $loginQuery['inspection_id'] = (int)$requestedInspectionId;
    }
    auth_redirect_to_login($loginQuery);
}

define('AUTH_REQUIRED_ROLE', 'engineer');
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/site_inspections.php';
require_once __DIR__ . '/../../config/inquiry_quotation_module.php';
require_once __DIR__ . '/../../config/audit_log.php';
require_once __DIR__ . '/../../config/user_notifications.php';
require_once __DIR__ . '/../../config/material_stock.php';
require_once __DIR__ . '/../../config/inquiry_budget.php';
require_once __DIR__ . '/../../config/inquiry_service_categories.php';
require_once __DIR__ . '/../../config/inspection_evidence.php';
require_once __DIR__ . '/../../config/inquiry_reference.php';
require_once __DIR__ . '/../../services/EmailService.php';
require_once __DIR__ . '/../includes/engineer_helpers.php';

$userId = (int)($_SESSION['user_id'] ?? 0);
$message = ($_GET['submitted'] ?? '') === '1'
    ? 'Inspection report submitted to Admin for review.'
    : '';
$error = '';

function engineer_inspection_csrf_token(): string
{
    return auth_csrf_token('engineer_site_inspections');
}

function engineer_inspection_valid_csrf(?string $token): bool
{
    return auth_is_valid_csrf($token, 'engineer_site_inspections');
}

function engineer_inspection_schedule_date_is_reached(?string $scheduledAt): bool
{
    if (trim((string)$scheduledAt) === '') {
        return false;
    }

    try {
        $timezone = site_inspection_timezone();
        $scheduledDate = new DateTimeImmutable((string)$scheduledAt, $timezone);
        $today = new DateTimeImmutable('today', $timezone);
        return $scheduledDate->format('Y-m-d') <= $today->format('Y-m-d');
    } catch (Throwable $exception) {
        return false;
    }
}

function engineer_format_money(float $amount): string
{
    return 'PHP ' . number_format($amount, 2);
}

function engineer_inspection_is_whole_count_unit(string $unit): bool
{
    return site_inspection_is_whole_count_unit($unit);
}

function engineer_inspection_valid_quantity(string $value, string $unit): bool
{
    if (engineer_inspection_is_whole_count_unit($unit)) {
        return preg_match('/^[1-9]\d*$/', $value) === 1;
    }

    return preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/', $value) === 1 && (float)$value > 0;
}

function engineer_inspection_valid_unit_cost(string $value): bool
{
    return preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/', $value) === 1 && (float)$value > 0;
}

function engineer_inspection_has_meaningful_findings(string $value): bool
{
    $value = trim($value);
    $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    return $length >= 10 && $length <= 1000 && preg_match('/\p{L}/u', $value) === 1;
}

function engineer_inspection_saved_report_error(mysqli $conn, int $inspectionId, string $findings): string
{
    if (!engineer_inspection_has_meaningful_findings($findings)) {
        return 'Save Engineer Findings before completing the inspection.';
    }

    $stmt = $conn->prepare(
        "SELECT
            COUNT(*) AS item_count,
            COALESCE(SUM(line_total), 0) AS total_cost
         FROM site_inspection_cost_items
         WHERE inspection_id = ?"
    );
    if (!$stmt) {
        return 'Unable to check the saved inspection costing.';
    }

    $stmt->bind_param('i', $inspectionId);
    $stmt->execute();
    $summary = $stmt->get_result()->fetch_assoc() ?: [];
    $stmt->close();

    if ((int)($summary['item_count'] ?? 0) < 1) {
        return 'Save at least one cost item before completing the inspection.';
    }
    if ((float)($summary['total_cost'] ?? 0) <= 0) {
        return 'Save a valid total costing before completing the inspection.';
    }

    return '';
}

function engineer_notify_admin_report_submitted(mysqli $conn, int $inspectionId, string $engineerName): void
{
    $noticeStmt = $conn->prepare(
        "SELECT si.inquiry_id, si.created_by, si.scheduled_at, si.submitted_at,
                s.client_name, s.service_category, u.full_name AS admin_name, u.email AS admin_email
         FROM site_inspections si
         INNER JOIN service_inquiries s ON s.id = si.inquiry_id
         INNER JOIN users u ON u.id = si.created_by
         WHERE si.id = ? AND u.role IN ('admin', 'super_admin') AND u.status = 'active'
         LIMIT 1"
    );
    if (!$noticeStmt) {
        return;
    }

    $noticeStmt->bind_param('i', $inspectionId);
    $noticeStmt->execute();
    $notice = $noticeStmt->get_result()->fetch_assoc() ?: [];
    $noticeStmt->close();
    if (!$notice) {
        return;
    }

    $inquiryId = (int)($notice['inquiry_id'] ?? 0);
    $adminId = (int)($notice['created_by'] ?? 0);
    $clientName = trim((string)($notice['client_name'] ?? 'Client'));
    $service = trim((string)($notice['service_category'] ?? 'Service request'));
    $reportPath = '/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?details='
        . $inquiryId . '&tab=inspection&focus=submitted-costing';
    $reportUrl = Config::getInstance()->get('APP_URL') . $reportPath;

    user_notifications_create_if_missing(
        $conn,
        $adminId,
        'engineer_inspection_report_submitted',
        $inspectionId,
        'Inspection Costing Submitted',
        ($engineerName !== '' ? $engineerName : 'Engineer') . ' submitted the inspection costing for ' . ($clientName !== '' ? $clientName : 'Client') . '.',
        $reportPath,
        'engineer_inspection_report_submitted:' . $inspectionId . ':' . (string)($notice['submitted_at'] ?? '')
    );

    $adminEmail = trim((string)($notice['admin_email'] ?? ''));
    if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
        (new EmailService())->sendInspectionReportAdminNotification(
            $adminEmail,
            trim((string)($notice['admin_name'] ?? 'Admin')),
            $engineerName,
            $clientName,
            $service,
            site_inspection_format_date($notice['scheduled_at'] ?? null),
            $reportUrl
        );
    }
}

function engineer_inspection_fetch_active_material(mysqli $conn, int $materialId): ?array
{
    $stmt = $conn->prepare('SELECT material_name, unit FROM materials WHERE id = ? AND status = \'active\' LIMIT 1');
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $materialId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function engineer_inspection_valid_manual_material_name(string $name): bool
{
    $name = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
    $length = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    return $length >= 2 && $length <= 100 && preg_match('/\p{L}/u', $name) === 1;
}

function engineer_inspection_material_name_identity(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);
    return function_exists('mb_strtolower')
        ? mb_strtolower($name, 'UTF-8')
        : strtolower($name);
}

function engineer_inspection_asset_requirements_table_exists(mysqli $conn): bool
{
    $result = $conn->query("SHOW TABLES LIKE 'site_inspection_asset_requirements'");
    return $result instanceof mysqli_result && $result->num_rows > 0;
}

function engineer_inspection_fetch_active_asset(mysqli $conn, int $assetId): ?array
{
    $stmt = $conn->prepare(
        "SELECT a.id, a.asset_name,
                CASE
                    WHEN COALESCE(unit_totals.total_units, 0) > 0 THEN COALESCE(unit_totals.available_units, 0)
                    ELSE COALESCE(i.quantity, 0)
                END AS available_quantity
         FROM assets a
         INNER JOIN inventory i ON i.asset_id = a.id
         LEFT JOIN (
            SELECT inventory_id,
                   COUNT(*) AS total_units,
                   SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) AS available_units
            FROM asset_units
            WHERE status <> 'archived'
            GROUP BY inventory_id
         ) unit_totals ON unit_totals.inventory_id = i.id
         WHERE a.id = ? AND a.deleted_at IS NULL
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }

    $stmt->bind_param('i', $assetId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function engineer_inspection_draft_is_unchanged(mysqli $conn, int $inspectionId, array $rows, array $assetRequirements, string $findings, string $riskNotes, string $clientRequests): bool
{
    $notesStmt = $conn->prepare('SELECT engineer_findings, risk_notes, client_requests FROM site_inspections WHERE id = ? LIMIT 1');
    $itemsStmt = $conn->prepare('SELECT item_type, inventory_id, material_id, item_name, quantity, unit, unit_cost, notes FROM site_inspection_cost_items WHERE inspection_id = ? ORDER BY id ASC');
    if (!$notesStmt || !$itemsStmt) {
        return false;
    }

    $notesStmt->bind_param('i', $inspectionId);
    $notesStmt->execute();
    $savedNotes = $notesStmt->get_result()->fetch_assoc() ?: [];
    if (trim((string)($savedNotes['engineer_findings'] ?? '')) !== $findings
        || trim((string)($savedNotes['risk_notes'] ?? '')) !== $riskNotes
        || trim((string)($savedNotes['client_requests'] ?? '')) !== $clientRequests) {
        return false;
    }

    $itemsStmt->bind_param('i', $inspectionId);
    $itemsStmt->execute();
    $savedRows = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($savedRows) !== count($rows)) {
        return false;
    }

    foreach ($rows as $index => $row) {
        $saved = $savedRows[$index];
        if ((string)$saved['item_type'] !== $row['item_type']
            || (int)($saved['inventory_id'] ?? 0) !== (int)($row['inventory_id'] ?? 0)
            || (int)($saved['material_id'] ?? 0) !== (int)($row['material_id'] ?? 0)
            || trim((string)$saved['item_name']) !== $row['item_name']
            || trim((string)$saved['unit']) !== $row['unit']
            || trim((string)($saved['notes'] ?? '')) !== $row['notes']
            || abs((float)$saved['quantity'] - (float)$row['quantity']) > 0.000001
            || abs((float)$saved['unit_cost'] - (float)$row['unit_cost']) > 0.000001) {
            return false;
        }
    }

    $requirementsStmt = $conn->prepare(
        'SELECT asset_id, quantity_required, notes
         FROM site_inspection_asset_requirements
         WHERE inspection_id = ?
         ORDER BY id ASC'
    );
    if (!$requirementsStmt) {
        return false;
    }

    $requirementsStmt->bind_param('i', $inspectionId);
    $requirementsStmt->execute();
    $savedRequirements = $requirementsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($savedRequirements) !== count($assetRequirements)) {
        return false;
    }

    foreach ($assetRequirements as $index => $requirement) {
        $savedRequirement = $savedRequirements[$index];
        if ((int)$savedRequirement['asset_id'] !== (int)$requirement['asset_id']
            || (int)$savedRequirement['quantity_required'] !== (int)$requirement['quantity_required']
            || trim((string)($savedRequirement['notes'] ?? '')) !== $requirement['notes']) {
            return false;
        }
    }

    return true;
}

function engineer_inspection_matches_latest_submitted_version(
    mysqli $conn,
    int $inspectionId,
    array $rows,
    string $findings,
    string $riskNotes,
    string $clientRequests
): bool {
    if (!site_inspection_costing_versions_ready($conn)) {
        return false;
    }

    $versionStmt = $conn->prepare(
        'SELECT id, engineer_findings, risk_notes, client_requests
         FROM site_inspection_costing_versions
         WHERE inspection_id = ?
         ORDER BY version_no DESC LIMIT 1'
    );
    if (!$versionStmt) {
        return false;
    }
    $versionStmt->bind_param('i', $inspectionId);
    $versionStmt->execute();
    $version = $versionStmt->get_result()->fetch_assoc();
    $versionStmt->close();
    if (!$version) {
        return false;
    }

    if (trim((string)($version['engineer_findings'] ?? '')) !== trim($findings)
        || trim((string)($version['risk_notes'] ?? '')) !== trim($riskNotes)
        || trim((string)($version['client_requests'] ?? '')) !== trim($clientRequests)) {
        return false;
    }

    $itemsStmt = $conn->prepare(
        'SELECT item_type, inventory_id, material_id, item_name, quantity, unit, unit_cost, notes
         FROM site_inspection_costing_version_items
         WHERE costing_version_id = ?
         ORDER BY id ASC'
    );
    if (!$itemsStmt) {
        return false;
    }
    $versionId = (int)$version['id'];
    $itemsStmt->bind_param('i', $versionId);
    $itemsStmt->execute();
    $savedRows = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $itemsStmt->close();

    if (count($savedRows) !== count($rows)) {
        return false;
    }

    foreach ($rows as $index => $row) {
        $saved = $savedRows[$index];
        if ((string)$saved['item_type'] !== (string)$row['item_type']
            || (int)($saved['inventory_id'] ?? 0) !== (int)($row['inventory_id'] ?? 0)
            || (int)($saved['material_id'] ?? 0) !== (int)($row['material_id'] ?? 0)
            || trim((string)$saved['item_name']) !== trim((string)$row['item_name'])
            || trim((string)$saved['unit']) !== trim((string)$row['unit'])
            || trim((string)($saved['notes'] ?? '')) !== trim((string)($row['notes'] ?? ''))
            || abs((float)$saved['quantity'] - (float)$row['quantity']) > 0.000001
            || abs((float)$saved['unit_cost'] - (float)$row['unit_cost']) > 0.000001) {
            return false;
        }
    }

    return true;
}

function engineer_inspection_complete_site_address(array $inspection): string
{
    $parts = [];
    $seen = [];

    foreach (['site_address', 'barangay', 'city_municipality', 'province'] as $field) {
        $value = trim((string)($inspection[$field] ?? ''));
        $key = mb_strtolower($value, 'UTF-8');
        if ($value !== '' && !isset($seen[$key])) {
            $parts[] = $value;
            $seen[$key] = true;
        }
    }

    return implode(', ', $parts);
}

function engineer_owns_inspection(mysqli $conn, int $inspectionId, int $engineerId): bool
{
    $stmt = $conn->prepare('SELECT id FROM site_inspections WHERE id = ? AND engineer_id = ? LIMIT 1');
    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('ii', $inspectionId, $engineerId);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

function engineer_get_inspection_state(mysqli $conn, int $inspectionId, int $engineerId): array
{
    $holdSelect = site_inspection_hold_columns_ready($conn)
        ? 'hold_reason, held_at, resumed_at,'
        : 'NULL AS hold_reason, NULL AS held_at, NULL AS resumed_at,';
    $stmt = $conn->prepare(
        "SELECT status, admin_review_status, admin_remarks, engineer_findings, scheduled_at, created_at, acknowledged_at, started_at, {$holdSelect} completed_at, submitted_at, client_schedule_response, engineer_schedule_response
         FROM site_inspections
         WHERE id = ? AND engineer_id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('ii', $inspectionId, $engineerId);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: [];
}

$isAjaxRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    && strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

if ($isAjaxRequest) {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_USER_NOTICE & ~E_WARNING & ~E_USER_WARNING);
    ini_set('display_errors', '0');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $inspectionId = (int)($_POST['inspection_id'] ?? 0);
    $costingAction = (string)($_POST['costing_action'] ?? 'save_draft');
    $workflowAction = (string)($_POST['workflow_action'] ?? '');
    $scheduleResponseAction = (string)($_POST['schedule_response_action'] ?? '');
    $evidenceAction = (string)($_POST['evidence_action'] ?? '');
    $workflowTargets = [
        'start' => 'Ongoing',
        'complete' => 'Completed',
    ];
    $inspectionState = $inspectionId > 0
        ? engineer_get_inspection_state($conn, $inspectionId, $userId)
        : [];
    $currentStatus = (string)($inspectionState['status'] ?? '');
    $currentReviewStatus = (string)($inspectionState['admin_review_status'] ?? 'Pending');

    if (!engineer_inspection_valid_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Invalid request. Please try again.';
    } elseif ($inspectionId <= 0 || !engineer_owns_inspection($conn, $inspectionId, $userId)) {
        $error = 'Inspection not found.';
    } elseif ($evidenceAction === 'delete_photo') {
        $evidenceId = (int)($_POST['evidence_id'] ?? 0);
        $allowedToEditEvidence = in_array($currentStatus, ['Ongoing', 'Completed'], true)
            || ($currentStatus === 'Submitted' && $currentReviewStatus === 'Returned');
        $deletedFilePath = '';

        if (!$isAjaxRequest || $evidenceId <= 0) {
            $error = 'Invalid photo delete request.';
        } elseif (!$allowedToEditEvidence) {
            $error = 'This inspection report cannot be changed right now.';
        } else {
            $photoStmt = $conn->prepare(
                "SELECT file_path
                 FROM site_inspection_evidence
                 WHERE id = ? AND inspection_id = ? AND evidence_type = 'photo'
                 LIMIT 1"
            );
            if (!$photoStmt) {
                $error = 'Unable to find the photo.';
            } else {
                $photoStmt->bind_param('ii', $evidenceId, $inspectionId);
                $photoStmt->execute();
                $photo = $photoStmt->get_result()->fetch_assoc();
                $photoStmt->close();
                if (!$photo) {
                    $error = 'Photo not found or already removed.';
                } else {
                    $deletedFilePath = (string)$photo['file_path'];
                    $deleteStmt = $conn->prepare(
                        "DELETE FROM site_inspection_evidence
                         WHERE id = ? AND inspection_id = ? AND evidence_type = 'photo'"
                    );
                    if (!$deleteStmt) {
                        $error = 'Unable to remove the photo.';
                    } else {
                        $deleteStmt->bind_param('ii', $evidenceId, $inspectionId);
                        $deleteStmt->execute();
                        if ($deleteStmt->affected_rows !== 1) {
                            $error = 'Photo not found or already removed.';
                        }
                        $deleteStmt->close();
                    }
                }
            }
        }

        if ($error === '' && $deletedFilePath !== '') {
            inspection_evidence_delete_photo_file($deletedFilePath);
            $message = 'Photo removed.';
        }

        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success' => $error === '',
            'message' => $error !== '' ? $error : $message,
            'inspection_id' => $inspectionId,
            'evidence_id' => $evidenceId,
        ]);
        exit;
    } elseif ($evidenceAction === 'upload_photos') {
        $allowedToEditEvidence = in_array($currentStatus, ['Ongoing', 'Completed'], true)
            || ($currentStatus === 'Submitted' && $currentReviewStatus === 'Returned');
        $uploadedPhotos = isset($_FILES['inspection_photos']) && is_array($_FILES['inspection_photos'])
            ? array_values(array_filter(
                inspection_evidence_uploaded_files($_FILES['inspection_photos']),
                static fn(array $file): bool => (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
            ))
            : [];
        $savedPhotos = [];
        $newEvidenceFiles = [];

        if (!$isAjaxRequest) {
            $error = 'Invalid photo upload request.';
        } elseif (!$allowedToEditEvidence) {
            $error = 'This inspection report cannot be changed right now.';
        } elseif (!inspection_evidence_table_exists($conn)) {
            $error = 'Inspection Evidence setup is not ready yet.';
        } elseif (empty($uploadedPhotos)) {
            $error = 'Select at least one photo.';
        } else {
            $countStmt = $conn->prepare(
                "SELECT COUNT(*) AS photo_count
                 FROM site_inspection_evidence
                 WHERE inspection_id = ? AND evidence_type = 'photo'"
            );
            if (!$countStmt) {
                $error = 'Unable to check saved inspection photos.';
            } else {
                $countStmt->bind_param('i', $inspectionId);
                $countStmt->execute();
                $savedCount = (int)($countStmt->get_result()->fetch_assoc()['photo_count'] ?? 0);
                $countStmt->close();
                if ($savedCount + count($uploadedPhotos) > 3) {
                    $error = 'You can save up to 3 inspection photos only.';
                }
            }
        }

        $validatedPhotos = [];
        if ($error === '') {
            foreach ($uploadedPhotos as $uploadedPhoto) {
                $validatedPhoto = inspection_evidence_validate_photo($uploadedPhoto);
                if (($validatedPhoto['error'] ?? '') !== '') {
                    $error = (string)$validatedPhoto['error'];
                    break;
                }
                $validatedPhotos[] = $validatedPhoto;
            }
        }

        if ($error === '') {
            $conn->begin_transaction();
            try {
                $duplicateError = inspection_evidence_locked_photo_check($conn, $inspectionId, $validatedPhotos);
                if ($duplicateError !== '') throw new RuntimeException($duplicateError);
                $insertPhotoStmt = $conn->prepare(
                    "INSERT INTO site_inspection_evidence
                     (inspection_id, evidence_type, file_path, original_name, mime_type, file_size, uploaded_by)
                     VALUES (?, 'photo', ?, ?, ?, ?, ?)"
                );
                if (!$insertPhotoStmt) {
                    throw new RuntimeException('Unable to save inspection photos.');
                }

                foreach ($validatedPhotos as $validatedPhoto) {
                    $storedPhoto = inspection_evidence_store_photo($validatedPhoto, $inspectionId);
                    if (($storedPhoto['error'] ?? '') !== '') {
                        throw new RuntimeException((string)$storedPhoto['error']);
                    }
                    $newEvidenceFiles[] = (string)$storedPhoto['absolute_path'];
                    $fileName = (string)$storedPhoto['file_name'];
                    $originalName = (string)$validatedPhoto['original_name'];
                    $mimeType = (string)$validatedPhoto['mime_type'];
                    $fileSize = (int)$validatedPhoto['file_size'];
                    $insertPhotoStmt->bind_param('isssii', $inspectionId, $fileName, $originalName, $mimeType, $fileSize, $userId);
                    $insertPhotoStmt->execute();
                    $savedPhotos[] = [
                        'id' => (int)$conn->insert_id,
                        'name' => $originalName,
                        'url' => inspection_evidence_public_path($fileName),
                    ];
                }
                $conn->commit();
                $message = count($savedPhotos) === 1 ? 'Photo saved as draft.' : 'Photos saved as draft.';
            } catch (Throwable $exception) {
                $conn->rollback();
                foreach ($newEvidenceFiles as $newEvidenceFile) {
                    if (is_file($newEvidenceFile)) {
                        @unlink($newEvidenceFile);
                    }
                }
                $safePhotoErrors = ['This photo is already added.', 'You can save up to 3 inspection photos only.', 'Unable to check an existing photo. Please contact Admin.', 'Unable to check the selected photo. Please try again.'];
                $error = in_array($exception->getMessage(), $safePhotoErrors, true) ? $exception->getMessage() : 'Unable to save the photo. Please try again.';
            }
        }

        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success' => $error === '',
            'message' => $error !== '' ? $error : $message,
            'inspection_id' => $inspectionId,
            'photos' => $savedPhotos,
        ]);
        exit;
    } elseif ($scheduleResponseAction === 'request_reschedule') {
        $reason = trim((string)($_POST['schedule_response_note'] ?? ''));
        $preferredDate = trim((string)($_POST['schedule_preferred_date'] ?? ''));
        $preferredAt = $preferredDate !== '' ? $preferredDate . ' 00:00:00' : null;
        $reasonWithoutWhitespace = preg_replace('/\s+/u', '', $reason) ?? '';
        if (in_array($currentStatus, ['Ongoing', 'On Hold', 'Completed', 'Submitted'], true) || mb_strlen($reasonWithoutWhitespace, 'UTF-8') < 5) {
            $error = 'Enter a reschedule reason with at least 5 characters before inspection starts.';
        } elseif ($preferredDate === '') {
            $error = 'Choose a preferred new date.';
        } else {
            $scheduleValidation = site_inspection_validate_date($preferredDate);
            if (!$scheduleValidation['valid']) {
                $error = (string)$scheduleValidation['message'];
            }
        }
        if (empty($error)) {
            $preferredDt = $scheduleValidation['datetime'];
            $conn->begin_transaction();
            $transactionCommitted = false;
            try {
                $lock = $conn->prepare(
                    'SELECT status, client_schedule_response, engineer_schedule_response
                     FROM site_inspections WHERE id = ? AND engineer_id = ? LIMIT 1 FOR UPDATE'
                );
                if (!$lock) throw new RuntimeException('Unable to check the inspection schedule.');
                $lock->bind_param('ii', $inspectionId, $userId);
                $lock->execute();
                $currentSchedule = $lock->get_result()->fetch_assoc();
                if (!$currentSchedule
                    || !in_array((string)$currentSchedule['status'], ['Assigned', 'Acknowledged'], true)
                    || (string)$currentSchedule['engineer_schedule_response'] !== 'pending'
                    || (string)$currentSchedule['client_schedule_response'] === 'reschedule_requested') {
                    throw new RuntimeException('This schedule response is already recorded or is waiting for Admin review.');
                }
                if (site_inspection_engineer_has_schedule_on_date($conn, $userId, $preferredDt, $inspectionId, true)) {
                    throw new RuntimeException('You already have an inspection on this date. Choose another date.');
                }

                $update = $conn->prepare("UPDATE site_inspections SET engineer_schedule_response = 'reschedule_requested', engineer_schedule_response_note = ?, engineer_schedule_preferred_at = ?, engineer_schedule_responded_at = NOW(), status = 'Assigned', acknowledged_at = NULL WHERE id = ? AND engineer_id = ? AND engineer_schedule_response = 'pending' AND client_schedule_response <> 'reschedule_requested'");
                if (!$update) throw new RuntimeException('Unable to send the reschedule request.');
                $update->bind_param('ssii', $reason, $preferredAt, $inspectionId, $userId);
                $update->execute();
                if ($update->affected_rows !== 1) {
                    throw new RuntimeException('This schedule response was already updated. Please refresh the page.');
                }
                $conn->commit();
                $transactionCommitted = true;
            } catch (Throwable $exception) {
                if (!$transactionCommitted) {
                    $conn->rollback();
                }
                $safeMessages = [
                    'This schedule response is already recorded or is waiting for Admin review.',
                    'You already have an inspection on this date. Choose another date.',
                    'This schedule response was already updated. Please refresh the page.',
                ];
                $error = in_array($exception->getMessage(), $safeMessages, true)
                    ? $exception->getMessage()
                    : 'Unable to send the reschedule request. Please try again.';
            }
            if ($transactionCommitted) {
                $noticeStmt = $conn->prepare('SELECT si.created_by, si.inquiry_id, si.scheduled_at, s.client_name FROM site_inspections si JOIN service_inquiries s ON s.id = si.inquiry_id WHERE si.id = ? LIMIT 1');
                if ($noticeStmt) {
                    $noticeStmt->bind_param('i', $inspectionId);
                    $noticeStmt->execute();
                    $notice = $noticeStmt->get_result()->fetch_assoc() ?: [];
                    user_notifications_create_if_missing($conn, (int)($notice['created_by'] ?? 0), 'engineer_inspection_reschedule_requested', $inspectionId, 'Engineer Requested Inspection Reschedule', 'Engineer requested a schedule change. Reason: ' . mb_strimwidth($reason, 0, 90, '…'), '/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?open=inquiryModal' . (int)($notice['inquiry_id'] ?? 0) . '&tab=inspection', 'engineer_inspection_reschedule:' . $inspectionId . ':' . hash('sha256', (string)($notice['scheduled_at'] ?? '') . $reason));
                }
                $message = 'Reschedule request sent to Admin.';
            }
        }
    } elseif (in_array($workflowAction, ['hold', 'resume'], true)) {
        $holdReason = trim((string)($_POST['hold_reason'] ?? ''));
        $holdReasonLetterCount = preg_match_all('/\p{L}/u', $holdReason);

        if (!engineer_inspection_schedule_date_is_reached($inspectionState['scheduled_at'] ?? null)) {
            $error = 'This action is available on the scheduled inspection date.';
        } elseif (!site_inspection_hold_columns_ready($conn)) {
            $error = 'On Hold setup is not ready. Please apply the site inspection hold migration first.';
        } elseif (!site_inspection_can_hold($currentStatus, $workflowAction)) {
            $error = 'This inspection cannot be updated right now. Please refresh the page.';
        } elseif ($workflowAction === 'hold' && ($holdReasonLetterCount === false || $holdReasonLetterCount < 5 || mb_strlen($holdReason, 'UTF-8') > 2000)) {
            $error = 'Enter a hold reason with at least 5 letters (maximum 2,000 characters).';
        } elseif (site_inspection_set_hold_state($conn, $inspectionId, $userId, $workflowAction, $holdReason)) {
            audit_log_event(
                $conn,
                $userId,
                $workflowAction === 'hold' ? 'hold_site_inspection' : 'resume_site_inspection',
                'site_inspection',
                $inspectionId,
                ['status' => $currentStatus],
                $workflowAction === 'hold'
                    ? ['status' => 'On Hold', 'hold_reason' => $holdReason]
                    : ['status' => 'Ongoing']
            );
            $message = $workflowAction === 'hold'
                ? 'Inspection put on hold.'
                : 'Inspection resumed.';
        } else {
            $error = 'Inspection status was not changed. Please refresh the page.';
        }

        if ($isAjaxRequest) {
            $freshInspectionState = engineer_get_inspection_state($conn, $inspectionId, $userId);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'success' => $error === '',
                'message' => $error !== '' ? $error : $message,
                'status' => $error === '' ? (string)($freshInspectionState['status'] ?? '') : 'error',
                'inspection_id' => $inspectionId,
            ]);
            exit;
        }
    } elseif ($workflowAction !== '') {
        $targetStatus = $workflowTargets[$workflowAction] ?? '';
        $savedStatus = $currentStatus;

        if ($workflowAction === 'start' && !engineer_inspection_schedule_date_is_reached($inspectionState['scheduled_at'] ?? null)) {
            $error = 'You can start this inspection on ' . site_inspection_format_date($inspectionState['scheduled_at'] ?? null) . '.';
        } elseif ($targetStatus === '' || !site_inspection_can_transition($currentStatus, $targetStatus)) {
            $error = 'Invalid inspection status change. Please refresh the page.';
        } elseif ($workflowAction === 'start' && (string)($inspectionState['client_schedule_response'] ?? '') === 'reschedule_requested') {
            $error = 'A schedule change has been requested. Wait for Admin to resolve the schedule before starting the inspection.';
        } elseif ($workflowAction === 'start' && (string)($inspectionState['engineer_schedule_response'] ?? '') === 'reschedule_requested') {
            $error = 'A schedule change has been requested. Wait for Admin to resolve the schedule before starting the inspection.';
        } elseif ($workflowAction === 'complete') {
            $savedReportError = engineer_inspection_saved_report_error(
                $conn,
                $inspectionId,
                (string)($inspectionState['engineer_findings'] ?? '')
            );

            if ($savedReportError !== '') {
                $error = $savedReportError;
            } else {
                $conn->begin_transaction();
                try {
                    if (!site_inspection_transition($conn, $inspectionId, $userId, 'Ongoing', 'Completed')
                        || !site_inspection_transition($conn, $inspectionId, $userId, 'Completed', 'Submitted')) {
                        throw new RuntimeException('Unable to finalize the inspection costing.');
                    }

                    $resetReview = $conn->prepare(
                        "UPDATE site_inspections
                         SET admin_review_status = 'Pending'
                         WHERE id = ? AND engineer_id = ? AND status = 'Submitted'"
                    );
                    if (!$resetReview) {
                        throw new RuntimeException('Unable to prepare the Admin review.');
                    }
                    $resetReview->bind_param('ii', $inspectionId, $userId);
                    $resetReview->execute();
                    $resetReview->close();

                    audit_log_event(
                        $conn,
                        $userId,
                        'submit_site_inspection_report',
                        'site_inspection',
                        $inspectionId,
                        ['status' => 'Ongoing', 'admin_review_status' => $currentReviewStatus],
                        ['status' => 'Submitted', 'admin_review_status' => 'Pending']
                    );
                    $conn->commit();
                    try {
                        engineer_notify_admin_report_submitted($conn, $inspectionId, (string)($_SESSION['name'] ?? 'Engineer'));
                    } catch (Throwable $notificationError) {
                        error_log('Inspection report Admin notification failed: ' . $notificationError->getMessage());
                    }
                    $message = 'Inspection report submitted to Admin for review.';
                    $savedStatus = 'Submitted';
                } catch (Throwable $exception) {
                    $conn->rollback();
                    $error = 'Unable to complete and submit the inspection. Please try again.';
                }
            }
        } elseif ($workflowAction === 'start') {
            // Bagong start ito. Alisin lang ang lumang hindi pa na-submit na cost draft.
            $conn->begin_transaction();
            try {
                $clearDraftItems = $conn->prepare(
                    'DELETE FROM site_inspection_cost_items WHERE inspection_id = ?'
                );
                if (!$clearDraftItems) {
                    throw new RuntimeException('Unable to reset the old cost draft.');
                }
                $clearDraftItems->bind_param('i', $inspectionId);
                $clearDraftItems->execute();
                $clearDraftItems->close();

                if (!site_inspection_transition($conn, $inspectionId, $userId, $currentStatus, $targetStatus)) {
                    throw new RuntimeException('Unable to start the inspection.');
                }

                $conn->commit();
                $message = 'Site inspection started.';
                $savedStatus = $targetStatus;
            } catch (Throwable $exception) {
                $conn->rollback();
                $error = 'Unable to start the inspection. Please try again.';
            }
        } elseif (site_inspection_transition($conn, $inspectionId, $userId, $currentStatus, $targetStatus)) {
            $message = match ($targetStatus) {
                'Ongoing' => 'Site inspection started.',
                'Completed' => 'Inspection marked as completed.',
                default => 'Inspection status updated.',
            };
            $savedStatus = $targetStatus;
        } else {
            $error = 'Inspection status was not changed. Please refresh the page.';
        }

        if ($isAjaxRequest) {
            $freshInspectionState = $inspectionId > 0
                ? engineer_get_inspection_state($conn, $inspectionId, $userId)
                : [];
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'success' => $error === '',
                'message' => $error !== '' ? $error : $message,
                'status' => $error === '' ? (string)($freshInspectionState['status'] ?? $targetStatus) : 'error',
                'timestamps' => [
                    'Assigned' => site_inspection_format_datetime($freshInspectionState['created_at'] ?? null),
                    'Ongoing' => site_inspection_format_datetime($freshInspectionState['started_at'] ?? null),
                    'Completed' => site_inspection_format_datetime($freshInspectionState['completed_at'] ?? null),
                    'Submitted' => site_inspection_format_datetime($freshInspectionState['submitted_at'] ?? null),
                ],
                'inspection_id' => $inspectionId,
            ]);
            exit;
        }
    } elseif (!in_array($costingAction, ['save_draft', 'submit_to_admin'], true)) {
        $error = 'Invalid costing action.';
    } elseif ($currentStatus === 'Submitted') {
        $error = 'This inspection was already submitted to Admin.';
    } elseif (!in_array($currentStatus, ['Ongoing', 'Completed'], true)) {
        $error = 'Start the inspection before saving findings or estimated costs.';
    } else {
        $itemTypes = $_POST['item_type'] ?? [];
        $inventoryIds = $_POST['inventory_id'] ?? [];
        $materialIds = $_POST['material_id'] ?? [];
        $itemNames = $_POST['item_name'] ?? [];
        $nonStockChoices = $_POST['non_stock_choice'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $units = $_POST['unit'] ?? [];
        $unitCosts = $_POST['unit_cost'] ?? [];
        $notes = $_POST['notes'] ?? [];
        $directCosts = is_array($_POST['direct_cost'] ?? null) ? $_POST['direct_cost'] : [];
        $assetRequirementIds = $_POST['asset_requirement_asset_id'] ?? [];
        $assetRequirementQuantities = $_POST['asset_requirement_quantity'] ?? [];
        $assetRequirementNotes = $_POST['asset_requirement_notes'] ?? [];
        $engineerFindings = trim((string)($_POST['engineer_findings'] ?? ''));
        $engineerFindingsLength = function_exists('mb_strlen')
            ? mb_strlen($engineerFindings, 'UTF-8')
            : strlen($engineerFindings);
        $riskNotes = trim((string)($_POST['risk_notes'] ?? ''));
        $clientRequests = trim((string)($_POST['client_requests'] ?? ''));
        $driveLinkInput = trim((string)($_POST['inspection_drive_url'] ?? ''));
        $driveLink = inspection_evidence_drive_url($driveLinkInput);
        $photoUploads = isset($_FILES['inspection_photos']) && is_array($_FILES['inspection_photos'])
            ? array_values(array_filter(
                inspection_evidence_uploaded_files($_FILES['inspection_photos']),
                static fn(array $file): bool => (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
            ))
            : [];
        $preparedPhotos = [];
        $currentDriveLink = '';
        $savedPhotoCount = 0;
        $hasEvidenceChange = false;
        $rows = [];
        $grandTotal = 0.0;
        $seenStockMaterialIds = [];
        $seenNonStockMaterialNames = [];
        $assetRequirements = [];
        $selectedAssetIds = [];
        $activeMaterialsByName = [];
        foreach (material_stock_fetch_active_materials($conn) as $activeMaterial) {
            $identity = engineer_inspection_material_name_identity((string)($activeMaterial['material_name'] ?? ''));
            if ($identity !== '' && !isset($activeMaterialsByName[$identity])) {
                $activeMaterialsByName[$identity] = $activeMaterial;
            }
        }

        foreach ($itemNames as $index => $rawName) {
            $itemName = trim((string)$rawName);
            $rawQuantityText = trim((string)($quantities[$index] ?? ''));
            $rawUnitCostText = str_replace(',', '', trim((string)($unitCosts[$index] ?? '')));
            if (preg_match('/^\.\d+$/', $rawQuantityText)) {
                $rawQuantityText = '0' . $rawQuantityText;
            }
            if (preg_match('/^\.\d+$/', $rawUnitCostText)) {
                $rawUnitCostText = '0' . $rawUnitCostText;
            }
            $unit = trim((string)($units[$index] ?? 'unit'));
            $quantity = (float)($quantities[$index] ?? 0);
            $unitCost = (float)($unitCosts[$index] ?? 0);
            $itemType = inquiry_quote_normalize_item_type((string)($itemTypes[$index] ?? ''));
            $inventoryId = (int)($inventoryIds[$index] ?? 0);
            $materialId = (int)($materialIds[$index] ?? 0);
            $itemNotes = trim((string)($notes[$index] ?? ''));
            $nonStockChoice = trim((string)($nonStockChoices[$index] ?? ''));

            if ($itemType === '') {
                $error = 'Please select a valid cost type.';
                break;
            }
            if ($itemType !== 'material') {
                $error = 'Detailed costing rows are only for materials.';
                break;
            }

            // Huwag bilangin ang default na blank row bilang draft item.
            if ($itemName === ''
                && $materialId <= 0
                && $rawUnitCostText === ''
                && $itemNotes === ''
                && in_array($rawQuantityText, ['', '1'], true)) {
                continue;
            }

            if (!in_array($unit, ['unit', 'pc', 'pcs', 'roll', 'box', 'pack', 'set', 'lot', 'bundle', 'sheet', 'pair', 'tube', 'meter', 'kg', 'liter'], true)) {
                $error = 'Please select a valid quantity unit.';
                break;
            }

            if (!engineer_inspection_valid_quantity($rawQuantityText, $unit)) {
                $error = engineer_inspection_is_whole_count_unit($unit)
                    ? 'Quantity must be a whole number greater than 0 for ' . $unit . '.'
                    : 'Quantity must be greater than 0 with up to 2 decimal places.';
                break;
            }

            $draftCostIsValid = $costingAction === 'save_draft'
                && ($rawUnitCostText === '' || preg_match('/^(?:0|[1-9]\d*)(?:\.\d{1,2})?$/', $rawUnitCostText) === 1);
            if (!$draftCostIsValid && !engineer_inspection_valid_unit_cost($rawUnitCostText)) {
                $error = 'Unit cost must be greater than 0.';
                break;
            }

            if ($itemName === '') {
                $error = 'Please complete item name and quantity.';
                break;
            }

            if ($unit === '') {
                $error = 'Please select a quantity unit.';
                break;
            }

            if ($materialId > 0) {
                $linkedMaterial = engineer_inspection_fetch_active_material($conn, $materialId);
                if (!$linkedMaterial) {
                    $error = 'Selected material is no longer available. Please choose again.';
                    break;
                }

                $itemName = trim((string)$linkedMaterial['material_name']);
                $unit = trim((string)$linkedMaterial['unit']);
            } else {
                $itemName = preg_replace('/\s+/u', ' ', $itemName) ?? $itemName;
                if (!engineer_inspection_valid_manual_material_name($itemName)) {
                    $error = 'Enter a clear material name with 2 to 100 characters and at least one letter.';
                    break;
                }

                $matchingMaterial = $activeMaterialsByName[engineer_inspection_material_name_identity($itemName)] ?? null;
                if ($matchingMaterial) {
                    if ($nonStockChoice !== 'keep') {
                        $error = 'Choose Use from stock or Keep as Non-stock.';
                        break;
                    }
                }

            }

            $materialIdentity = engineer_inspection_material_name_identity($itemName);
            if ($materialId > 0) {
                if (isset($seenStockMaterialIds[$materialId])) {
                    $error = 'Duplicate material row. Update the existing row instead.';
                    break;
                }
                $seenStockMaterialIds[$materialId] = true;
            } elseif ($materialIdentity !== '') {
                if (isset($seenNonStockMaterialNames[$materialIdentity])) {
                    $error = 'Duplicate material row. Update the existing row instead.';
                    break;
                }
                $seenNonStockMaterialNames[$materialIdentity] = true;
            }

            $lineTotal = $quantity * $unitCost;
            $grandTotal += $lineTotal;

            $rows[] = [
                'item_type' => $itemType,
                'inventory_id' => $inventoryId > 0 ? $inventoryId : null,
                'material_id' => $materialId > 0 ? $materialId : null,
                'item_name' => $itemName,
                'quantity' => $quantity,
                'unit' => $unit,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
                'notes' => $itemNotes,
            ];
        }

        $directCostTypes = inquiry_quote_item_type_options();
        unset($directCostTypes['material']);
        if ($error === '') {
            foreach ($directCostTypes as $directType => $directLabel) {
                $rawAmount = str_replace(',', '', trim((string)($directCosts[$directType] ?? '')));
                if (preg_match('/^\.\d+$/', $rawAmount)) {
                    $rawAmount = '0' . $rawAmount;
                }

                // Ang blank o zero ay valid dahil puwedeng walang gastos sa category.
                if ($rawAmount === '' || (preg_match('/^(?:0|0\.0{1,2})$/', $rawAmount) === 1)) {
                    continue;
                }
                if (!engineer_inspection_valid_unit_cost($rawAmount)) {
                    $error = $directLabel . ' must be 0 or a valid amount with up to 2 decimal places.';
                    break;
                }

                $directAmount = (float)$rawAmount;
                $grandTotal += $directAmount;
                $rows[] = [
                    'item_type' => $directType,
                    'inventory_id' => null,
                    'material_id' => null,
                    'item_name' => $directLabel,
                    'quantity' => 1.0,
                    'unit' => 'lot',
                    'unit_cost' => $directAmount,
                    'line_total' => $directAmount,
                    'notes' => '',
                ];
            }
        }

        foreach ($assetRequirementIds as $index => $rawAssetId) {
            $assetId = (int)$rawAssetId;
            $quantityText = trim((string)($assetRequirementQuantities[$index] ?? ''));
            $requirementNotes = trim((string)($assetRequirementNotes[$index] ?? ''));

            if ($assetId <= 0 && $quantityText === '' && $requirementNotes === '') {
                continue;
            }

            if ($assetId <= 0) {
                $error = 'Please select an asset requirement.';
                break;
            }

            if (isset($selectedAssetIds[$assetId])) {
                $error = 'Each asset can be added only once. Update its quantity instead.';
                break;
            }

            if (preg_match('/^[1-9]\d*$/', $quantityText) !== 1) {
                $error = 'Asset requirement quantity must be a whole number greater than 0.';
                break;
            }

            $asset = engineer_inspection_fetch_active_asset($conn, $assetId);
            if (!$asset) {
                $error = 'Selected asset is no longer available. Please choose again.';
                break;
            }

            $selectedAssetIds[$assetId] = true;
            $assetRequirements[] = [
                'asset_id' => $assetId,
                'quantity_required' => (int)$quantityText,
                'notes' => $requirementNotes,
            ];
        }

        if ($error === '' && $engineerFindingsLength > 1000) {
            $error = 'Engineer Findings must not exceed 1,000 characters.';
        }

        if ($error === '' && $costingAction === 'submit_to_admin' && empty($rows)) {
            $error = 'Please add at least one costing item.';
        }

        if ($error === '' && !engineer_inspection_asset_requirements_table_exists($conn)) {
            $error = 'Asset Requirements setup is not ready yet. Please apply the required database migration.';
        }

        if ($error === '' && !inspection_evidence_table_exists($conn)) {
            $error = 'Inspection Evidence setup is not ready yet. Please apply the required database migration.';
        }

        if ($error === '' && $driveLinkInput !== '' && $driveLink === null) {
            $error = 'Enter a valid https://drive.google.com file or folder link.';
        }

        if ($error === '') {
            $evidenceStmt = $conn->prepare(
                "SELECT evidence_type, external_url
                 FROM site_inspection_evidence
                 WHERE inspection_id = ?"
            );
            if (!$evidenceStmt) {
                $error = 'Unable to check saved inspection evidence.';
            } else {
                $evidenceStmt->bind_param('i', $inspectionId);
                $evidenceStmt->execute();
                foreach ($evidenceStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $savedEvidence) {
                    if (($savedEvidence['evidence_type'] ?? '') === 'photo') {
                        $savedPhotoCount++;
                    } elseif (($savedEvidence['evidence_type'] ?? '') === 'google_drive') {
                        $currentDriveLink = trim((string)($savedEvidence['external_url'] ?? ''));
                    }
                }
                $evidenceStmt->close();
            }
        }

        if ($error === '' && $savedPhotoCount + count($photoUploads) > 3) {
            $error = 'You can save up to 3 inspection photos only.';
        }

        if ($error === '') {
            foreach ($photoUploads as $photoUpload) {
                $validatedPhoto = inspection_evidence_validate_photo($photoUpload);
                if (($validatedPhoto['error'] ?? '') !== '') {
                    $error = (string)$validatedPhoto['error'];
                    break;
                }
                $preparedPhotos[] = $validatedPhoto;
            }
        }

        if ($error === '') {
            $hasEvidenceChange = !empty($preparedPhotos) || $currentDriveLink !== ($driveLink ?? '');
        }

        if ($error === '' && $costingAction === 'submit_to_admin') {
            if (!engineer_inspection_has_meaningful_findings($engineerFindings)) {
                $error = 'Engineer Findings must be 10 to 1,000 characters.';
            } elseif ($grandTotal <= 0) {
                $error = 'Total costing must be greater than 0 before submitting.';
            } elseif (!site_inspection_costing_versions_ready($conn)) {
                $error = 'Costing version setup is not ready. Apply the required database migration.';
            } elseif ($currentReviewStatus === 'Returned'
                && !$hasEvidenceChange
                && engineer_inspection_matches_latest_submitted_version(
                    $conn,
                    $inspectionId,
                    $rows,
                    $engineerFindings,
                    $riskNotes,
                    $clientRequests
                )) {
                $error = 'Change the returned report, costing, or evidence before resubmitting to Admin.';
            }
        }

        if ($error === '' && $costingAction === 'save_draft'
            && !$hasEvidenceChange
            && engineer_inspection_draft_is_unchanged($conn, $inspectionId, $rows, $assetRequirements, $engineerFindings, $riskNotes, $clientRequests)) {
            $message = 'No draft changes to save.';
        }

        if ($error === '' && $message === '') {
            $newEvidenceFiles = [];
            $conn->begin_transaction();

            try {
                $duplicateError = inspection_evidence_locked_photo_check($conn, $inspectionId, $preparedPhotos);
                if ($duplicateError !== '') throw new RuntimeException($duplicateError);
                $deleteStmt = $conn->prepare('DELETE FROM site_inspection_cost_items WHERE inspection_id = ?');
                if (!$deleteStmt) {
                    throw new RuntimeException('Failed to prepare old costing cleanup.');
                }
                $deleteStmt->bind_param('i', $inspectionId);
                $deleteStmt->execute();

                $insertStmt = $conn->prepare(
                    'INSERT INTO site_inspection_cost_items
                     (inspection_id, item_type, inventory_id, material_id, item_name, quantity, unit, unit_cost, line_total, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                if (!$insertStmt) {
                    throw new RuntimeException('Failed to prepare costing save.');
                }

                foreach ($rows as $row) {
                    $itemType = $row['item_type'];
                    $inventoryId = $row['inventory_id'];
                    $materialId = $row['material_id'];
                    $itemName = $row['item_name'];
                    $quantity = $row['quantity'];
                    $unit = $row['unit'];
                    $unitCost = $row['unit_cost'];
                    $lineTotal = $row['line_total'];
                    $itemNotes = $row['notes'];
                    $insertStmt->bind_param(
                        'isiisdsdds',
                        $inspectionId,
                        $itemType,
                        $inventoryId,
                        $materialId,
                        $itemName,
                        $quantity,
                        $unit,
                        $unitCost,
                        $lineTotal,
                        $itemNotes
                    );
                    $insertStmt->execute();
                }

                $deleteAssetRequirementsStmt = $conn->prepare(
                    'DELETE FROM site_inspection_asset_requirements WHERE inspection_id = ?'
                );
                if (!$deleteAssetRequirementsStmt) {
                    throw new RuntimeException('Failed to prepare old asset requirements cleanup.');
                }
                $deleteAssetRequirementsStmt->bind_param('i', $inspectionId);
                $deleteAssetRequirementsStmt->execute();

                $insertAssetRequirementStmt = $conn->prepare(
                    'INSERT INTO site_inspection_asset_requirements
                     (inspection_id, asset_id, quantity_required, notes)
                     VALUES (?, ?, ?, ?)'
                );
                if (!$insertAssetRequirementStmt) {
                    throw new RuntimeException('Failed to prepare asset requirements save.');
                }

                foreach ($assetRequirements as $assetRequirement) {
                    $assetId = $assetRequirement['asset_id'];
                    $quantityRequired = $assetRequirement['quantity_required'];
                    $requirementNotes = $assetRequirement['notes'];
                    $insertAssetRequirementStmt->bind_param(
                        'iiis',
                        $inspectionId,
                        $assetId,
                        $quantityRequired,
                        $requirementNotes
                    );
                    $insertAssetRequirementStmt->execute();
                }

                $notesStmt = $conn->prepare(
                    'UPDATE site_inspections
                     SET engineer_findings = ?, risk_notes = ?, client_requests = ?
                     WHERE id = ? AND engineer_id = ?'
                );
                if (!$notesStmt) {
                    throw new RuntimeException('Failed to prepare engineer notes save.');
                }
                $notesStmt->bind_param('sssii', $engineerFindings, $riskNotes, $clientRequests, $inspectionId, $userId);
                $notesStmt->execute();

                $deleteDriveStmt = $conn->prepare(
                    "DELETE FROM site_inspection_evidence
                     WHERE inspection_id = ? AND evidence_type = 'google_drive'"
                );
                if (!$deleteDriveStmt) {
                    throw new RuntimeException('Failed to prepare Google Drive evidence save.');
                }
                $deleteDriveStmt->bind_param('i', $inspectionId);
                $deleteDriveStmt->execute();

                if ($driveLink !== null) {
                    $insertDriveStmt = $conn->prepare(
                        "INSERT INTO site_inspection_evidence
                         (inspection_id, evidence_type, external_url, uploaded_by)
                         VALUES (?, 'google_drive', ?, ?)"
                    );
                    if (!$insertDriveStmt) {
                        throw new RuntimeException('Failed to prepare Google Drive evidence insert.');
                    }
                    $insertDriveStmt->bind_param('isi', $inspectionId, $driveLink, $userId);
                    $insertDriveStmt->execute();
                }

                if (!empty($preparedPhotos)) {
                    $insertPhotoStmt = $conn->prepare(
                        "INSERT INTO site_inspection_evidence
                         (inspection_id, evidence_type, file_path, original_name, mime_type, file_size, uploaded_by)
                         VALUES (?, 'photo', ?, ?, ?, ?, ?)"
                    );
                    if (!$insertPhotoStmt) {
                        throw new RuntimeException('Failed to prepare inspection photo insert.');
                    }

                    foreach ($preparedPhotos as $preparedPhoto) {
                        $storedPhoto = inspection_evidence_store_photo($preparedPhoto, $inspectionId);
                        if (($storedPhoto['error'] ?? '') !== '') {
                            throw new RuntimeException((string)$storedPhoto['error']);
                        }
                        $newEvidenceFiles[] = (string)$storedPhoto['absolute_path'];
                        $fileName = (string)$storedPhoto['file_name'];
                        $originalName = (string)$preparedPhoto['original_name'];
                        $mimeType = (string)$preparedPhoto['mime_type'];
                        $fileSize = (int)$preparedPhoto['file_size'];
                        $insertPhotoStmt->bind_param(
                            'isssii',
                            $inspectionId,
                            $fileName,
                            $originalName,
                            $mimeType,
                            $fileSize,
                            $userId
                        );
                        $insertPhotoStmt->execute();
                    }
                }

                if ($costingAction === 'submit_to_admin') {
                    if ($currentStatus === 'Ongoing'
                        && !site_inspection_transition($conn, $inspectionId, $userId, 'Ongoing', 'Completed')) {
                        throw new RuntimeException('Failed to complete the inspection status.');
                    }
                    if (!site_inspection_transition($conn, $inspectionId, $userId, 'Completed', 'Submitted')) {
                        throw new RuntimeException('Failed to submit the inspection status.');
                    }
                }

                if ($costingAction === 'submit_to_admin') {
                    $resetReview = $conn->prepare(
                        "UPDATE site_inspections
                         SET admin_review_status = 'Pending'
                         WHERE id = ? AND engineer_id = ? AND status = 'Submitted'"
                    );
                    if (!$resetReview) {
                        throw new RuntimeException('Failed to reset the Admin review status.');
                    }
                    $resetReview->bind_param('ii', $inspectionId, $userId);
                    $resetReview->execute();

                    $submittedVersionNo = site_inspection_create_costing_version($conn, $inspectionId, $userId);

                    audit_log_event(
                        $conn,
                        $userId,
                        $currentReviewStatus === 'Returned'
                            ? 'resubmit_site_inspection_report'
                            : 'submit_site_inspection_report',
                        'site_inspection',
                        $inspectionId,
                        [
                            'status' => $currentStatus,
                            'admin_review_status' => $currentReviewStatus,
                            'submitted_at' => $inspectionState['submitted_at'] ?? null,
                        ],
                        [
                            'status' => 'Submitted',
                            'admin_review_status' => 'Pending',
                            'costing_version' => $submittedVersionNo,
                        ]
                    );
                }

                $conn->commit();
                $message = $costingAction === 'submit_to_admin'
                    ? ($currentReviewStatus === 'Returned'
                        ? 'Updated inspection report resubmitted to Admin for review.'
                        : 'Inspection report submitted to Admin for review.')
                    : 'Inspection draft saved.';
                if ($costingAction === 'submit_to_admin') {
                    try {
                        engineer_notify_admin_report_submitted($conn, $inspectionId, (string)($_SESSION['name'] ?? 'Engineer'));
                    } catch (Throwable $notificationError) {
                        error_log('Inspection costing Admin notification failed: ' . $notificationError->getMessage());
                    }
                }
            } catch (Throwable $exception) {
                $conn->rollback();
                foreach ($newEvidenceFiles as $newEvidenceFile) {
                    if (is_file($newEvidenceFile)) {
                        @unlink($newEvidenceFile);
                    }
                }
                $safePhotoErrors = ['This photo is already added.', 'You can save up to 3 inspection photos only.', 'Unable to check an existing photo. Please contact Admin.', 'Unable to check the selected photo. Please try again.'];
                $error = in_array($exception->getMessage(), $safePhotoErrors, true) ? $exception->getMessage() : 'Failed to save costing.';
            }
        }
    }

    if ($isAjaxRequest && $workflowAction === '' && $scheduleResponseAction === '') {
        $freshInspectionState = $inspectionId > 0
            ? engineer_get_inspection_state($conn, $inspectionId, $userId)
            : [];
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'success' => $error === '',
            'message' => $error !== '' ? $error : $message,
            'status' => $error === '' ? (string)($freshInspectionState['status'] ?? $currentStatus) : 'error',
            'inspection_id' => $inspectionId,
        ]);
        exit;
    }

    // Pag successful ang normal Save Draft, balik agad sa list para pareho ang flow.
    if (!$isAjaxRequest
        && $workflowAction === ''
        && $scheduleResponseAction === ''
        && $costingAction === 'save_draft'
        && $error === '') {
        header('Location: /codesamplecaps/ENGINEER/dashboards/site_inspections.php?draft_saved=1');
        exit;
    }
}

$materialOptions = material_stock_fetch_active_materials($conn);
$assetRequirementOptions = [];
$assetRequirementsByInspection = [];
$assetRequirementsReady = engineer_inspection_asset_requirements_table_exists($conn);
// Nakatago muna habang hinihintay kung sino ang hahawak ng company assets.
$showCompanyAssetRequirements = false;

if ($assetRequirementsReady) {
    $assetOptionsResult = $conn->query(
        "SELECT a.id, a.asset_name,
                CASE
                    WHEN COALESCE(unit_totals.total_units, 0) > 0 THEN COALESCE(unit_totals.available_units, 0)
                    ELSE COALESCE(i.quantity, 0)
                END AS available_quantity
         FROM assets a
         INNER JOIN inventory i ON i.asset_id = a.id
         LEFT JOIN (
            SELECT inventory_id,
                   COUNT(*) AS total_units,
                   SUM(CASE WHEN status = 'available' THEN 1 ELSE 0 END) AS available_units
            FROM asset_units
            WHERE status <> 'archived'
            GROUP BY inventory_id
         ) unit_totals ON unit_totals.inventory_id = i.id
         WHERE a.deleted_at IS NULL
         ORDER BY a.asset_name ASC, a.id ASC"
    );
    $assetRequirementOptions = $assetOptionsResult instanceof mysqli_result
        ? $assetOptionsResult->fetch_all(MYSQLI_ASSOC)
        : [];

    $assetRequirementsResult = $conn->query(
        'SELECT inspection_id, asset_id, quantity_required, notes
         FROM site_inspection_asset_requirements
         ORDER BY id ASC'
    );
    foreach ($assetRequirementsResult?->fetch_all(MYSQLI_ASSOC) ?: [] as $assetRequirement) {
        $assetRequirementsByInspection[(int)$assetRequirement['inspection_id']][] = $assetRequirement;
    }
}

$inspections = [];
$unreadInspectionNotificationIds = [];
if ($userId > 0 && user_notifications_table_exists($conn)) {
    $unreadInspectionStmt = $conn->prepare(
        "SELECT reference_id, MAX(id) AS notification_id
         FROM user_notifications
         WHERE user_id = ?
           AND read_at IS NULL
           AND type IN ('site_inspection_assignment', 'site_inspection_schedule_updated')
         GROUP BY reference_id"
    );
    if ($unreadInspectionStmt) {
        $unreadInspectionStmt->bind_param('i', $userId);
        $unreadInspectionStmt->execute();
        foreach ($unreadInspectionStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $unreadInspectionNotification) {
            $unreadInspectionNotificationIds[(int)$unreadInspectionNotification['reference_id']]
                = (int)$unreadInspectionNotification['notification_id'];
        }
        $unreadInspectionStmt->close();
    }
}
$inspectionHoldSelect = site_inspection_hold_columns_ready($conn)
    ? 'si.hold_reason, si.held_at, si.resumed_at,'
    : 'NULL AS hold_reason, NULL AS held_at, NULL AS resumed_at,';
$estimatedBudgetSelect = inquiry_budget_column_exists($conn)
    ? 's.estimated_budget,'
    : 'NULL AS estimated_budget,';
$stmt = $conn->prepare(
    "SELECT
        si.id,
        si.inquiry_id,
        si.scheduled_at,
        si.site_notes,
        si.status,
        si.client_schedule_response,
        si.engineer_schedule_response,
        si.engineer_schedule_response_note,
        si.engineer_schedule_preferred_at,
        si.acknowledged_at,
        si.started_at,
        {$inspectionHoldSelect}
        si.completed_at,
        si.submitted_at,
        si.admin_review_status,
        si.admin_remarks,
        si.admin_reviewed_at,
        si.engineer_findings,
        si.risk_notes,
        si.client_requests,
        si.created_at,
        s.client_name,
        s.company_name,
        s.email,
        s.contact_no,
        s.site_address,
        s.barangay,
        s.city_municipality,
        s.province,
        s.service_category,
        {$estimatedBudgetSelect}
        s.description
     FROM site_inspections si
     INNER JOIN service_inquiries s ON s.id = si.inquiry_id
     WHERE si.engineer_id = ?
       AND s.archived_at IS NULL
     ORDER BY si.scheduled_at ASC, si.id DESC"
);
if ($stmt) {
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $row['complete_site_address'] = engineer_inspection_complete_site_address($row);
        $inspections[] = $row;
    }
}

usort($inspections, static function (array $left, array $right): int {
    $dateOrder = (strtotime((string)($right['scheduled_at'] ?? '')) ?: 0)
        <=> (strtotime((string)($left['scheduled_at'] ?? '')) ?: 0);
    return $dateOrder ?: (site_inspection_list_priority($left) <=> site_inspection_list_priority($right));
});

if ($requestedInspectionId !== false && $error === '') {
    $requestedInspectionFound = false;
    foreach ($inspections as $inspection) {
        if ((int)$inspection['id'] === (int)$requestedInspectionId) {
            $requestedInspectionFound = true;
            break;
        }
    }
    if (!$requestedInspectionFound) {
        $error = 'Inspection not found or not assigned to you.';
    } elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
        user_notifications_mark_inspection_overdue_read($conn, $userId, (int)$requestedInspectionId);
    }
}

$costItemsByInspection = [];
$costResult = $conn->query('SELECT * FROM site_inspection_cost_items ORDER BY id ASC');
if ($costResult) {
    while ($item = $costResult->fetch_assoc()) {
        $costItemsByInspection[(int)$item['inspection_id']][] = $item;
    }
}

$evidenceByInspection = [];
if (inspection_evidence_table_exists($conn)) {
    $evidenceResult = $conn->query(
        'SELECT id, inspection_id, evidence_type, file_path, original_name, mime_type, file_size, external_url
         FROM site_inspection_evidence
         ORDER BY id ASC'
    );
    foreach ($evidenceResult?->fetch_all(MYSQLI_ASSOC) ?: [] as $evidence) {
        $evidenceByInspection[(int)$evidence['inspection_id']][] = $evidence;
    }
}

$csrfToken = engineer_inspection_csrf_token();
$inspectionFilterLabels = [
    'all' => 'All',
    'assigned' => 'Assigned',
    'ongoing' => 'Ongoing',
    'waiting' => 'Waiting for Admin',
    'approved' => 'Costing Approved',
    'returned' => 'Returned',
];
$inspectionFilterCounts = array_fill_keys(array_keys($inspectionFilterLabels), 0);
foreach ($inspections as $filterInspection) {
    $inspectionFilterCounts['all']++;
    if (in_array(($filterInspection['status'] ?? ''), ['Assigned', 'Acknowledged'], true)) {
        $inspectionFilterCounts['assigned']++;
    } elseif (($filterInspection['status'] ?? '') === 'Ongoing') {
        $inspectionFilterCounts['ongoing']++;
    } elseif (($filterInspection['status'] ?? '') === 'Submitted') {
        $reviewStatus = (string)($filterInspection['admin_review_status'] ?? 'Pending');
        if ($reviewStatus === 'Approved') {
            $inspectionFilterCounts['approved']++;
        } elseif ($reviewStatus === 'Returned') {
            $inspectionFilterCounts['returned']++;
        } else {
            $inspectionFilterCounts['waiting']++;
        }
    } elseif (($filterInspection['admin_review_status'] ?? '') === 'Returned') {
        $inspectionFilterCounts['returned']++;
    }
}
$requestedInspectionId = max(0, (int)($_GET['inspection_id'] ?? 0));
$hasRequestedInspection = $requestedInspectionId > 0 && array_filter(
    $inspections,
    static fn(array $inspection): bool => (int)($inspection['id'] ?? 0) === $requestedInspectionId
) !== [];
$engineerPageTitle = 'Site Inspections - Engineer';
$engineerCssFiles = [
    '/codesamplecaps/ENGINEER/css/site-inspections.css?v=' . rawurlencode((string)(filemtime(__DIR__ . '/../css/site-inspections.css') ?: 1)),
    '/codesamplecaps/SHARED/dropdown/css/filter-menu.css?v=20261130-1',
    '/codesamplecaps/SHARED/material-notes/css/material-notes.css?v=20261124-1',
    '/codesamplecaps/SHARED/admin_ui/css/surfaces.css?v=20261203-1',
    '/codesamplecaps/SHARED/list-controls/css/list-controls.css?v=20261130-1',
    '/codesamplecaps/SHARED/material-suggestions/css/material-suggestions.css?v=20261124-13',
    '/codesamplecaps/SHARED/material-row/css/material-row.css?v=' . rawurlencode((string)(filemtime(__DIR__ . '/../../SHARED/material-row/css/material-row.css') ?: 1)),
    '/codesamplecaps/SHARED/action-loading/css/action-loading.css?v=20261103-2',
    '/codesamplecaps/SHARED/modal/css/modal-scroll-lock.css?v=20261120-1',
    '/codesamplecaps/SHARED/inspection-evidence/css/lightbox.css?v=20261216-1',
    '/codesamplecaps/SHARED/toast/css/toast.css',
];
require __DIR__ . '/../layout/header.php';
?>
<?php include __DIR__ . '/../../SHARED/sidebar/php/sidebar.php'; ?>
<main class="main-content shared-page-surface<?php echo $hasRequestedInspection ? ' inspection-details-main' : ''; ?>">
    <?php
    include __DIR__ . '/../includes/header.php';
    ?>

    <div class="inspection-shell shared-page-container<?php echo $hasRequestedInspection ? ' has-inspection-details' : ''; ?>">
        <div class="inspection-toolbar">
            <h1 class="shared-list-title" id="inspectionPageTitle">Site Inspections</h1>
            <div class="shared-list-controls" data-shared-list-controls>
                <div class="shared-list-search-field">
                    <input type="search" placeholder="Search client, service, or location" aria-label="Search site inspections" data-shared-list-search>
                    <button type="button" class="shared-list-search-clear" data-shared-list-clear aria-label="Clear inspection search" hidden>&times;</button>
                    <span class="shared-list-search-icon" aria-hidden="true"></span>
                </div>
            </div>
            <div class="inspection-filters" data-single-dropdown-group>
              <details class="inquiry-filter-menu" data-single-dropdown>
                <summary><span class="inquiry-filter-menu__icon" aria-hidden="true"></span><span data-inspection-filter-label>Status</span><span class="inquiry-filter-menu__arrow" aria-hidden="true"></span></summary>
                <div class="inquiry-filter-menu__panel" role="group" aria-label="Filter inspections by status">
                <?php foreach ($inspectionFilterLabels as $filterKey => $filterLabel): ?>
                    <button type="button" data-inspection-filter="<?php echo $filterKey; ?>" data-filter-label="<?php echo htmlspecialchars($filterLabel, ENT_QUOTES, 'UTF-8'); ?>" aria-pressed="<?php echo $filterKey === 'all' ? 'true' : 'false'; ?>" aria-controls="engineerInspectionList">
                        <span><?php echo $filterKey === 'all' ? 'All statuses' : htmlspecialchars($filterLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                        <small data-inspection-filter-count><?php echo $inspectionFilterCounts[$filterKey]; ?></small>
                    </button>
                <?php endforeach; ?>
                </div>
              </details>
              <select class="inspection-sort" aria-label="Sort site inspections" data-inspection-sort data-single-dropdown-close>
                <option value="newest">Sort: Newest Schedule</option>
                <option value="oldest">Sort: Oldest Schedule</option>
              </select>
            </div>
        </div>
        <?php if (in_array($message, ['Inspection draft saved.', 'Inspection report submitted to Admin for review.', 'Updated inspection report resubmitted to Admin for review.', 'Reschedule request sent to Admin.'], true)): ?>
            <div class="shared-toast shared-toast--success" data-shared-toast role="status">
                <span><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></span>
                <button type="button" class="shared-toast__close" data-shared-toast-close aria-label="Close notification">&times;</button>
                <span class="shared-toast__progress" aria-hidden="true"></span>
            </div>
        <?php elseif ($message): ?>
            <div class="inspection-flash success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <?php if ($error): ?><div class="inspection-flash error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <section class="inspection-panel<?php echo $hasRequestedInspection ? ' has-details-page' : ''; ?>" id="engineerInspectionList" aria-labelledby="inspectionPageTitle">
            <?php if (empty($inspections)): ?>
                <p class="inspection-meta" data-inspection-empty>No site inspections yet.</p>
            <?php else: ?>
                <?php foreach ($inspections as $inspection): ?>
                    <?php
                    $inspectionId = (int)$inspection['id'];
                    $isInspectionDetailsPage = $hasRequestedInspection && $requestedInspectionId === $inspectionId;
                    if ($hasRequestedInspection && !$isInspectionDetailsPage) {
                        continue;
                    }
                    $unreadInspectionNotificationId = (int)($unreadInspectionNotificationIds[$inspectionId] ?? 0);
                    $costItems = $costItemsByInspection[$inspectionId] ?? [];
                    $assetRequirements = $assetRequirementsByInspection[$inspectionId] ?? [];
                    $inspectionEvidence = $evidenceByInspection[$inspectionId] ?? [];
                    $inspectionPhotos = array_values(array_filter(
                        $inspectionEvidence,
                        static fn(array $evidence): bool => ($evidence['evidence_type'] ?? '') === 'photo'
                    ));
                    $inspectionDriveLink = '';
                    foreach ($inspectionEvidence as $evidence) {
                        if (($evidence['evidence_type'] ?? '') === 'google_drive') {
                            $inspectionDriveLink = trim((string)($evidence['external_url'] ?? ''));
                            break;
                        }
                    }
                    $hasSavedInspectionReport = trim((string)($inspection['engineer_findings'] ?? '')) !== ''
                        || trim((string)($inspection['risk_notes'] ?? '')) !== ''
                        || trim((string)($inspection['client_requests'] ?? '')) !== ''
                        || !empty($inspectionEvidence)
                        || !empty($costItems)
                        || !empty($assetRequirements);
                    $totalCost = array_sum(array_map(static fn($item) => (float)($item['line_total'] ?? 0), $costItems));
                    $costTotalsByType = array_fill_keys(array_keys(inquiry_quote_item_type_options()), 0.0);
                    foreach ($costItems as $savedCostItem) {
                        $savedCostType = inquiry_quote_normalize_item_type((string)($savedCostItem['item_type'] ?? ''));
                        if ($savedCostType !== '') {
                            $costTotalsByType[$savedCostType] += (float)($savedCostItem['line_total'] ?? 0);
                        }
                    }
                    $materialCostItems = array_values(array_filter(
                        $costItems,
                        static fn(array $costItem): bool => inquiry_quote_normalize_item_type((string)($costItem['item_type'] ?? '')) === 'material'
                    ));
                    $directCostTypes = inquiry_quote_item_type_options();
                    unset($directCostTypes['material']);
                    $inspectionStatus = (string)($inspection['status'] ?? 'Assigned');
                    $currentScheduleReason = site_inspection_current_admin_reschedule_reason(
                        $conn,
                        $inspectionId,
                        (int)($inspection['engineer_id'] ?? $userId),
                        (string)($inspection['scheduled_at'] ?? ''),
                        (string)($inspection['created_at'] ?? '')
                    );
                    $visibleSiteNotes = trim((string)($inspection['site_notes'] ?? ''));
                    if ($visibleSiteNotes === 'Walk-in inspection schedule confirmed by Admin.') {
                        $visibleSiteNotes = '';
                    }
                    $adminReviewStatus = (string)($inspection['admin_review_status'] ?? 'Pending');
                    $displayInspectionStatus = $inspectionStatus === 'Completed' && $adminReviewStatus === 'Returned'
                        ? 'Returned for Revision'
                        : ($inspectionStatus === 'Submitted'
                            ? ($adminReviewStatus === 'Approved' ? 'Costing Approved' : 'Waiting for Admin')
                            : $inspectionStatus);
                    $isSubmittedToAdmin = $inspectionStatus === 'Submitted';
                    $submittedMaterialCostItems = array_values(array_filter(
                        $materialCostItems,
                        static fn(array $item): bool => (float)($item['line_total'] ?? 0) > 0
                    ));
                    $submittedDirectCostTypes = array_filter(
                        $directCostTypes,
                        static fn(string $label, string $type): bool => (float)($costTotalsByType[$type] ?? 0) > 0,
                        ARRAY_FILTER_USE_BOTH
                    );
                    $isReturnedForRevision = $inspectionStatus === 'Completed' && $adminReviewStatus === 'Returned';
                    $revisionHasSavedChanges = $isReturnedForRevision
                        && !engineer_inspection_matches_latest_submitted_version(
                            $conn,
                            $inspectionId,
                            $costItems,
                            (string)($inspection['engineer_findings'] ?? ''),
                            (string)($inspection['risk_notes'] ?? ''),
                            (string)($inspection['client_requests'] ?? '')
                        );
                    // Para sa dating completed report bago ang one-click submit flow.
                    $isLegacyCompletedPending = $inspectionStatus === 'Completed' && $adminReviewStatus === 'Pending';
                    $isScheduleDateReached = engineer_inspection_schedule_date_is_reached($inspection['scheduled_at'] ?? null);
                    $isInspectionStarted = in_array($inspectionStatus, ['Ongoing', 'On Hold', 'Completed', 'Submitted'], true);
                    $scheduleState = site_inspection_schedule_state(
                        $inspection['scheduled_at'] ?? null,
                        $inspectionStatus,
                        $inspection['started_at'] ?? null
                    );
                    $scheduleStateLabel = site_inspection_schedule_state_label($scheduleState, 'engineer');
                    $canOpenInspectionReport = $isScheduleDateReached && $isInspectionStarted;
                    $showReportRequiredBadge = $isInspectionStarted && !$isSubmittedToAdmin;
                    $canEditCosting = $inspectionStatus === 'Ongoing' || $isReturnedForRevision || $isLegacyCompletedPending;
                    $canSubmitToAdmin = $isReturnedForRevision || $isLegacyCompletedPending;
                    $savedReportError = engineer_inspection_saved_report_error(
                        $conn,
                        $inspectionId,
                        (string)($inspection['engineer_findings'] ?? '')
                    );
                    $hasSavedFinalReport = $savedReportError === '';
                    $workflowAction = match ($inspectionStatus) {
                        'Assigned', 'Acknowledged' => 'start',
                        'Ongoing' => 'complete',
                        'On Hold' => 'resume',
                        default => '',
                    };
                    if (!$isScheduleDateReached && in_array($inspectionStatus, ['Assigned', 'Acknowledged'], true)) {
                        $workflowAction = '';
                    }
                    $workflowActionLabel = match ($inspectionStatus) {
                        'Assigned', 'Acknowledged' => 'Start Inspection',
                        'Ongoing' => 'Submit to Admin',
                        'On Hold' => 'Resume Inspection',
                        default => '',
                    };
                    $statusTimes = [
                        'Assigned' => $inspection['created_at'] ?? null,
                        'Ongoing' => $inspection['started_at'] ?? null,
                        'Submitted' => $inspection['submitted_at'] ?? null,
                    ];
                    // Simple lang ang progress na kailangan makita ng Engineer.
                    $engineerProgressSteps = [
                        ['label' => 'Assigned', 'time' => $statusTimes['Assigned']],
                        ['label' => 'Ongoing', 'time' => $statusTimes['Ongoing']],
                        [
                            'label' => 'Submitted to Admin',
                            'time' => $statusTimes['Submitted'],
                            'note' => $isSubmittedToAdmin
                                ? ($adminReviewStatus === 'Approved'
                                    ? 'Quotation draft created by Admin'
                                    : 'Waiting for Admin review')
                                : '',
                        ],
                    ];
                    $engineerProgressIndex = match ($inspectionStatus) {
                        'Ongoing', 'On Hold' => 1,
                        'Completed', 'Submitted' => 2,
                        default => 0,
                    };
                    if (empty($materialCostItems)) {
                        $materialCostItems = [[
                            'item_type' => 'material',
                            'inventory_id' => '',
                            'material_id' => '',
                            'item_name' => '',
                            'quantity' => 1,
                            'unit' => '',
                            'unit_cost' => '',
                            'notes' => '',
                        ]];
                    }

                    $cardService = trim((string)($inspection['service_category'] ?? ''));
                    $projectDescription = trim((string)($inspection['description'] ?? ''));
                    $detailService = $cardService;
                    if (in_array($cardService, ['Other Service', 'Other / Not sure yet'], true)) {
                        [$projectDescription, $otherServiceDetails] = inquiry_service_description_parts($projectDescription);
                        $otherServiceDetails = preg_replace('/\s+/u', ' ', $otherServiceDetails) ?? '';
                        $detailService = $otherServiceDetails !== '' ? $otherServiceDetails : 'Other Service';
                        $cardService = $otherServiceDetails !== ''
                            ? mb_strimwidth($otherServiceDetails, 0, 48, '...')
                            : 'Other Service';
                    }
                    if ($cardService === '') {
                        $cardService = 'Service request';
                    }
                    if ($detailService === '') {
                        $detailService = 'Service request';
                    }

                    $cardLocation = implode(', ', array_filter([
                        trim((string)($inspection['barangay'] ?? '')),
                        trim((string)($inspection['city_municipality'] ?? '')),
                    ], static fn(string $part): bool => $part !== ''));
                    if ($cardLocation === '') {
                        $cardLocation = trim((string)($inspection['province'] ?? '')) ?: 'Not set';
                    }
                    $inquiryReference = inquiry_reference_number((int)($inspection['inquiry_id'] ?? 0));
                    $inspectionSearchText = mb_strtolower(implode(' ', [
                        $inquiryReference,
                        (string)($inspection['client_name'] ?? ''),
                        $cardService,
                        $cardLocation,
                        $displayInspectionStatus,
                    ]), 'UTF-8');
                    $inspectionSortTime = strtotime((string)($inspection['scheduled_at'] ?? '')) ?: 0;
                    $inspectionListPriority = site_inspection_list_priority($inspection);
                    $scheduleSyncKey = hash('sha256', implode('|', [
                        (string)($inspection['scheduled_at'] ?? ''),
                        (string)($inspection['engineer_id'] ?? ''),
                        (string)($inspection['client_schedule_response'] ?? ''),
                        (string)($inspection['engineer_schedule_response'] ?? ''),
                        $currentScheduleReason,
                        $visibleSiteNotes,
                    ]));
                    $reviewSyncKey = hash('sha256', implode('|', [
                        $adminReviewStatus,
                        (string)($inspection['admin_reviewed_at'] ?? ''),
                        (string)($inspection['admin_remarks'] ?? ''),
                    ]));
                    ?>
                    <article class="inspection-card shared-workflow-card <?php echo $unreadInspectionNotificationId > 0 ? 'is-unviewed' : 'is-viewed'; ?>" data-inspection-card-id="<?php echo $inspectionId; ?>" data-list-search="<?php echo htmlspecialchars($inspectionSearchText, ENT_QUOTES, 'UTF-8'); ?>" data-list-sort="<?php echo $inspectionSortTime; ?>" data-list-priority="<?php echo $inspectionListPriority; ?>" data-inspection-sync-key="<?php echo htmlspecialchars(hash('sha256', implode('|', [(string)($inspection['scheduled_at'] ?? ''), (string)($inspection['engineer_id'] ?? ''), (string)($inspection['status'] ?? ''), (string)($inspection['client_schedule_response'] ?? ''), (string)($inspection['engineer_schedule_response'] ?? ''), (string)$unreadInspectionNotificationId, $currentScheduleReason, $visibleSiteNotes, $reviewSyncKey])), ENT_QUOTES, 'UTF-8'); ?>" data-inspection-schedule-key="<?php echo htmlspecialchars($scheduleSyncKey, ENT_QUOTES, 'UTF-8'); ?>" data-inspection-review-key="<?php echo htmlspecialchars($reviewSyncKey, ENT_QUOTES, 'UTF-8'); ?>" data-inspection-review-status="<?php echo htmlspecialchars($adminReviewStatus, ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="inspection-card__head shared-workflow-card__head">
                            <div class="inspection-card__identity shared-workflow-card__identity">
                                <?php if ($unreadInspectionNotificationId > 0): ?>
                                    <span class="inspection-card__new-indicator shared-workflow-card__new" data-inspection-new-badge>
                                        <span aria-hidden="true"></span>New
                                    </span>
                                <?php endif; ?>
                                <span class="inspection-card__eyebrow shared-workflow-card__eyebrow">Client - Site Inspection</span>
                                <h2 class="shared-workflow-card__title"><?php echo htmlspecialchars((string)$inspection['client_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                <span class="shared-workflow-card__reference"><?php echo htmlspecialchars($inquiryReference, ENT_QUOTES, 'UTF-8'); ?></span>
                            </div>
                            <span class="inspection-status shared-workflow-state" data-status="<?php echo htmlspecialchars($displayInspectionStatus, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($displayInspectionStatus, ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>

                        <div class="inspection-card__summary shared-workflow-card__summary">
                            <div class="inspection-card__info shared-workflow-card__info">
                                <span>Service</span>
                                <strong><?php echo htmlspecialchars($cardService, ENT_QUOTES, 'UTF-8'); ?></strong>
                            </div>
                            <div class="inspection-card__info shared-workflow-card__info">
                                <span>Location</span>
                                <strong><?php echo htmlspecialchars($cardLocation, ENT_QUOTES, 'UTF-8'); ?></strong>
                            </div>
                            <div class="inspection-card__info shared-workflow-card__info">
                                <span>Inspection Schedule</span>
                                <div class="shared-inspection-schedule-value">
                                    <strong><?php echo htmlspecialchars(site_inspection_format_date($inspection['scheduled_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?></strong>
                                    <?php if ($scheduleStateLabel !== ''): ?>
                                        <span class="shared-inspection-schedule-label" data-schedule-state="<?php echo htmlspecialchars($scheduleState, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $scheduleState === 'scheduled_today' ? 'Today' : htmlspecialchars($scheduleStateLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="shared-workflow-action-row">
                            <a
                                href="/codesamplecaps/ENGINEER/dashboards/site_inspections.php?inspection_id=<?php echo $inspectionId; ?>"
                                class="btn-primary inspection-view-button shared-workflow-action"
                                <?php echo $unreadInspectionNotificationId > 0 ? 'data-engineer-notification-id="' . $unreadInspectionNotificationId . '"' : ''; ?>
                            >
                                View Details
                            </a>
                            <?php if ($inspectionStatus === 'Ongoing' && $canOpenInspectionReport): ?>
                                <a href="/codesamplecaps/ENGINEER/dashboards/site_inspections.php?inspection_id=<?php echo $inspectionId; ?>&amp;tab=report" class="btn-primary inspection-view-button shared-workflow-action">Continue Report</a>
                            <?php endif; ?>
                        </div>

                        <div class="inspection-modal<?php echo $isInspectionDetailsPage ? ' inspection-modal--page is-restoring-tab' : ''; ?>" id="inspectionModal<?php echo $inspectionId; ?>" data-report-submitted="<?php echo $isSubmittedToAdmin ? 'true' : 'false'; ?>"<?php echo $isInspectionDetailsPage ? '' : ' hidden'; ?>>
                            <?php if ($isInspectionDetailsPage): ?>
                                <a href="/codesamplecaps/ENGINEER/dashboards/site_inspections.php" class="inspection-details-back shared-back-button">&larr; Back to Site Inspections</a>
                                <div class="inspection-details-navigation">
                                    <span class="inspection-details-navigation__spacer" aria-hidden="true"></span>
                                    <h1 class="inspection-details-title shared-list-title">Site Inspection Details</h1>
                                    <span class="inspection-details-navigation__spacer" aria-hidden="true"></span>
                                </div>
                            <?php endif; ?>
                            <div class="inspection-modal__panel" role="<?php echo $isInspectionDetailsPage ? 'region' : 'dialog'; ?>"<?php echo $isInspectionDetailsPage ? '' : ' aria-modal="true"'; ?> aria-labelledby="inspectionModalTitle<?php echo $inspectionId; ?>">
                                <div class="inspection-modal__head">
                                    <div>
                                        <span class="inspection-modal__eyebrow">Site Inspection</span>
                                        <h2 id="inspectionModalTitle<?php echo $inspectionId; ?>"><?php echo htmlspecialchars((string)$inspection['client_name'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                        <p><?php echo htmlspecialchars($detailService, ENT_QUOTES, 'UTF-8'); ?></p>
                                    </div>
                                    <?php if ($isInspectionDetailsPage && !$isInspectionStarted && $isScheduleDateReached): ?>
                                        <div class="inspection-details-action inspection-details-action--header">
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="inspection_id" value="<?php echo $inspectionId; ?>">
                                                <input type="hidden" name="workflow_action" value="start">
                                                <button type="button" class="btn-primary" data-workflow-transition data-confirm-inspection-transition="Start Inspection">Start Inspection</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                    <?php if (!$isInspectionDetailsPage): ?>
                                        <button type="button" class="inspection-modal__close" data-inspection-modal-close aria-label="Close inspection details">&times;</button>
                                    <?php endif; ?>
                                </div>

                                <div class="inspection-workflow" aria-label="Inspection progress">
                                    <?php foreach ($engineerProgressSteps as $statusIndex => $progressStep): ?>
                                        <?php
                                        $stepClass = $statusIndex < $engineerProgressIndex
                                            ? 'is-done'
                                            : ($statusIndex === $engineerProgressIndex ? 'is-current' : '');
                                        ?>
                                        <div class="inspection-workflow__step <?php echo $stepClass; ?>" data-phase="<?php echo htmlspecialchars($progressStep['label'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo $statusIndex === $engineerProgressIndex ? ' aria-current="step"' : ''; ?>>
                                            <span><?php echo htmlspecialchars($progressStep['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php if (!empty($progressStep['time'])): ?>
                                                <small><?php echo htmlspecialchars(site_inspection_format_datetime($progressStep['time']), ENT_QUOTES, 'UTF-8'); ?></small>
                                            <?php endif; ?>
                                            <?php if (!empty($progressStep['note'])): ?>
                                                <small class="inspection-workflow__status-note"><?php echo htmlspecialchars($progressStep['note'], ENT_QUOTES, 'UTF-8'); ?></small>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="inspection-tab-toolbar">
                                    <div class="inspection-tabs" role="tablist" aria-label="Site inspection sections">
                                        <button type="button" class="inspection-tabs__button is-active" role="tab" aria-selected="true" aria-controls="inspectionDetails<?php echo $inspectionId; ?>" id="inspectionDetailsTab<?php echo $inspectionId; ?>" data-inspection-tab="details"><span class="shared-workflow-marker" aria-hidden="true">1</span><span>Details</span></button>
                                        <button type="button" class="inspection-tabs__button<?php echo $showReportRequiredBadge ? ' inspection-tabs__button--required' : ''; ?>" role="tab" aria-selected="false" aria-controls="inspectionReport<?php echo $inspectionId; ?>" id="inspectionReportTab<?php echo $inspectionId; ?>" data-inspection-tab="report" <?php echo !$canOpenInspectionReport ? 'disabled aria-disabled="true" title="Start the inspection on its scheduled date to open this report."' : ''; ?>>
                                            <span class="shared-workflow-marker" aria-hidden="true">2</span><span>Inspection Report</span>
                                            <?php if ($showReportRequiredBadge): ?><small class="inspection-tabs__required">Required</small><?php endif; ?>
                                        </button>
                                    </div>
                                    <div class="inspection-report-actions" data-inspection-report-actions hidden>
                                        <?php if ($inspectionStatus === 'Ongoing'): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="inspection_id" value="<?php echo $inspectionId; ?>">
                                                <input type="hidden" name="workflow_action" value="hold">
                                                <button type="button" class="btn-secondary inspection-hold-button" data-workflow-transition>Put On Hold</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($workflowAction !== '' && !in_array($workflowAction, ['start', 'complete'], true)): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="inspection_id" value="<?php echo $inspectionId; ?>">
                                                <input type="hidden" name="workflow_action" value="<?php echo htmlspecialchars($workflowAction, ENT_QUOTES, 'UTF-8'); ?>">
                                                <button type="button" class="btn-primary<?php echo $workflowAction === 'complete' && !$hasSavedFinalReport ? ' is-locked' : ''; ?>" data-workflow-transition data-confirm-inspection-transition="<?php echo htmlspecialchars($workflowActionLabel, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $workflowAction === 'complete' ? 'data-complete-inspection data-complete-ready="' . ($hasSavedFinalReport ? 'true' : 'false') . '" aria-disabled="' . ($hasSavedFinalReport ? 'false' : 'true') . '" title="' . htmlspecialchars($hasSavedFinalReport ? '' : $savedReportError, ENT_QUOTES, 'UTF-8') . '"' : ''; ?>>
                                                    <?php echo htmlspecialchars($workflowActionLabel, ENT_QUOTES, 'UTF-8'); ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <section class="inspection-tab-panel" id="inspectionDetails<?php echo $inspectionId; ?>" role="tabpanel" aria-labelledby="inspectionDetailsTab<?php echo $inspectionId; ?>" data-inspection-tab-panel="details">
                                <?php if (!$isInspectionStarted && !$isScheduleDateReached): ?>
                                    <p class="inspection-schedule-waiting" role="status">This inspection starts on <?php echo htmlspecialchars(site_inspection_format_date($inspection['scheduled_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?>. Details are available now.</p>
                                <?php endif; ?>
                                <div class="inspection-grid">
                                    <div class="inspection-detail inspection-detail--basic">
                                        <span>Scheduled Inspection Date</span>
                                        <div class="shared-inspection-schedule-value">
                                            <strong><?php echo htmlspecialchars(site_inspection_format_date($inspection['scheduled_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php if ($scheduleStateLabel !== ''): ?>
                                                <span class="shared-inspection-schedule-label" data-schedule-state="<?php echo htmlspecialchars($scheduleState, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $scheduleState === 'scheduled_today' ? 'Today' : htmlspecialchars($scheduleStateLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="inspection-detail inspection-detail--basic inspection-detail--span-2"><span>Site Address</span><strong><?php echo htmlspecialchars((string)($inspection['complete_site_address'] ?: 'Not set'), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <div class="inspection-detail inspection-detail--basic"><span>Contact Number</span><strong><?php echo htmlspecialchars((string)$inspection['contact_no'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <div class="inspection-detail inspection-detail--basic"><span>Email Address</span><strong><?php echo htmlspecialchars((string)$inspection['email'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <div class="inspection-detail inspection-detail--basic"><span>Company</span><strong><?php echo htmlspecialchars((string)($inspection['company_name'] ?: 'Individual client'), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <div class="inspection-detail inspection-detail--basic"><span>Estimated Budget</span><strong><?php echo htmlspecialchars(inquiry_budget_label($inspection['estimated_budget'] ?? null), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <?php if ($projectDescription !== ''): ?>
                                        <div class="inspection-detail inspection-detail--basic inspection-detail--span-2"><span>Project Description</span><strong class="inspection-detail__multiline"><?php echo htmlspecialchars($projectDescription, ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <?php endif; ?>
                                    <?php if ($visibleSiteNotes !== ''): ?>
                                        <div class="inspection-detail inspection-detail--wide"><span>Site Notes</span><strong class="inspection-detail__multiline"><?php echo nl2br(htmlspecialchars($visibleSiteNotes, ENT_QUOTES, 'UTF-8')); ?></strong></div>
                                    <?php endif; ?>
                                    <?php if ($currentScheduleReason !== ''): ?>
                                        <div class="inspection-detail inspection-detail--wide"><span>Schedule Change Reason</span><strong class="inspection-detail__multiline"><?php echo nl2br(htmlspecialchars($currentScheduleReason, ENT_QUOTES, 'UTF-8')); ?></strong></div>
                                    <?php endif; ?>
                                    <?php if ($inspectionStatus === 'On Hold'): ?>
                                        <div class="inspection-detail inspection-detail--wide inspection-detail--hold"><span>Hold Reason</span><strong class="inspection-detail__multiline"><?php echo nl2br(htmlspecialchars((string)($inspection['hold_reason'] ?: 'Not set'), ENT_QUOTES, 'UTF-8')); ?></strong><small>Put on hold: <?php echo htmlspecialchars(site_inspection_format_datetime($inspection['held_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?></small></div>
                                    <?php elseif (!empty($inspection['resumed_at'])): ?>
                                        <div class="inspection-detail inspection-detail--wide"><span>Last Resumed</span><strong><?php echo htmlspecialchars(site_inspection_format_datetime($inspection['resumed_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?></strong></div>
                                    <?php endif; ?>
                                    <?php if (!$isInspectionDetailsPage && !$isInspectionStarted && $isScheduleDateReached): ?>
                                        <div class="inspection-details-action inspection-detail--wide">
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                                                <input type="hidden" name="inspection_id" value="<?php echo $inspectionId; ?>">
                                                <input type="hidden" name="workflow_action" value="start">
                                                <button type="button" class="btn-primary" data-workflow-transition data-confirm-inspection-transition="Start Inspection">Start Inspection</button>
                                            </form>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <?php if (!empty($inspection['admin_remarks'])): ?>
                                    <div class="inspection-admin-remarks" data-review-status="<?php echo htmlspecialchars($adminReviewStatus, ENT_QUOTES, 'UTF-8'); ?>">
                                        <strong>Admin Remarks / Reason for Return</strong>
                                        <p><?php echo nl2br(htmlspecialchars((string)$inspection['admin_remarks'], ENT_QUOTES, 'UTF-8')); ?></p>
                                        <small>Reviewed: <?php echo htmlspecialchars(site_inspection_format_datetime($inspection['admin_reviewed_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?></small>
                                    </div>
                                <?php endif; ?>
                                </section>

                                <section class="inspection-tab-panel" id="inspectionReport<?php echo $inspectionId; ?>" role="tabpanel" aria-labelledby="inspectionReportTab<?php echo $inspectionId; ?>" data-inspection-tab-panel="report" hidden>
                                <div class="inspection-status-action">
                                    <?php if ((string)($inspection['engineer_schedule_response'] ?? 'pending') === 'reschedule_requested'): ?>
                                        <section class="inspection-schedule-pending" aria-live="polite">
                                            <strong>Pending Admin Review</strong>
                                            <p>Your requested schedule is waiting for Admin review. The official schedule stays unchanged.</p>
                                            <?php if (!empty($inspection['engineer_schedule_preferred_at'])): ?><p><span>Requested date</span><?php echo htmlspecialchars(site_inspection_format_date($inspection['engineer_schedule_preferred_at']), ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
                                            <?php if (!empty($inspection['engineer_schedule_response_note'])): ?><p><span>Your reason</span><?php echo htmlspecialchars((string)$inspection['engineer_schedule_response_note'], ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
                                            <button type="button" class="btn-secondary" disabled>Request Pending</button>
                                        </section>
                                    <?php elseif (in_array($inspectionStatus, ['Assigned', 'Acknowledged'], true)
                                       && (string)($inspection['engineer_schedule_response'] ?? 'pending') === 'pending'
                                        && (string)($inspection['client_schedule_response'] ?? 'pending') !== 'reschedule_requested'): ?>
                                        <button type="button" class="btn-secondary inspection-schedule-change-button"
                                            data-engineer-reschedule-open
                                            data-inspection-id="<?php echo $inspectionId; ?>"
                                            data-official-schedule="<?php echo htmlspecialchars(site_inspection_format_date($inspection['scheduled_at'] ?? null), ENT_QUOTES, 'UTF-8'); ?>">
                                            Request a Schedule Change
                                        </button>
                                    <?php endif; ?>
                                </div>

                                <form method="POST" enctype="multipart/form-data" novalidate class="inspection-costing-form<?php echo !$canEditCosting ? ' inspection-costing-form--readonly' : ''; ?>" data-costing-form data-inspection-started-at="<?php echo !empty($inspection['started_at']) ? ((int)strtotime((string)$inspection['started_at']) * 1000) : 0; ?>" data-returned-revision="<?php echo $isReturnedForRevision ? 'true' : 'false'; ?>" data-revision-has-saved-changes="<?php echo $revisionHasSavedChanges ? 'true' : 'false'; ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="inspection_id" value="<?php echo $inspectionId; ?>">
                            <?php if ($isLegacyCompletedPending): ?>
                                <div class="inspection-submit-note inspection-submit-note--waiting">This costing is not yet sent. Review it, then submit it to Admin.</div>
                            <?php elseif ($inspectionStatus === 'On Hold'): ?>
                                <div class="inspection-submit-note inspection-submit-note--waiting">Inspection is on hold. Resume to edit the report.</div>
                            <?php elseif (!$canEditCosting && !$isSubmittedToAdmin): ?>
                                <div class="inspection-submit-note inspection-submit-note--waiting">Start the inspection before adding findings and estimated costs.</div>
                            <?php endif; ?>

                            <?php if ($inspectionStatus === 'On Hold' && !$hasSavedInspectionReport): ?>
                                <p class="inspection-readonly-empty">No report saved yet.</p>
                                <section class="inspection-disclosure">
                                    <h3 class="inspection-section-title">Cost Estimate</h3>
                                    <p class="inspection-readonly-empty">No cost estimate saved yet.</p>
                                </section>
                            <?php else: ?>
                            <?php if ($isSubmittedToAdmin): ?>
                            <section class="inspection-submitted-findings">
                                <strong>Engineer Findings</strong>
                                <p><?php echo nl2br(htmlspecialchars((string)($inspection['engineer_findings'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></p>
                            </section>
                            <?php else: ?>
                            <div class="inspection-costing-notes">
                                <label class="inspection-costing-notes__findings">
                                    <span>Engineer Findings <b>*</b></span>
                                    <div class="inspection-findings-control">
                                        <textarea name="engineer_findings" rows="2" maxlength="1000" aria-describedby="engineerFindingsCount<?php echo $inspectionId; ?>" placeholder="Problem found and recommended work" <?php echo !$canEditCosting ? 'disabled' : ''; ?>><?php echo htmlspecialchars((string)($inspection['engineer_findings'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                                        <span class="inspection-findings-check" data-findings-check aria-hidden="true" hidden>&#10003;</span>
                                    </div>
                                    <div class="inspection-findings-feedback">
                                        <small class="inspection-findings-reminder" data-findings-reminder aria-live="polite" hidden></small>
                                        <small id="engineerFindingsCount<?php echo $inspectionId; ?>" class="inspection-findings-count" data-findings-count>0 / 1000</small>
                                    </div>
                                </label>
                            </div>
                            <?php endif; ?>

                            <?php if ($canEditCosting || $inspectionPhotos || $inspectionDriveLink !== ''): ?>
                            <section class="inspection-evidence shared-flat-panel" data-inspection-evidence data-inspection-evidence-gallery data-saved-photo-count="<?php echo count($inspectionPhotos); ?>">
                                <div class="inspection-evidence__head">
                                    <div>
                                        <strong>Inspection Evidence <span>(Optional)</span></strong>
                                    </div>
                                </div>

                                <div class="inspection-evidence__fields">
                                <div class="inspection-evidence__photos" data-inspection-photo-area>
                                    <div class="inspection-evidence__saved" aria-label="Saved inspection photos">
                                        <?php foreach ($inspectionPhotos as $inspectionPhoto): ?>
                                            <figure data-saved-evidence-id="<?php echo (int)$inspectionPhoto['id']; ?>">
                                                <img src="<?php echo htmlspecialchars(inspection_evidence_public_path((string)$inspectionPhoto['file_path']), ENT_QUOTES, 'UTF-8'); ?>" alt="Saved inspection evidence" data-inspection-photo-lightbox data-photo-name="<?php echo htmlspecialchars((string)($inspectionPhoto['original_name'] ?: 'Inspection photo'), ENT_QUOTES, 'UTF-8'); ?>" role="button" tabindex="0">
                                                <figcaption><?php echo htmlspecialchars((string)($inspectionPhoto['original_name'] ?: 'Inspection photo'), ENT_QUOTES, 'UTF-8'); ?></figcaption>
                                                <?php if ($canEditCosting): ?>
                                                    <button type="button" data-remove-saved-photo>Remove</button>
                                                <?php endif; ?>
                                            </figure>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php if ($canEditCosting): ?>
                                        <label class="inspection-evidence__upload" data-inspection-photo-add<?php echo count($inspectionPhotos) >= 3 ? ' hidden' : ''; ?>>
                                            <span>+ Add Photo</span>
                                            <input type="file" name="inspection_photos[]" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple data-inspection-photo-input<?php echo count($inspectionPhotos) >= 3 ? ' disabled' : ''; ?>>
                                        </label>
                                        <small class="inspection-evidence__hint">JPG, PNG, WEBP &bull; Max 2 MB each</small>
                                        <small class="inspection-evidence__limit" data-inspection-photo-limit role="status"<?php echo count($inspectionPhotos) >= 3 ? '' : ' hidden'; ?>>3/3 photos &bull; Remove one to add another.</small>
                                        <small class="inspection-evidence__feedback" data-inspection-photo-feedback role="status" aria-live="polite" hidden></small>
                                        <div class="inspection-evidence__preview" data-inspection-photo-preview></div>
                                    <?php endif; ?>
                                </div>

                                    <?php if ($canEditCosting): ?>
                                        <label class="inspection-evidence__drive">
                                            <span>Google Drive Link <small>(Optional)</small></span>
                                            <input type="url" name="inspection_drive_url" value="<?php echo htmlspecialchars($inspectionDriveLink, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Google Drive file or folder link" aria-describedby="inspectionDriveHelp<?php echo $inspectionId; ?>" data-inspection-drive-url>
                                            <small id="inspectionDriveHelp<?php echo $inspectionId; ?>" data-inspection-drive-feedback hidden></small>
                                        </label>
                                    <?php endif; ?>

                                    <?php if (!$canEditCosting && $inspectionDriveLink !== ''): ?>
                                        <a class="inspection-evidence__drive-link" href="<?php echo htmlspecialchars($inspectionDriveLink, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Open Google Drive</a>
                                    <?php endif; ?>
                                </div>

                            </section>
                            <?php endif; ?>

                            <?php if ($canEditCosting || trim((string)($inspection['risk_notes'] ?? '')) !== '' || trim((string)($inspection['client_requests'] ?? '')) !== ''): ?>
                            <section class="inspection-disclosure inspection-disclosure--notes">
                                <h3 class="inspection-section-title">Additional Notes (Optional)</h3>
                                <div class="inspection-costing-notes inspection-costing-notes--optional">
                                    <?php if ($canEditCosting || trim((string)($inspection['risk_notes'] ?? '')) !== ''): ?>
                                    <label>
                                        <span>Risk / Safety Notes</span>
                                        <textarea name="risk_notes" rows="2" placeholder="Access issue, electrical risk, working height, downtime risk..." <?php echo !$canEditCosting ? 'disabled' : ''; ?>><?php echo htmlspecialchars((string)($inspection['risk_notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                                    </label>
                                    <?php endif; ?>
                                    <?php if ($canEditCosting || trim((string)($inspection['client_requests'] ?? '')) !== ''): ?>
                                    <label>
                                        <span>Client Requests</span>
                                        <textarea name="client_requests" rows="2" placeholder="Preferred schedule, brand request, special instruction..." <?php echo !$canEditCosting ? 'disabled' : ''; ?>><?php echo htmlspecialchars((string)($inspection['client_requests'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
                                    </label>
                                    <?php endif; ?>
                                </div>
                            </section>
                            <?php endif; ?>

                            <?php if ($isSubmittedToAdmin): ?>
                            <section class="inspection-disclosure inspection-initial-quotation inspection-submitted-costs">
                                <h3 class="inspection-section-title">Cost Estimate <span>Read-only submitted costs</span></h3>
                                <div class="inspection-initial-quotation__table-wrap">
                                    <table>
                                        <thead><tr><th>Type</th><th>Item</th><th>Qty</th><th>Unit</th><th>Unit Cost</th><th>Total</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($submittedMaterialCostItems as $submittedItem): ?>
                                                <?php
                                                $isNonStockSubmittedItem = (int)($submittedItem['material_id'] ?? 0) <= 0;
                                                $submittedReason = trim((string)($submittedItem['notes'] ?? ''));
                                                ?>
                                                <tr>
                                                    <td><span class="inspection-cost-type <?php echo $isNonStockSubmittedItem ? 'inspection-cost-type--non-stock' : 'inspection-cost-type--stock'; ?>"><?php echo $isNonStockSubmittedItem ? 'Non-stock Material' : 'Stock Material'; ?></span></td>
                                                    <td>
                                                        <strong class="inspection-submitted-item-name"><?php echo htmlspecialchars((string)($submittedItem['item_name'] ?? 'Material'), ENT_QUOTES, 'UTF-8'); ?></strong>
                                                        <?php if ($submittedReason !== ''): ?>
                                                            <button type="button" class="inspection-submitted-notes-button" data-material-notes-open data-material-name="<?php echo htmlspecialchars((string)($submittedItem['item_name'] ?? 'Material'), ENT_QUOTES, 'UTF-8'); ?>" data-material-notes="<?php echo htmlspecialchars($submittedReason, ENT_QUOTES, 'UTF-8'); ?>">View Notes</button>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td><?php echo htmlspecialchars(site_inspection_format_quantity((float)($submittedItem['quantity'] ?? 0), (string)($submittedItem['unit'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars((string)($submittedItem['unit'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars(engineer_format_money((float)($submittedItem['unit_cost'] ?? 0)), ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars(engineer_format_money((float)($submittedItem['line_total'] ?? 0)), ENT_QUOTES, 'UTF-8'); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            <?php foreach ($submittedDirectCostTypes as $submittedType => $submittedLabel): ?>
                                                <tr>
                                                    <td><?php echo htmlspecialchars($submittedLabel, ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars($submittedLabel, ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td>1.00</td>
                                                    <td>lot</td>
                                                    <td><?php echo htmlspecialchars(engineer_format_money((float)$costTotalsByType[$submittedType]), ENT_QUOTES, 'UTF-8'); ?></td>
                                                    <td><?php echo htmlspecialchars(engineer_format_money((float)$costTotalsByType[$submittedType]), ENT_QUOTES, 'UTF-8'); ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            <?php if (!$submittedMaterialCostItems && !$submittedDirectCostTypes): ?>
                                                <tr><td colspan="6" class="inspection-readonly-empty">No priced costs were submitted.</td></tr>
                                            <?php endif; ?>
                                        </tbody>
                                        <tfoot>
                                            <tr><th colspan="5">Estimated Cost Total</th><th><?php echo htmlspecialchars(engineer_format_money($totalCost), ENT_QUOTES, 'UTF-8'); ?></th></tr>
                                        </tfoot>
                                    </table>
                                </div>
                            </section>
                            <?php elseif ($inspectionStatus === 'On Hold' && empty($costItems)): ?>
                            <section class="inspection-disclosure">
                                <h3 class="inspection-section-title">Cost Estimate</h3>
                                <p class="inspection-readonly-empty">No cost estimate saved yet.</p>
                            </section>
                            <?php else: ?>
                            <section class="inspection-disclosure">
                                <h3 class="inspection-section-title">Cost Estimate</h3>
                            <div class="costing-rows" data-costing-rows>
                                <?php foreach ($materialCostItems as $itemIndex => $item): ?>
                                    <?php
                                    $isBlankMaterialRow = (int)($item['material_id'] ?? 0) <= 0
                                        && trim((string)($item['item_name'] ?? '')) === ''
                                        && trim((string)($item['notes'] ?? '')) === ''
                                        && trim((string)($item['unit'] ?? '')) === ''
                                        && (float)($item['unit_cost'] ?? 0) <= 0;
                                    if ($inspectionStatus === 'On Hold' && $isBlankMaterialRow) continue;
                                    $quantityValue = trim((string)($item['quantity'] ?? ''));
                                    $unitCostValue = trim((string)($item['unit_cost'] ?? ''));
                                    $materialDetailsDisabled = (!$canEditCosting || $isBlankMaterialRow) ? 'disabled' : '';
                                    ?>
                                    <div class="costing-row shared-material-cost-row" data-material-suggestion-scope>
                                        <strong class="costing-row__number" data-costing-row-number>Material <?php echo $itemIndex + 1; ?></strong>
                                        <input type="hidden" name="item_type[]" value="material">
                                        <label class="shared-material-cost-row__reference" data-material-field>
                                            <span>Material Reference</span>
                                            <input type="hidden" name="inventory_id[]" value="<?php echo (int)($item['inventory_id'] ?? 0); ?>">
                                            <?php if (!$canEditCosting): ?>
                                                <span class="costing-readonly-value">
                                                    <?php echo htmlspecialchars((string)($item['item_name'] ?? 'Material'), ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            <?php else: ?>
                                            <span class="material-combobox" data-material-combobox>
                                                <input type="text" data-material-combobox-input placeholder="Select Material" autocomplete="off" aria-label="Select material reference" <?php echo !$canEditCosting ? 'disabled' : ''; ?>>
                                                <button type="button" data-material-combobox-toggle aria-label="Show material options" <?php echo !$canEditCosting ? 'disabled' : ''; ?>></button>
                                                <span class="material-combobox__list" data-material-combobox-list></span>
                                            </span>
                                            <select class="material-picker-source" name="material_id[]" data-material-picker data-material-suggestion-source tabindex="-1" aria-hidden="true" <?php echo !$canEditCosting ? 'disabled' : ''; ?>>
                                                <option value="" disabled hidden<?php echo (int)($item['material_id'] ?? 0) <= 0 && trim((string)($item['item_name'] ?? '')) === '' ? ' selected' : ''; ?>>Select Material</option>
                                                <option value="manual"<?php echo (int)($item['material_id'] ?? 0) <= 0 && trim((string)($item['item_name'] ?? '')) !== '' ? ' selected' : ''; ?>><?php echo htmlspecialchars(material_stock_non_stock_label(), ENT_QUOTES, 'UTF-8'); ?></option>
                                                <?php foreach ($materialOptions as $material): ?>
                                                    <option
                                                        value="<?php echo (int)$material['id']; ?>"
                                                        data-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-material-suggestion-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-material-suggestion-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        data-available="<?php echo htmlspecialchars((string)$material['available_quantity'], ENT_QUOTES, 'UTF-8'); ?>"
                                                        <?php echo (int)($item['material_id'] ?? 0) === (int)$material['id'] ? 'selected' : ''; ?>
                                                    >
                                                        <?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <small class="material-stock-feedback" data-material-stock-feedback hidden></small>
                                            <?php endif; ?>
                                        </label>
                                        <div class="material-name-field shared-material-cost-row__name" data-item-name-field<?php echo !$canEditCosting || (int)($item['material_id'] ?? 0) > 0 ? ' hidden' : ''; ?>>
                                            <label>
                                                <span data-item-name-label>Material Name <b aria-hidden="true">*</b></span>
                                                <div class="shared-material-suggestion-field" data-material-suggestion-field>
                                                    <input type="text" name="item_name[]" data-material-suggestion-input placeholder="Enter material name" maxlength="100" value="<?php echo htmlspecialchars((string)($item['item_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required <?php echo $materialDetailsDisabled; ?>>
                                                    <span class="shared-material-suggestions" data-material-suggestion-list hidden></span>
                                                </div>
                                            </label>
                                            <input type="hidden" name="non_stock_choice[]" value="" data-non-stock-choice>
                                            <span class="shared-material-decision" data-manual-material-decision hidden>
                                                <span class="shared-material-decision__actions">
                                                    <button type="button" data-use-existing-material>Use from stock</button>
                                                    <button type="button" data-keep-non-stock>Keep as Non-stock</button>
                                                </span>
                                            </span>
                                        </div>
                                        <label class="shared-material-cost-row__quantity">
                                            <span>Qty <b aria-hidden="true">*</b></span>
                                            <input type="text" name="quantity[]" inputmode="decimal" autocomplete="off" maxlength="12" placeholder="Enter qty" value="<?php echo $isBlankMaterialRow || $quantityValue === '' ? '' : htmlspecialchars(site_inspection_format_quantity((float)$quantityValue, (string)($item['unit'] ?? 'unit')), ENT_QUOTES, 'UTF-8'); ?>" data-costing-decimal required <?php echo $materialDetailsDisabled; ?>>
                                        </label>
                                        <label class="shared-material-cost-row__unit">
                                            <span>Unit <b aria-hidden="true">*</b></span>
                                            <select name="unit[]" required <?php echo $materialDetailsDisabled; ?>>
                                                <option value="" disabled<?php echo trim((string)($item['unit'] ?? '')) === '' ? ' selected' : ''; ?>>Select unit</option>
                                                <?php foreach (['unit', 'pc', 'pcs', 'roll', 'box', 'pack', 'set', 'lot', 'bundle', 'sheet', 'pair', 'tube', 'meter', 'kg', 'liter'] as $unitOption): ?>
                                                    <option value="<?php echo htmlspecialchars($unitOption, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $unitOption === 'pc' ? ' hidden' : ''; ?> <?php echo ($item['unit'] ?? '') === $unitOption ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($unitOption === 'pc' ? 'Pcs (legacy)' : ucfirst($unitOption), ENT_QUOTES, 'UTF-8'); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <label class="shared-material-cost-row__cost">
                                            <span>Estimated Unit Cost (PHP) <b aria-hidden="true">*</b></span>
                                            <input type="text" name="unit_cost[]" inputmode="decimal" autocomplete="off" maxlength="20" placeholder="0.00" value="<?php echo $isBlankMaterialRow || $unitCostValue === '' ? '' : htmlspecialchars(inquiry_quote_editable_unit_cost($unitCostValue), ENT_QUOTES, 'UTF-8'); ?>" data-costing-decimal required <?php echo $materialDetailsDisabled; ?>>
                                        </label>
                                        <label class="shared-material-cost-row__notes">
                                            <span>Notes (Optional)</span>
                                            <input type="text" name="notes[]" maxlength="200" placeholder="Add a note" value="<?php echo htmlspecialchars((string)($item['notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" <?php echo $materialDetailsDisabled; ?>>
                                        </label>
                                        <?php if ($canEditCosting): ?>
                                            <button type="button" class="btn-remove-row shared-material-cost-row__remove" data-remove-costing-row>Remove</button>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if ($canEditCosting): ?>
                                <div class="inspection-section-action">
                                    <button type="button" class="btn-secondary" data-add-costing-row>Add Material</button>
                                </div>
                            <?php endif; ?>

                            <div class="inspection-direct-costs" data-direct-costs>
                                <strong class="inspection-direct-costs__title">
                                    Other Cost Categories
                                    <small>Enter 0 if there is no cost.</small>
                                </strong>
                                <?php foreach ($directCostTypes as $directType => $directLabel): ?>
                                    <label class="inspection-direct-cost">
                                        <span><?php echo htmlspecialchars($directLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="inspection-direct-cost__input">
                                            <b aria-hidden="true">PHP</b>
                                            <input
                                                type="text"
                                                name="direct_cost[<?php echo htmlspecialchars($directType, ENT_QUOTES, 'UTF-8'); ?>]"
                                                inputmode="decimal"
                                                autocomplete="off"
                                                maxlength="20"
                                                placeholder="0.00"
                                                value="<?php echo !$canEditCosting || (float)($costTotalsByType[$directType] ?? 0) > 0 ? htmlspecialchars(number_format((float)($costTotalsByType[$directType] ?? 0), 2, '.', ''), ENT_QUOTES, 'UTF-8') : ''; ?>"
                                                data-direct-cost
                                                data-costing-decimal
                                                <?php echo !$canEditCosting ? 'disabled' : ''; ?>
                                            >
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            </section>

                            <div class="inspection-costing-summary" aria-label="Estimated costing summary">
                                <?php foreach (inquiry_quote_item_type_options() as $typeValue => $typeLabel): ?>
                                    <div>
                                        <span><?php echo htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <strong data-costing-category-total="<?php echo htmlspecialchars($typeValue, ENT_QUOTES, 'UTF-8'); ?>"><?php echo engineer_format_money((float)($costTotalsByType[$typeValue] ?? 0)); ?></strong>
                                    </div>
                                <?php endforeach; ?>
                                <div class="inspection-costing-summary__total">
                                    <span>Estimated Cost Total</span>
                                    <strong data-costing-total><?php echo engineer_format_money($totalCost); ?></strong>
                                </div>
                            </div>
                            <?php endif; ?>

                            <details class="inspection-disclosure"<?php echo !empty($assetRequirements) ? ' open' : ''; ?><?php echo !$showCompanyAssetRequirements ? ' hidden' : ''; ?>>
                                <summary>Company Assets Needed <span>Optional reusable company assets</span></summary>
                            <section class="asset-requirements" data-asset-requirements>
                                <?php if (!$assetRequirementsReady): ?>
                                    <p class="inspection-submit-note inspection-submit-note--waiting">Asset Requirements setup is not ready yet. Please apply the required database migration.</p>
                                <?php else: ?>
                                    <div class="asset-requirement-rows" data-asset-requirement-rows>
                                        <?php foreach ($assetRequirements as $assetRequirement): ?>
                                            <div class="asset-requirement-row" data-asset-requirement-row>
                                                <label>
                                                    <span>Asset</span>
                                                    <select name="asset_requirement_asset_id[]" data-asset-requirement-picker <?php echo !$canEditCosting ? 'disabled' : ''; ?>>
                                                        <option value="">Select asset</option>
                                                        <?php foreach ($assetRequirementOptions as $asset): ?>
                                                            <option value="<?php echo (int)$asset['id']; ?>" data-available="<?php echo (int)$asset['available_quantity']; ?>" <?php echo (int)$assetRequirement['asset_id'] === (int)$asset['id'] ? 'selected' : ''; ?>>
                                                                <?php echo htmlspecialchars((string)$asset['asset_name'], ENT_QUOTES, 'UTF-8'); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                                <label>
                                                    <span>Available</span>
                                                    <output data-asset-requirement-available>0 available</output>
                                                </label>
                                                <label>
                                                    <span>Qty Needed</span>
                                                    <input type="text" name="asset_requirement_quantity[]" inputmode="numeric" autocomplete="off" value="<?php echo htmlspecialchars((string)$assetRequirement['quantity_required'], ENT_QUOTES, 'UTF-8'); ?>" <?php echo !$canEditCosting ? 'disabled' : ''; ?>>
                                                    <small class="asset-requirement-shortage" data-asset-requirement-shortage hidden></small>
                                                </label>
                                                <label>
                                                    <span>Notes</span>
                                                    <input type="text" name="asset_requirement_notes[]" placeholder="Optional notes" value="<?php echo htmlspecialchars((string)($assetRequirement['notes'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" <?php echo !$canEditCosting ? 'disabled' : ''; ?>>
                                                </label>
                                                <?php if ($canEditCosting): ?>
                                                    <button type="button" class="btn-remove-row" data-remove-asset-requirement>Remove</button>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>

                                    <?php if ($canEditCosting): ?>
                                        <template data-asset-requirement-template>
                                            <div class="asset-requirement-row" data-asset-requirement-row>
                                                <label>
                                                    <span>Asset</span>
                                                    <select name="asset_requirement_asset_id[]" data-asset-requirement-picker>
                                                        <option value="">Select asset</option>
                                                        <?php foreach ($assetRequirementOptions as $asset): ?>
                                                            <option value="<?php echo (int)$asset['id']; ?>" data-available="<?php echo (int)$asset['available_quantity']; ?>">
                                                                <?php echo htmlspecialchars((string)$asset['asset_name'], ENT_QUOTES, 'UTF-8'); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </label>
                                                <label><span>Available</span><output data-asset-requirement-available>Select an asset</output></label>
                                                <label><span>Qty Needed</span><input type="text" name="asset_requirement_quantity[]" inputmode="numeric" autocomplete="off" value="1"><small class="asset-requirement-shortage" data-asset-requirement-shortage hidden></small></label>
                                                <label><span>Notes</span><input type="text" name="asset_requirement_notes[]" placeholder="Optional notes"></label>
                                                <button type="button" class="btn-remove-row" data-remove-asset-requirement>Remove</button>
                                            </div>
                                        </template>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($canEditCosting && $assetRequirementsReady): ?>
                                    <div class="inspection-section-action">
                                        <button type="button" class="btn-secondary" data-add-asset-requirement>Add Asset Requirement</button>
                                    </div>
                                <?php endif; ?>
                            </section>
                            </details>

                            <?php if ($canEditCosting): ?>
                                <div class="inspection-actions">
                                    <div class="inspection-actions__group inspection-actions__group--save">
                                        <button type="submit" name="costing_action" value="save_draft" class="btn-secondary" data-save-draft formnovalidate disabled>Save Draft</button>
                                        <?php if ($workflowAction === 'complete' || $canSubmitToAdmin): ?>
                                            <button type="submit" name="costing_action" value="submit_to_admin" class="btn-primary" data-submit-costing data-confirm-submit-costing aria-disabled="false" formnovalidate><?php echo $isReturnedForRevision ? 'Resubmit to Admin' : 'Submit to Admin'; ?></button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <?php endif; ?>
                                </form>
                                </section>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
            <p class="inspection-meta" data-inspection-filter-empty role="status" hidden>No inspections match this filter.</p>
        </section>

        <div class="inspection-confirm-modal" data-complete-inspection-modal hidden>
            <div class="inspection-confirm-modal__panel" role="dialog" aria-modal="true" aria-labelledby="completeInspectionTitle">
                <h2 id="completeInspectionTitle">Submit report to Admin?</h2>
                <p>This will send the findings and estimated costs to Admin for review.</p>
                <div class="inspection-confirm-modal__actions">
                    <button type="button" class="btn-secondary" data-complete-inspection-cancel>Cancel</button>
                    <button type="button" class="btn-primary" data-complete-inspection-confirm>Submit Report</button>
                </div>
            </div>
        </div>

        <div class="inspection-confirm-modal" data-inspection-action-confirm-modal hidden>
            <div class="inspection-confirm-modal__panel" role="dialog" aria-modal="true" aria-labelledby="inspectionActionConfirmTitle">
                <div class="inspection-action-confirm__head">
                    <h2 id="inspectionActionConfirmTitle" data-inspection-action-confirm-title></h2>
                    <button type="button" class="inspection-modal__close" data-inspection-action-confirm-close aria-label="Close confirmation">&times;</button>
                </div>
                <p data-inspection-action-confirm-message></p>
                <dl class="inspection-action-confirm__summary" data-inspection-action-confirm-summary hidden>
                    <div>
                        <dt>Materials</dt>
                        <dd data-inspection-action-confirm-materials></dd>
                    </div>
                    <div>
                        <dt>Other Costs</dt>
                        <dd data-inspection-action-confirm-other-costs></dd>
                    </div>
                    <div class="inspection-action-confirm__summary-total">
                        <dt>Estimated Total</dt>
                        <dd data-inspection-action-confirm-total></dd>
                    </div>
                    <div>
                        <dt>Status after submit</dt>
                        <dd class="inspection-action-confirm__next-status">Waiting for Admin review</dd>
                    </div>
                </dl>
                <label class="inspection-action-confirm__reason" data-inspection-action-confirm-reason-wrap hidden>
                    <span>Hold Reason <span class="inspection-action-confirm__required" aria-hidden="true">*</span></span>
                    <textarea rows="3" maxlength="2000" placeholder="e.g., Waiting for site access" data-inspection-action-confirm-reason aria-required="true" aria-describedby="inspectionActionConfirmReasonError"></textarea>
                    <small id="inspectionActionConfirmReasonError" data-inspection-action-confirm-reason-error hidden aria-live="polite"></small>
                </label>
                <div class="inspection-confirm-modal__actions">
                    <button type="button" class="btn-secondary" data-inspection-action-confirm-cancel>Cancel</button>
                    <button type="button" class="btn-primary" data-inspection-action-confirm-submit></button>
                </div>
            </div>
        </div>

        <div class="inspection-confirm-modal inspection-reschedule-modal" data-engineer-reschedule-modal data-reschedule-sent="<?php echo $message === 'Reschedule request sent to Admin.' ? '1' : '0'; ?>" hidden>
            <div class="inspection-confirm-modal__panel inspection-reschedule-modal__panel" role="dialog" aria-modal="true" aria-labelledby="engineerRescheduleTitle">
                <button type="button" class="inspection-modal__close" data-engineer-reschedule-close aria-label="Close schedule change form">&times;</button>
                <h2 id="engineerRescheduleTitle">Request a Schedule Change</h2>
                <p class="inspection-reschedule-modal__notice">Your requested date will be reviewed by Admin. The official date stays unchanged until approved.</p>
                <p class="inspection-reschedule-modal__official"><span>Current official schedule</span><strong data-engineer-reschedule-official></strong></p>
                <form method="POST" data-engineer-reschedule-form novalidate>
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="inspection_id" value="" data-engineer-reschedule-inspection-id>
                    <input type="hidden" name="schedule_response_action" value="request_reschedule">
                    <label class="inspection-reschedule-field">Reason for request
                        <textarea name="schedule_response_note" required minlength="5" placeholder="Explain why the schedule needs to change." data-engineer-reschedule-reason></textarea>
                        <small data-engineer-reschedule-error="reason" hidden></small>
                    </label>
                    <div class="inspection-reschedule-fields">
                        <label class="inspection-reschedule-field">Preferred new date
                            <input type="date" name="schedule_preferred_date" min="<?php echo (new DateTimeImmutable('today', site_inspection_timezone()))->format('Y-m-d'); ?>" max="<?php echo site_inspection_latest_schedule_date(); ?>" required data-engineer-reschedule-date>
                            <small data-engineer-reschedule-error="date" hidden></small>
                        </label>
                    </div>
                    <div class="inspection-confirm-modal__actions inspection-reschedule-modal__actions">
                        <button type="button" class="btn-secondary" data-engineer-reschedule-cancel>Cancel</button>
                        <button type="submit" class="btn-primary">Continue</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="inspection-confirm-modal inspection-reschedule-modal" data-engineer-reschedule-review-modal hidden>
            <div class="inspection-confirm-modal__panel inspection-reschedule-modal__panel" role="dialog" aria-modal="true" aria-labelledby="engineerRescheduleReviewTitle">
                <h2 id="engineerRescheduleReviewTitle">Review Schedule Change Request</h2>
                <p>Please check your request before sending it to Admin.</p>
                <dl class="inspection-reschedule-review" data-engineer-reschedule-review-details></dl>
                <div class="inspection-confirm-modal__actions">
                    <button type="button" class="btn-secondary" data-engineer-reschedule-review-cancel>Cancel</button>
                    <button type="button" class="btn-primary" data-engineer-reschedule-review-submit>Submit Request</button>
                </div>
            </div>
        </div>

    </div>
</main>
<?php
$engineerJsFiles = [
    '/codesamplecaps/SHARED/toast/js/toast.js?v=20261206-1',
    '/codesamplecaps/SHARED/list-controls/js/list-controls.js?v=20261120-2',
    '/codesamplecaps/SHARED/dropdown/js/single-open.js?v=20261126-1',
    '/codesamplecaps/SHARED/action-loading/js/action-loading.js?v=20261103-2',
    '/codesamplecaps/SHARED/inspection-evidence/js/lightbox.js?v=20261216-1',
    '/codesamplecaps/SHARED/material-suggestions/js/material-suggestions.js?v=20261124-4',
    '/codesamplecaps/SHARED/form-draft/js/form-draft.js?v=20261122-1',
    '/codesamplecaps/SHARED/costing/js/costing-values.js?v=20261123-1',
    '/codesamplecaps/SHARED/modal/js/modal-scroll-lock.js?v=20261120-1',
    '/codesamplecaps/SHARED/modal/js/modal-controller.js?v=20261120-1',
    '/codesamplecaps/SHARED/form-validation/js/validation-timing.js?v=20261202-1',
    '/codesamplecaps/SHARED/feedback/js/inline-feedback.js?v=20261202-1',
    '/codesamplecaps/ENGINEER/js/site-inspections.js?v=' . rawurlencode((string)(filemtime(__DIR__ . '/../js/site-inspections.js') ?: 1)),
    '/codesamplecaps/SHARED/material-notes/js/material-notes.js?v=20261124-1',
];
require __DIR__ . '/../layout/footer.php';
?>
