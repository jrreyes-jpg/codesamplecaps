<?php
require_once __DIR__ . '/../../../includes/admin_auth.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/user_notifications.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function admin_inquiry_notification_state(mysqli $conn, int $userId): array
{
    $sourceColumnResult = $conn->query(
        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'service_inquiries'
           AND COLUMN_NAME = 'inquiry_source'
         LIMIT 1"
    );
    $hasSourceColumn = (bool)($sourceColumnResult && $sourceColumnResult->fetch_assoc());
    $walkInCondition = $hasSourceColumn
        ? "(COALESCE(i.inquiry_source, 'online') = 'walk_in' OR COALESCE(i.admin_notes, '') LIKE '[Walk-in inquiry]%' OR (i.client_id IS NULL AND COALESCE(i.email, '') = ''))"
        : "(COALESCE(i.admin_notes, '') LIKE '[Walk-in inquiry]%' OR (i.client_id IS NULL AND COALESCE(i.email, '') = ''))";
    $pendingCondition = "i.archived_at IS NULL AND i.viewed_at IS NULL
           AND (
                (i.status = 'Pending Review' AND i.viewed_at IS NULL AND NOT ($walkInCondition))
                OR (
                    ($walkInCondition)
                    AND i.status <> 'Not Qualified'
                    AND NOT EXISTS (SELECT 1 FROM site_inspections si WHERE si.inquiry_id = i.id)
                )
           )";
    $countResult = $conn->query(
        "SELECT COUNT(*) AS total, MAX(id) AS latest_id
         FROM service_inquiries i
         WHERE $pendingCondition"
    );
    $countRow = $countResult ? $countResult->fetch_assoc() : [];

    $inquiryItems = [];
    $itemsResult = $conn->query(
        "SELECT i.id, i.client_name, i.service_category, i.created_at,
                CASE WHEN $walkInCondition THEN 'walk_in_unassigned' ELSE 'inquiry' END AS alert_kind
         FROM service_inquiries i
         WHERE $pendingCondition
         ORDER BY i.created_at DESC, i.id DESC
         LIMIT 8"
    );
    if ($itemsResult) {
        $inquiryItems = $itemsResult->fetch_all(MYSQLI_ASSOC);
    }

    $inquiryUnreadCount = (int)($countRow['total'] ?? 0);
    $genericState = user_notifications_fetch_unread_state($conn, $userId);
    $items = [];

    foreach ($inquiryItems as $inquiry) {
        $isWalkInUnassigned = (string)($inquiry['alert_kind'] ?? '') === 'walk_in_unassigned';
        $items[] = [
            'source' => $isWalkInUnassigned ? 'walk_in_unassigned' : 'inquiry',
            'id' => (int)($inquiry['id'] ?? 0),
            'client_name' => (string)($inquiry['client_name'] ?? ''),
            'service_category' => (string)($inquiry['service_category'] ?? ''),
            'message' => $isWalkInUnassigned ? 'Walk-in inquiry needs Engineer confirmation.' : '',
            'created_at' => (string)($inquiry['created_at'] ?? ''),
        ];
    }

    foreach ($genericState['items'] as $notification) {
        $items[] = [
            'source' => 'user_notification',
            'id' => (int)($notification['id'] ?? 0),
            'title' => (string)($notification['title'] ?? ''),
            'message' => (string)($notification['message'] ?? ''),
            'target_url' => user_notifications_target_url($notification),
            'created_at' => (string)($notification['created_at'] ?? ''),
        ];
    }

    usort($items, static function (array $left, array $right): int {
        return strcmp((string)($right['created_at'] ?? ''), (string)($left['created_at'] ?? ''));
    });

    return [
        'unread_count' => $inquiryUnreadCount + (int)($genericState['unread_count'] ?? 0),
        'inquiry_unread_count' => $inquiryUnreadCount,
        'user_notification_unread_count' => (int)($genericState['unread_count'] ?? 0),
        'latest_id' => (int)($countRow['latest_id'] ?? 0),
        'items' => array_slice($items, 0, 8),
    ];
}

$userId = (int)($_SESSION['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payload = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    if (!auth_is_valid_csrf($payload['csrf_token'] ?? null, 'admin_inquiry_notifications')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid request.']);
        exit();
    }

    $source = (string)($payload['source'] ?? 'inquiry');
    if ($source === 'user_notification') {
        $notificationId = (int)($payload['notification_id'] ?? 0);
        if ($notificationId <= 0 || !user_notifications_mark_read($conn, $notificationId, $userId)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Unable to update notification.']);
            exit();
        }

        echo json_encode(array_merge(['success' => true], admin_inquiry_notification_state($conn, $userId)));
        exit();
    }

    $inquiryId = (int)($payload['inquiry_id'] ?? 0);
    if ($inquiryId <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Invalid inquiry.']);
        exit();
    }

    $stmt = $conn->prepare(
        'UPDATE service_inquiries
         SET viewed_at = COALESCE(viewed_at, NOW())
         WHERE id = ? AND archived_at IS NULL'
    );
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to update notification.']);
        exit();
    }

    $stmt->bind_param('i', $inquiryId);
    $stmt->execute();
    unset($_SESSION['super_admin_sidebar_notification_data']);

    echo json_encode(array_merge(['success' => true], admin_inquiry_notification_state($conn, $userId)));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit();
}

