<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/material_category_service.php';

require_role('admin');
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'admin_material_master')) {
    http_response_code(403);
    echo json_encode(['error' => 'Security check failed. Please refresh and try again.']);
    exit;
}
try {
    $name = is_string($_POST['name'] ?? null) ? $_POST['name'] : '';
    material_category_delete($conn, $name);
    echo json_encode(['success' => true]);
} catch (InvalidArgumentException $exception) {
    http_response_code(422);
    echo json_encode(['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('Material category delete failed: ' . $exception->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Could not delete the category. Please try again.']);
}
