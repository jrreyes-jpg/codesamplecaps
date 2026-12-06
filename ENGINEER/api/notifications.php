<?php
define('AUTH_REQUIRED_ROLE', 'engineer');
require_once __DIR__ . '/../../config/auth_check.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/user_notifications.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function engineer_notification_backfill_assignments(mysqli $conn, int $userId): void
{
    if ($userId <= 0 || !user_notifications_table_exists($conn)) {
        return;
    }

    $stmt = $conn->prepare(
        "SELECT si.id, si.scheduled_at, s.client_name
         FROM site_inspections si
         INNER JOIN service_inquiries s
            ON s.id = si.inquiry_id
           AND s.archived_at IS NULL
         WHERE si.engineer_id = ?
           AND si.status IN ('Assigned', 'Acknowledged', 'Ongoing', 'On Hold')
           AND NOT EXISTS (
                SELECT 1
                FROM user_notifications un
                WHERE un.user_id = si.engineer_id
                  AND un.type = 'site_inspection_assignment'
                  AND un.dedupe_key LIKE CONCAT('site_inspection_assignment:', si.engineer_id, ':', si.id, ':%')
           )"
    );
    if (!$stmt) {
        return;
    }

    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $assignments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($assignments as $assignment) {
        $inspectionId = (int)($assignment['id'] ?? 0);
        if ($inspectionId <= 0) {
            continue;
        }

        $clientName = trim((string)($assignment['client_name'] ?? '')) ?: 'Client';
        $schedule = trim((string)($assignment['scheduled_at'] ?? ''));
        $scheduleTimestamp = $schedule !== '' ? strtotime($schedule) : false;
        $scheduleText = $scheduleTimestamp !== false ? date('M j, Y', $scheduleTimestamp) : 'Schedule pending';
        user_notifications_create_if_missing(
            $conn,
            $userId,
            'site_inspection_assignment',
            $inspectionId,
            'New Site Inspection Assignment',
            'Client: ' . $clientName . ' | Schedule: ' . $scheduleText,
            '/codesamplecaps/ENGINEER/dashboards/site_inspections.php?inspection_id=' . $inspectionId,
            user_notifications_site_inspection_assignment_key($userId, $inspectionId, $schedule)
        );
    }
}

