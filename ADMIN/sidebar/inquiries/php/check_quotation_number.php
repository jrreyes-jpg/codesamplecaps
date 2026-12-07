<?php
require_once __DIR__ . '/../../../includes/admin_auth.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/inquiry_quotation_module.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'admin_create_inquiry_quotation')) {
    http_response_code(403);
    echo json_encode(['error' => 'Unable to check quotation number.']);
    exit;
}

$number = trim((string)($_POST['quotation_no'] ?? ''));
$editId = max(0, (int)($_POST['edit_id'] ?? 0));
if (strlen($number) < 3 || strlen($number) > 80 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $number)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid quotation number.']);
    exit;
}

try {
    echo json_encode(['exists' => inquiry_quote_number_exists($conn, $number, $editId)]);
} catch (Throwable $exception) {
    error_log('Quotation number check failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Unable to check quotation number.']);
}
