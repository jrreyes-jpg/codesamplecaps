<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/material_delivery_verification.php';

require_role('admin');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$receiptNo = trim((string)($_GET['receipt_no'] ?? ''));
$excludeReceiptNo = trim((string)($_GET['exclude_receipt_no'] ?? ''));
if ($receiptNo === '' || strlen($receiptNo) > 120) {
    echo json_encode(['exists' => false]);
    exit;
}

try {
    $exists = material_delivery_verification_receipt_exists($conn, $receiptNo);
    if ($exists && $excludeReceiptNo !== '' && strcasecmp($receiptNo, $excludeReceiptNo) === 0) {
        $exists = false;
    }
    echo json_encode(['exists' => $exists]);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['exists' => false]);
}