$state = admin_inquiry_notification_state($conn, $userId);
$isFirstPoll = !array_key_exists('admin_inquiry_notification_last_id', $_SESSION);
$previousLatestId = (int)($_SESSION['admin_inquiry_notification_last_id'] ?? 0);
$newItems = [];

if (!$isFirstPoll && $state['latest_id'] > $previousLatestId) {
    $stmt = $conn->prepare(
        "SELECT id, client_name, service_category, created_at
         FROM service_inquiries
         WHERE status = 'Pending Review'
           AND viewed_at IS NULL
           AND archived_at IS NULL
           AND id > ?
         ORDER BY id ASC"
    );
    if ($stmt) {
        $stmt->bind_param('i', $previousLatestId);
        $stmt->execute();
        $newItems = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
}

$_SESSION['admin_inquiry_notification_last_id'] = max($previousLatestId, $state['latest_id']);

$newCostingItems = [];
if (user_notifications_table_exists($conn)) {
    $latestCostingStmt = $conn->prepare(
        "SELECT COALESCE(MAX(id), 0) AS latest_id
         FROM user_notifications
         WHERE user_id = ? AND type = 'engineer_inspection_report_submitted'"
    );
    if ($latestCostingStmt) {
        $latestCostingStmt->bind_param('i', $userId);
        if ($latestCostingStmt->execute()) {
            $latestCostingId = (int)($latestCostingStmt->get_result()->fetch_assoc()['latest_id'] ?? 0);
            $costingBaselineKey = 'admin_inspection_costing_notification_last_id';
            if (array_key_exists($costingBaselineKey, $_SESSION)) {
                $previousCostingId = (int)$_SESSION[$costingBaselineKey];
                if ($latestCostingId > $previousCostingId) {
                    $activeTargetCondition = user_notifications_active_target_condition('un');
                    $costingStmt = $conn->prepare(
                        "SELECT un.id, un.reference_id, un.message, un.target_url
                         FROM user_notifications un
                         WHERE un.user_id = ?
                           AND un.type = 'engineer_inspection_report_submitted'
                           AND un.read_at IS NULL
                           AND un.id > ? AND un.id <= ?
                           AND {$activeTargetCondition}
                         ORDER BY un.id ASC"
                    );
                    if ($costingStmt) {
                        $costingStmt->bind_param('iii', $userId, $previousCostingId, $latestCostingId);
                        if ($costingStmt->execute()) {
                            $newCostingItems = $costingStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                            $_SESSION[$costingBaselineKey] = $latestCostingId;
                        }
                        $costingStmt->close();
                    }
                }
            } else {
                $_SESSION[$costingBaselineKey] = $latestCostingId;
            }
        }
        $latestCostingStmt->close();
    }
}

$newAcceptedQuotations = [];
if (user_notifications_table_exists($conn)) {
    $latestAcceptedStmt = $conn->prepare(
        "SELECT COALESCE(MAX(id), 0) AS latest_id FROM user_notifications
         WHERE user_id = ? AND type = 'client_quotation_response' AND title = 'Quotation Accepted by Client'"
    );
    if ($latestAcceptedStmt) {
        $latestAcceptedStmt->bind_param('i', $userId);
        if ($latestAcceptedStmt->execute()) {
            $latestAcceptedId = (int)($latestAcceptedStmt->get_result()->fetch_assoc()['latest_id'] ?? 0);
            $acceptedBaselineKey = 'admin_quotation_accepted_notification_last_id';
            if (array_key_exists($acceptedBaselineKey, $_SESSION)) {
                $previousAcceptedId = (int)$_SESSION[$acceptedBaselineKey];
                if ($latestAcceptedId > $previousAcceptedId) {
                    $acceptedStmt = $conn->prepare(
                        "SELECT un.id, un.reference_id, inquiry.client_name
                         FROM user_notifications un
                         INNER JOIN inquiry_quotation_drafts quotation ON quotation.id = un.reference_id
                         INNER JOIN service_inquiries inquiry ON inquiry.id = quotation.inquiry_id
                         WHERE un.user_id = ? AND un.type = 'client_quotation_response'
                           AND un.title = 'Quotation Accepted by Client' AND un.read_at IS NULL
                           AND inquiry.archived_at IS NULL AND un.id > ? AND un.id <= ?
                         ORDER BY un.id ASC"
                    );
                    if ($acceptedStmt) {
                        $acceptedStmt->bind_param('iii', $userId, $previousAcceptedId, $latestAcceptedId);
                        if ($acceptedStmt->execute()) {
                            $newAcceptedQuotations = $acceptedStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                            $_SESSION[$acceptedBaselineKey] = $latestAcceptedId;
                        }
                        $acceptedStmt->close();
                    }
                }
            } else {
                $_SESSION[$acceptedBaselineKey] = $latestAcceptedId;
            }
        }
        $latestAcceptedStmt->close();
    }
}

echo json_encode(array_merge($state, [
    'success' => true,
    'show_unread_summary' => $isFirstPoll && $state['inquiry_unread_count'] > 0,
    'new_items' => $newItems,
    'new_costing_items' => $newCostingItems,
    'new_accepted_quotations' => $newAcceptedQuotations,
]));
