<?php
session_start();

// Handle the landing page inquiry form and save the quotation request safely.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /codesamplecaps/LOGIN/php/index.php');
    exit();
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../config/service_areas.php';
require_once __DIR__ . '/../../config/service_barangays.php';
require_once __DIR__ . '/../../config/inquiry_contact_validation.php';
require_once __DIR__ . '/../../config/inquiry_name_validation.php';
require_once __DIR__ . '/../../config/inquiry_preferred_date.php';
require_once __DIR__ . '/../../config/inquiry_budget.php';
require_once __DIR__ . '/../../config/inquiry_service_categories.php';
require_once __DIR__ . '/../../config/inquiry_email_verification.php';
require_once __DIR__ . '/../../services/EmailService.php';

$allowedCategories = inquiry_service_categories('Other / Not sure yet');

function redirect_to_form(string $status): void
{
    header('Location: /codesamplecaps/LOGIN/php/index.php?inquiry=' . rawurlencode($status));
    exit();
}

function normalize_text(?string $value): string
{
    return trim((string) $value);
}

function has_meaningful_letters(string $value, int $minimumLetters = 2): bool
{
    preg_match_all('/\p{L}/u', $value, $matches);
    return count($matches[0]) >= $minimumLetters;
}

function inquiry_column_exists(mysqli $conn, string $columnName): bool
{
    $stmt = $conn->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
         AND TABLE_NAME = "service_inquiries"
         AND COLUMN_NAME = ?
         LIMIT 1'
    );

    if (!$stmt) {
        return false;
    }

    $stmt->bind_param('s', $columnName);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

try {
    $nameParts = inquiry_name_parts($_POST);
    $clientName = inquiry_name_join($nameParts);
} catch (InvalidArgumentException $exception) {
    redirect_to_form('invalid');
}
$companyName = normalize_text($_POST['company_name'] ?? '');
$email = normalize_text($_POST['email'] ?? '');
$contactNo = normalize_ph_mobile(normalize_text($_POST['contact_no'] ?? ''));
$region = normalize_text($_POST['region'] ?? '');
$locationArea = normalize_text($_POST['location_area'] ?? '');
$province = service_area_storage_province($region, $locationArea);
$cityMunicipality = normalize_text($_POST['city_municipality'] ?? '');
$barangay = normalize_text($_POST['barangay'] ?? '');
$siteAddress = normalize_text($_POST['site_address'] ?? '');
$serviceCategory = normalize_text($_POST['service_category'] ?? '');
$estimatedBudget = normalize_text($_POST['estimated_budget'] ?? '');
$otherServiceDetails = normalize_text($_POST['other_service_details'] ?? '');
$description = normalize_text($_POST['description'] ?? '');
$preferredInspectionDate = normalize_text($_POST['preferred_inspection_date'] ?? '');
$submittedToken = normalize_text($_POST['inquiry_form_token'] ?? '');

$errors = [];

if (
    $submittedToken === ''
    || empty($_SESSION['inquiry_form_token'])
    || !hash_equals((string)$_SESSION['inquiry_form_token'], $submittedToken)
) {
    redirect_to_form('invalid');
}

// Isang gamit lang ang token para hindi makapagpadala ng duplicate OTP email.
unset($_SESSION['inquiry_form_token']);

if (!inquiry_name_is_valid($clientName)) {
    $errors[] = 'client_name';
}

if (
    $companyName !== ''
    && (
        mb_strlen($companyName, 'UTF-8') < 2
        || mb_strlen($companyName, 'UTF-8') > 150
        || !has_meaningful_letters($companyName, 1)
        || !preg_match("/^[\\p{L}\\p{M}\\p{N} .,'’&()\\-]+$/u", $companyName)
    )
) {
    $errors[] = 'company_name';
}

if (!inquiry_email_is_valid_format($email)) {
    $errors[] = 'email';
}

if ($contactNo === '' || !is_valid_ph_mobile($contactNo)) {
    $errors[] = 'contact_no';
}

if (!service_area_selection_is_allowed($region, $locationArea, $cityMunicipality)) {
    $errors[] = 'city_municipality';
}

if (!service_barangay_selection_is_allowed(
    $conn,
    $region,
    $locationArea,
    $cityMunicipality,
    $barangay
)) {
    $errors[] = 'barangay';
}

if (
    mb_strlen($siteAddress, 'UTF-8') < 5
    || mb_strlen($siteAddress, 'UTF-8') > 500
    || !has_meaningful_letters($siteAddress, 3)
    || !preg_match("/^[\\p{L}\\p{M}\\p{N}\\s#.,'’\/()&\\-]+$/u", $siteAddress)
) {
    $errors[] = 'site_address';
}

