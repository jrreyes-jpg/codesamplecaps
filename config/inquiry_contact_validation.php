<?php

require_once __DIR__ . '/phone_normalization.php';
require_once __DIR__ . '/inquiry_email_verification.php';

function inquiry_contact_normalize_name(string $name): string
{
    $name = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
    return mb_strtolower($name, 'UTF-8');
}

function inquiry_contact_validation_message(array $result): string
{
    $status = (string)($result['status'] ?? '');
    if ($status === 'account_email_exists') {
        return 'This email is already registered. Please use another email.';
    }
    if ($status === 'active_inquiry_exists') {
        return "You already have an active inquiry. Please wait for our team's update.";
    }
    if ($status === 'inquiry_daily_limit') {
        return 'You have reached the online inquiry limit. Please try again later.';
    }
    if ($status === 'invalid_email') {
        return inquiry_email_invalid_message();
    }

    return $status === 'server_error'
        ? 'Unable to check the client details. Try again.'
        : 'Invalid client details.';
}

function inquiry_contact_validation_result(
    mysqli $conn,
    string $name,
    string $email,
    string $phone,
    bool $allowExistingClient = false,
    bool $limitOnlineInquiries = false
): array
{
    $email = mb_strtolower(trim($email), 'UTF-8');
    if (!inquiry_email_is_valid_format($email)) {
        return ['valid' => false, 'status' => 'invalid_email', 'field' => 'email'];
    }

    // Huwag gumawa ng bagong request habang may kasalukuyang inquiry pa.
    $activeInquiryStmt = $conn->prepare(
        "SELECT id
         FROM service_inquiries
         WHERE email = ?
           AND archived_at IS NULL
           AND LOWER(TRIM(status)) NOT IN ('closed', 'cancelled', 'completed', 'archived')
         LIMIT 1"
    );
    if (!$activeInquiryStmt) {
        return ['valid' => false, 'status' => 'server_error'];
    }

    $activeInquiryStmt->bind_param('s', $email);
    if (!$activeInquiryStmt->execute()) {
        return ['valid' => false, 'status' => 'server_error'];
    }
    if ($activeInquiryStmt->get_result()->fetch_assoc()) {
        return ['valid' => false, 'status' => 'active_inquiry_exists', 'field' => 'email'];
    }

    if ($limitOnlineInquiries) {
        $sourceColumn = $conn->query("SHOW COLUMNS FROM service_inquiries LIKE 'inquiry_source'");
        if (!$sourceColumn) return ['valid' => false, 'status' => 'server_error'];
        $sourceCondition = $sourceColumn->num_rows > 0
            ? "LOWER(TRIM(COALESCE(inquiry_source, 'online'))) = 'online' AND COALESCE(admin_notes, '') NOT LIKE '[Walk-in inquiry]%'"
            : "COALESCE(admin_notes, '') NOT LIKE '[Walk-in inquiry]%'";
        $limitStmt = $conn->prepare("SELECT COUNT(*) AS total FROM service_inquiries WHERE LOWER(TRIM(email)) = ? AND created_at > NOW() - INTERVAL 24 HOUR AND $sourceCondition");
        if (!$limitStmt) return ['valid' => false, 'status' => 'server_error'];
        $limitStmt->bind_param('s', $email);
        if (!$limitStmt->execute()) return ['valid' => false, 'status' => 'server_error'];
        $count = (int)($limitStmt->get_result()->fetch_assoc()['total'] ?? 0);
        $limitStmt->close();
        if ($count >= 3) return ['valid' => false, 'status' => 'inquiry_daily_limit', 'field' => 'email'];
    }

    // Email lang ang account duplicate check. Independent ang name at phone ng inquiry.
    $stmt = $conn->prepare('SELECT id, role, status, deleted_at FROM users WHERE LOWER(email) = ? LIMIT 1');
    if (!$stmt) {
        return ['valid' => false, 'status' => 'server_error'];
    }

    $stmt->bind_param('s', $email);
    if (!$stmt->execute()) {
        return ['valid' => false, 'status' => 'server_error'];
    }

    $account = $stmt->get_result()->fetch_assoc();
    if ($account) {
        $isUsableClient = $allowExistingClient
            && (string)$account['role'] === 'client'
            && in_array((string)$account['status'], ['active', 'pending_activation'], true)
            && empty($account['deleted_at']);
        if ($isUsableClient) {
            return [
                'valid' => true,
                'status' => 'existing_client',
                'client_id' => (int)$account['id'],
                'email_verified' => false,
            ];
        }
        return ['valid' => false, 'status' => 'account_email_exists', 'field' => 'email'];
    }

    return ['valid' => true, 'status' => 'new_contact', 'email_verified' => false];
}

function inquiry_contact_lock_online_email(mysqli $conn, string $email): ?string
{
    $key = 'inquiry_' . hash('sha256', mb_strtolower(trim($email), 'UTF-8'));
    $key = substr($key, 0, 64);
    $stmt = $conn->prepare('SELECT GET_LOCK(?, 5) AS acquired');
    if (!$stmt) return null;
    $stmt->bind_param('s', $key);
    if (!$stmt->execute()) return null;
    $acquired = (int)($stmt->get_result()->fetch_assoc()['acquired'] ?? 0) === 1;
    $stmt->close();
    return $acquired ? $key : null;
}

function inquiry_contact_unlock_online_email(mysqli $conn, string $key): void
{
    $stmt = $conn->prepare('SELECT RELEASE_LOCK(?)');
    if (!$stmt) return;
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt->close();
}