function engineer_notification_assignment_items(mysqli $conn, int $userId, int $limit = 20): array
{
    if ($userId <= 0 || !user_notifications_table_exists($conn)) {
        return [];
    }

    $limit = max(1, min(50, $limit));
    $stmt = $conn->prepare(
        "SELECT un.id AS notification_id, un.reference_id AS inspection_id, s.client_name
         FROM user_notifications un
         INNER JOIN site_inspections si
            ON si.id = un.reference_id
           AND si.engineer_id = un.user_id
         INNER JOIN service_inquiries s
            ON s.id = si.inquiry_id
           AND s.archived_at IS NULL
         WHERE un.user_id = ?
           AND un.type = 'site_inspection_assignment'
           AND un.read_at IS NULL
         ORDER BY un.id DESC
         LIMIT ?"
    );
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('ii', $userId, $limit);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function engineer_notification_toast_items(mysqli $conn, int $userId, int $limit = 20): array
{
    if ($userId <= 0 || !user_notifications_table_exists($conn)) {
        return [];
    }

    $limit = max(1, min(50, $limit));
    $stmt = $conn->prepare(
        "SELECT un.id AS notification_id, un.reference_id AS inspection_id, un.type,
                un.title, un.message, un.target_url, s.client_name
         FROM user_notifications un
         INNER JOIN site_inspections si ON si.id = un.reference_id AND si.engineer_id = un.user_id
         INNER JOIN service_inquiries s ON s.id = si.inquiry_id AND s.archived_at IS NULL
         WHERE un.user_id = ?
           AND un.read_at IS NULL
           AND un.type IN ('site_inspection_assignment', 'site_inspection_schedule_updated', 'engineer_reschedule_approved', 'inspection_costing_approved', 'inspection_returned_for_revision')
         ORDER BY un.id DESC
         LIMIT ?"
    );
    if (!$stmt) {
        return [];
    }

    $stmt->bind_param('ii', $userId, $limit);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function engineer_notification_latest_id(mysqli $conn, int $userId): int
{
    if ($userId <= 0 || !user_notifications_table_exists($conn)) {
        return 0;
    }

    $activeTargetCondition = user_notifications_active_target_condition('un');
    $stmt = $conn->prepare(
        "SELECT COALESCE(MAX(un.id), 0) AS latest_id
         FROM user_notifications un
         WHERE un.user_id = ?
           AND {$activeTargetCondition}"
    );
    if (!$stmt) {
        return 0;
    }

    $stmt->bind_param('i', $userId);
    $stmt->execute();
    return (int)($stmt->get_result()->fetch_assoc()['latest_id'] ?? 0);
}

function engineer_notification_state(mysqli $conn, int $userId, bool $trackNewNotifications): array
{
    $state = user_notifications_fetch_unread_state($conn, $userId);
    $latestId = engineer_notification_latest_id($conn, $userId);
    $assignmentItems = engineer_notification_assignment_items($conn, $userId);
    $toastItems = engineer_notification_toast_items($conn, $userId);
    $unreadReportIds = [];
    if (user_notifications_table_exists($conn)) {
        $reportStmt = $conn->prepare(
            "SELECT DISTINCT un.reference_id
             FROM user_notifications un
             INNER JOIN site_inspections si ON si.id = un.reference_id AND si.engineer_id = un.user_id
             INNER JOIN service_inquiries s ON s.id = si.inquiry_id AND s.archived_at IS NULL
             WHERE un.user_id = ? AND un.read_at IS NULL
               AND un.type IN ('inspection_costing_approved', 'inspection_returned_for_revision')"
        );
        if ($reportStmt) {
            $reportStmt->bind_param('i', $userId);
            if ($reportStmt->execute()) {
                foreach ($reportStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $report) {
                    $unreadReportIds[] = (int)$report['reference_id'];
                }
            }
            $reportStmt->close();
        }
    }
    $newItems = [];

    if ($trackNewNotifications) {
        $sessionKey = 'engineer_notification_last_id';
        $isFirstPoll = !array_key_exists($sessionKey, $_SESSION);
        $previousId = (int)($_SESSION[$sessionKey] ?? 0);
        if ($isFirstPoll) {
            // Ang lumang approvals ay mananatili sa bell, hindi bagong toast.
            $newItems = array_values(array_filter(
                $toastItems,
                static fn(array $item): bool => (string)($item['type'] ?? '') !== 'inspection_costing_approved'
            ));
        } elseif ($latestId > $previousId) {
            $newItems = array_values(array_filter(
                $toastItems,
                static fn(array $item): bool => (int)($item['notification_id'] ?? 0) > $previousId
            ));
        }
        $_SESSION[$sessionKey] = max($previousId, $latestId);
    }

    return array_merge($state, [
        'latest_id' => $latestId,
        'assignment_items' => $assignmentItems,
        'toast_items' => $toastItems,
        'new_items' => $newItems,
        'unread_report_inspection_ids' => $unreadReportIds,
    ]);
}

$userId = (int)($_SESSION['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized request.']);
    exit();
}

engineer_notification_backfill_assignments($conn, $userId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    if (!auth_is_valid_csrf($payload['csrf_token'] ?? null, 'engineer_user_notifications')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid request.']);
        exit();
    }

    $notificationId = (int)($payload['notification_id'] ?? 0);
    $inspectionId = (int)($payload['inspection_id'] ?? 0);
    $readScope = (string)($payload['read_scope'] ?? '');
    $markedRead = false;
    if ($readScope === 'inspection_report' && $inspectionId > 0 && user_notifications_table_exists($conn)) {
        $markReportStmt = $conn->prepare(
            "UPDATE user_notifications un
             INNER JOIN site_inspections si ON si.id = un.reference_id AND si.engineer_id = un.user_id
             SET un.read_at = NOW()
             WHERE un.user_id = ? AND un.reference_id = ?
               AND un.read_at IS NULL
               AND un.type IN ('inspection_costing_approved', 'inspection_returned_for_revision')"
        );
        if ($markReportStmt) {
            $markReportStmt->bind_param('ii', $userId, $inspectionId);
            $markedRead = $markReportStmt->execute();
            $markReportStmt->close();
        }
    } elseif ($inspectionId > 0 && user_notifications_table_exists($conn)) {
        $markInspectionStmt = $conn->prepare(
            "UPDATE user_notifications
             SET read_at = COALESCE(read_at, NOW())
             WHERE user_id = ?
               AND reference_id = ?
               AND type IN ('site_inspection_assignment', 'site_inspection_schedule_updated')"
        );
        if ($markInspectionStmt) {
            $markInspectionStmt->bind_param('ii', $userId, $inspectionId);
            $markedRead = $markInspectionStmt->execute();
            $markInspectionStmt->close();
        }
    } elseif ($notificationId > 0) {
        $markedRead = user_notifications_mark_read($conn, $notificationId, $userId);
    }

    if (!$markedRead) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Unable to update notification.']);
        exit();
    }

    echo json_encode(array_merge(['success' => true], engineer_notification_state($conn, $userId, false)));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit();
}

echo json_encode(array_merge(['success' => true], engineer_notification_state($conn, $userId, true)));