if ($serviceCategory === '' || !in_array($serviceCategory, $allowedCategories, true)) {
    $errors[] = 'service_category';
}

if (!inquiry_budget_is_valid($estimatedBudget)) {
    $errors[] = 'estimated_budget';
}

if (
    mb_strlen($description, 'UTF-8') < 10
    || mb_strlen($description, 'UTF-8') > 2000
    || !has_meaningful_letters($description, 5)
) {
    $errors[] = 'description';
}

if (
    $serviceCategory === 'Other / Not sure yet'
    && !inquiry_other_service_details_valid($otherServiceDetails)
) {
    $errors[] = 'other_service_details';
}

if ($preferredInspectionDate === '' || !inquiry_preferred_date_is_allowed($preferredInspectionDate)) {
    $errors[] = 'preferred_inspection_date';
}

if ($errors !== []) {
    redirect_to_form('invalid');
}

if (!inquiry_email_is_verified('public_inquiry_email_verified', $email)) {
    redirect_to_form('email_not_verified');
}

$onlineInquiryLock = inquiry_contact_lock_online_email($conn, $email);
if ($onlineInquiryLock === null) redirect_to_form('server_error');
$contactValidation = inquiry_contact_validation_result($conn, $clientName, $email, $contactNo, false, true);
if (!$contactValidation['valid']) {
    inquiry_contact_unlock_online_email($conn, $onlineInquiryLock);
    redirect_to_form((string)$contactValidation['status']);
}

$companyName = $companyName !== '' ? $companyName : null;
if ($serviceCategory === 'Other / Not sure yet' && $otherServiceDetails !== '') {
    $description .= "\n\nOther service details: " . $otherServiceDetails;
}

$hasEstimatedBudget = inquiry_column_exists($conn, 'estimated_budget');
$conn->begin_transaction();
$stmt = $hasEstimatedBudget
    ? $conn->prepare(
        "INSERT INTO service_inquiries (
            client_name, company_name, email, contact_no, province,
            city_municipality, barangay, site_address, service_category,
            estimated_budget, description, preferred_inspection_date, status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Review')"
    )
    : $conn->prepare(
        "INSERT INTO service_inquiries (
            client_name, company_name, email, contact_no, province,
            city_municipality, barangay, site_address, service_category,
            description, preferred_inspection_date, status
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending Review')"
    );
if (!$stmt) {
    $conn->rollback();
    inquiry_contact_unlock_online_email($conn, $onlineInquiryLock);
    redirect_to_form('server_error');
}

if ($hasEstimatedBudget) {
    $budgetValue = $estimatedBudget !== '' ? $estimatedBudget : null;
    $stmt->bind_param(
        'ssssssssssss',
        $clientName,
        $companyName,
        $email,
        $contactNo,
        $province,
        $cityMunicipality,
        $barangay,
        $siteAddress,
        $serviceCategory,
        $budgetValue,
        $description,
        $preferredInspectionDate
    );
} else {
    $stmt->bind_param(
        'sssssssssss',
        $clientName,
        $companyName,
        $email,
        $contactNo,
        $province,
        $cityMunicipality,
        $barangay,
        $siteAddress,
        $serviceCategory,
        $description,
        $preferredInspectionDate
    );
}
if (!$stmt->execute()) {
    $conn->rollback();
    inquiry_contact_unlock_online_email($conn, $onlineInquiryLock);
    redirect_to_form('server_error');
}
$inquiryId = (int)$stmt->insert_id;
try {
    inquiry_name_store_parts($conn, $inquiryId, $nameParts);
    $conn->commit();
    inquiry_contact_unlock_online_email($conn, $onlineInquiryLock);
} catch (Throwable $exception) {
    $conn->rollback();
    inquiry_contact_unlock_online_email($conn, $onlineInquiryLock);
    error_log('Inquiry name save failed: ' . $exception->getMessage());
    redirect_to_form('server_error');
}

// Natanggap na ang inquiry. Hindi ito final schedule email.
if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $mailer = new EmailService();
    if (!$mailer->sendInquiryReceivedConfirmation(
        $email,
        $clientName,
        $inquiryId,
        $serviceCategory,
        $preferredInspectionDate
    )) {
        error_log('Inquiry received email failed: ' . $mailer->getError());
    }
}

unset($_SESSION['public_inquiry_email_verified'], $_SESSION['public_inquiry_otp_token']);
redirect_to_form('success');
