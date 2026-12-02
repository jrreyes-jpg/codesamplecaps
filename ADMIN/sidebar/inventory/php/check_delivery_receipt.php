<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/material_delivery_verification.php';

require_role('admin');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$receiptNo = trim((string)($_GET['receipt_no'] ?? ''));
if ($receiptNo === '' || strlen($receiptNo) > 120) {
    echo json_encode(['exists' => false]);
    exit;
}

try {
    echo json_encode(['exists' => material_delivery_verification_receipt_exists($conn, $receiptNo)]);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['exists' => false]);
}
