<?php
require_once __DIR__ . '/../../../includes/admin_auth.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/audit_log.php';
require_once __DIR__ . '/../../../../config/inquiry_quotation_module.php';
require_once __DIR__ . '/../../../../config/material_stock.php';

$editId = (int)($_GET['edit_id'] ?? $_POST['edit_id'] ?? 0);
$isEditMode = $editId > 0;
$quotationDraft = null;
$savedItems = [];

if ($isEditMode) {
    $draftStmt = $conn->prepare(
        'SELECT id, inquiry_id, parent_draft_id, revision_no, quotation_no, status, subtotal, profit_margin_percent, profit_amount, grand_total, down_payment_percent
         FROM inquiry_quotation_drafts
         WHERE id = ? LIMIT 1'
    );
    if (!$draftStmt) {
        http_response_code(500);
        exit('Unable to load quotation draft.');
    }

    $draftStmt->bind_param('i', $editId);
    $draftStmt->execute();
    $quotationDraft = $draftStmt->get_result()->fetch_assoc();

    if (!$quotationDraft || inquiry_quote_normalize_status((string)$quotationDraft['status']) !== 'draft') {
        $_SESSION['inquiry_center_flash'] = 'Only draft quotations can be edited.';
        header('Location: /codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php');
        exit();
    }

    $inquiryId = (int)$quotationDraft['inquiry_id'];
    $savedItems = inquiry_quote_fetch_items($conn, $editId);
} else {
    $inquiryId = (int)($_GET['inquiry_id'] ?? $_POST['inquiry_id'] ?? 0);
}

$isInitialQuotationDraft = !$isEditMode
    || (empty($quotationDraft['parent_draft_id']) && (int)($quotationDraft['revision_no'] ?? 0) === 0);
$quotationVersion = $isInitialQuotationDraft ? 0 : (int)($quotationDraft['revision_no'] ?? 0);
$quotationDraftLabel = $isInitialQuotationDraft ? 'Admin quotation draft' : 'Quotation R' . $quotationVersion . ' draft';

if ($inquiryId <= 0) {
    header('Location: /codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php');
    exit();
}

$inquiryStmt = $conn->prepare(
    'SELECT id, client_name, company_name, email, contact_no, province, city_municipality,
            barangay, site_address, service_category, description, status
     FROM service_inquiries
     WHERE id = ? LIMIT 1'
);

if (!$inquiryStmt) {
    http_response_code(500);
    exit('Unable to load inquiry.');
}

$inquiryStmt->bind_param('i', $inquiryId);
$inquiryStmt->execute();
$inquiry = $inquiryStmt->get_result()->fetch_assoc();

if (!$inquiry || (!$isEditMode && (string)$inquiry['status'] !== 'Verified Lead')) {
    $_SESSION['inquiry_center_flash'] = 'Only verified leads can have quotations created.';
    header('Location: /codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php');
    exit();
}

if (!$isEditMode) {
    $existingStmt = $conn->prepare(
        'SELECT id FROM inquiry_quotation_drafts WHERE inquiry_id = ? ORDER BY updated_at DESC, id DESC LIMIT 1'
    );
    if ($existingStmt) {
        $existingStmt->bind_param('i', $inquiryId);
        $existingStmt->execute();
        if ($existingStmt->get_result()->fetch_assoc()) {
            $_SESSION['inquiry_center_flash'] = 'This inquiry already has a quotation.';
            header('Location: /codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?open=inquiryModal' . $inquiryId);
            exit();
        }
    }
}

$csrfToken = auth_csrf_token('admin_create_inquiry_quotation');
$unitOptionsByType = [
    'material' => ['unit', 'pcs', 'meter', 'roll', 'box', 'pack', 'set', 'kg', 'liter'],
    'labor' => ['person', 'hour', 'day', 'lot'],
    'misc_safety_temp' => ['unit', 'pcs', 'set', 'lot', 'day'],
    'transport' => ['trip', 'day', 'lot'],
    'management_overhead_commission' => ['lot'],
];
$wholeCountUnits = ['pcs', 'roll', 'box', 'pack', 'set', 'lot', 'person', 'unit', 'trip'];
$materialOptions = material_stock_fetch_active_materials($conn);
$materialUnitsById = [];
$materialNamesById = [];
$materialAvailableById = [];
foreach ($materialOptions as $materialOption) {
    $materialUnitsById[(int)$materialOption['id']] = (string)$materialOption['unit'];
    $materialNamesById[(int)$materialOption['id']] = (string)$materialOption['material_name'];
    $materialAvailableById[(int)$materialOption['id']] = material_stock_available_quantity($materialOption);
}

function inquiry_quote_render_unit_options(array $unitOptionsByType, array $materialUnitsById, string $itemType, int $materialId, string $currentUnit): void
{
    $unitChoices = $unitOptionsByType[$itemType] ?? ['unit', 'lot'];
    $isLinkedMaterial = $itemType === 'material' && $materialId > 0 && isset($materialUnitsById[$materialId]);
    if ($isLinkedMaterial) {
        $unitChoices = [$materialUnitsById[$materialId]];
    }

    if (!$isLinkedMaterial && $currentUnit === '') {
        echo '<option value="" selected disabled>Select unit</option>';
    }

    foreach ($unitChoices as $unitChoice) {
        $isSelected = strtolower($currentUnit) === strtolower($unitChoice);
        echo '<option value="' . htmlspecialchars($unitChoice, ENT_QUOTES, 'UTF-8') . '"' . ($isSelected ? ' selected' : '') . '>'
            . htmlspecialchars($unitChoice, ENT_QUOTES, 'UTF-8') . '</option>';
    }
}

$savedQuotationNo = $isEditMode ? (string)$quotationDraft['quotation_no'] : '';
if ($isInitialQuotationDraft && inquiry_quote_is_system_placeholder_number($savedQuotationNo)) {
    $savedQuotationNo = '';
}
$quotationNo = trim((string)($_POST['quotation_no'] ?? $savedQuotationNo));
if ($isEditMode && !$isInitialQuotationDraft) {
    $quotationNo = (string)$quotationDraft['quotation_no'];
}
$error = '';
$defaultItems = $savedItems ?: [[
    'item_type' => 'material',
    'material_id' => '',
    'item_name' => '',
    'quantity' => '',
    'unit' => '',
    'unit_cost' => '',
    'notes' => '',
]];
$postedTypes = is_array($_POST['item_type'] ?? null) ? $_POST['item_type'] : array_column($defaultItems, 'item_type');
$postedMaterialIds = is_array($_POST['material_id'] ?? null) ? $_POST['material_id'] : array_column($defaultItems, 'material_id');
$postedNames = is_array($_POST['item_name'] ?? null) ? $_POST['item_name'] : array_column($defaultItems, 'item_name');
$postedQuantities = is_array($_POST['quantity'] ?? null) ? $_POST['quantity'] : array_column($defaultItems, 'quantity');
$postedUnits = is_array($_POST['unit'] ?? null) ? $_POST['unit'] : array_column($defaultItems, 'unit');
$postedUnitCosts = is_array($_POST['unit_cost'] ?? null) ? $_POST['unit_cost'] : array_column($defaultItems, 'unit_cost');
$postedNotes = is_array($_POST['item_notes'] ?? null) ? $_POST['item_notes'] : array_column($defaultItems, 'notes');
$postedNonStockChoices = is_array($_POST['non_stock_choice'] ?? null)
    ? $_POST['non_stock_choice']
    : array_fill(0, count($postedNames), '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    foreach ($postedTypes as $postedIndex => $postedType) {
        $hasFreeTextMaterial = inquiry_quote_normalize_item_type((string)$postedType) === 'material'
            && trim((string)($postedNames[$postedIndex] ?? '')) !== ''
            && (int)($postedMaterialIds[$postedIndex] ?? 0) <= 0;
        if ($hasFreeTextMaterial) {
            $postedMaterialIds[$postedIndex] = 'manual';
            // Dating na saved Non-stock item ito. Keep ito sa quotation.
            $postedNonStockChoices[$postedIndex] = 'keep';
        }
    }
}
$materialRowIndexes = [];
$directCostValues = array_fill_keys(array_keys(inquiry_quote_item_type_options()), 0.0);
foreach ($postedTypes as $postedIndex => $postedType) {
    $normalizedType = inquiry_quote_normalize_item_type((string)$postedType);
    if ($normalizedType === 'material') {
        $materialRowIndexes[] = $postedIndex;
        continue;
    }
    if ($normalizedType !== '' && array_key_exists($normalizedType, $directCostValues)) {
        $directCostValues[$normalizedType] += (float)($postedQuantities[$postedIndex] ?? 0)
            * (float)($postedUnitCosts[$postedIndex] ?? 0);
    }
}
if ($materialRowIndexes === []) {
    $blankMaterialIndex = count($postedNames);
    $postedTypes[$blankMaterialIndex] = 'material';
    $postedMaterialIds[$blankMaterialIndex] = '';
    $postedNames[$blankMaterialIndex] = '';
    $postedQuantities[$blankMaterialIndex] = '';
    $postedUnits[$blankMaterialIndex] = '';
    $postedUnitCosts[$blankMaterialIndex] = '';
    $postedNotes[$blankMaterialIndex] = '';
    $materialRowIndexes[] = $blankMaterialIndex;
}
$directCostTypes = inquiry_quote_item_type_options();
unset($directCostTypes['material']);
$isQuotationPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$quotationSubmitAction = (string)($_POST['quotation_submit_action'] ?? 'save_draft');
$shouldSendToClient = $quotationSubmitAction === 'send_to_client';
$leaveAfterSave = trim((string)($_POST['leave_after_save'] ?? ''));
if ($leaveAfterSave !== '') {
    $leaveAfterSaveParts = parse_url($leaveAfterSave);
    $leaveAfterSavePath = is_array($leaveAfterSaveParts) ? (string)($leaveAfterSaveParts['path'] ?? '') : '';
    $isAllowedAdminDestination = str_starts_with($leaveAfterSavePath, '/codesamplecaps/ADMIN/');
    $isAllowedLogoutDestination = $leaveAfterSavePath === '/codesamplecaps/LOGIN/php/logout.php';
    if ($isAllowedAdminDestination || $isAllowedLogoutDestination) {
        $leaveAfterSave = $leaveAfterSavePath
            . (isset($leaveAfterSaveParts['query']) ? '?' . $leaveAfterSaveParts['query'] : '');
    } else {
        $leaveAfterSave = '';
    }
}
$marginPercentRaw = trim((string)($_POST['profit_margin_percent'] ?? ($quotationDraft['profit_margin_percent'] ?? 15)));
// Kapag draft lang, blank markup ay 0% muna.
if ($isQuotationPost && !$shouldSendToClient && $marginPercentRaw === '') {
    $marginPercentRaw = '0';
}
$marginPercent = is_numeric($marginPercentRaw) ? (float)$marginPercentRaw : 0.0;
$markupError = '';
$quotationNonSpaceLength = strlen((string)preg_replace('/\s+/', '', $quotationNo));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'admin_create_inquiry_quotation')) {
        $error = 'Your form expired. Please refresh and try again.';
    } elseif (($shouldSendToClient || $quotationNo !== '') && $quotationNonSpaceLength < 3) {
        $error = 'Minimum of 3 characters required.';
    } elseif ($quotationNo !== '' && (strlen($quotationNo) > 80 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', $quotationNo))) {
        $error = 'Use only letters, numbers, dash, slash, underscore, or period for the quotation number.';
    } elseif ($marginPercentRaw === '') {
        $markupError = 'Markup is required.';
        $error = $markupError;
    } elseif (!is_numeric($marginPercentRaw) || !is_finite($marginPercent)) {
        $markupError = 'Markup must be a number from 0 to 100%.';
        $error = $markupError;
    } elseif ($marginPercent < 0) {
        $markupError = 'Markup cannot be negative.';
        $error = $markupError;
    } elseif ($marginPercent > 100) {
        $markupError = 'Markup cannot be greater than 100%.';
        $error = $markupError;
    } elseif (count($postedNames) === 0 || count($postedNames) > 50) {
        $error = 'Add from 1 to 50 quotation items only.';
    } else {
        $allowedTypes = array_keys(inquiry_quote_item_type_options());
        $quotationItems = [];
        $subtotal = 0.0;
        $stockShortageItems = [];
        $acknowledgedStockIds = array_filter(explode(',', (string)($_POST['stock_warning_material_ids'] ?? '')), 'ctype_digit');

        $seenMaterialIds = [];
        foreach ($postedNames as $index => $postedName) {
            $itemName = trim((string)$postedName);
            $itemType = inquiry_quote_normalize_item_type((string)($postedTypes[$index] ?? ''));
            $quantityRaw = trim((string)($postedQuantities[$index] ?? ''));
            $quantity = is_numeric($quantityRaw) ? (float)$quantityRaw : 0.0;
            $unit = trim((string)($postedUnits[$index] ?? 'unit'));
            $unitCostRaw = trim((string)($postedUnitCosts[$index] ?? ''));
            if ($itemType !== 'material' && $unitCostRaw === '') {
                $unitCostRaw = '0';
            }
            $unitCost = is_numeric($unitCostRaw) ? (float)$unitCostRaw : 0.0;
            $notes = trim((string)($postedNotes[$index] ?? ''));
            $materialReference = trim((string)($postedMaterialIds[$index] ?? ''));
            $materialId = $itemType === 'material' ? (int)$materialReference : 0;
            $nonStockChoice = trim((string)($postedNonStockChoices[$index] ?? ''));
            $matchingStockId = 0;

            if ($itemType === 'material' && $materialReference === 'manual') {
                foreach ($materialNamesById as $stockId => $stockName) {
                    if (mb_strtolower(trim($stockName), 'UTF-8') === mb_strtolower($itemName, 'UTF-8')) {
                        $matchingStockId = (int)$stockId;
                        break;
                    }
                }
            }

            // Notes ay para lang sa Non-stock material.
            if ($itemType === 'material' && $materialId > 0) {
                $notes = '';
            }

            if (!in_array($itemType, $allowedTypes, true)) {
                $error = 'Please select a valid item type.';
                break;
            }
            if ($itemType === 'material' && $materialReference !== 'manual' && $materialId <= 0) {
                $error = 'Pick material.';
                break;
            }
            if ($matchingStockId > 0) {
                if ($nonStockChoice !== 'keep') {
                    $error = 'Choose Use from stock or Keep as Non-stock.';
                    break;
                }
                $notes = preg_replace('/\s+/u', ' ', $notes) ?? $notes;
                if (mb_strlen($notes) < 5 || mb_strlen($notes) > 200 || preg_match('/\p{L}/u', $notes) !== 1) {
                    $error = 'Enter a short reason for keeping this as Non-stock.';
                    break;
                }
            }
            if (mb_strlen($notes) > 200) {
                $error = 'Material note must be 200 characters or less.';
                break;
            }
            if ($materialId > 0 && !material_stock_material_exists($conn, $materialId)) {
                $error = 'Pick material again.';
                break;
            }
            if ($materialId > 0 && isset($seenMaterialIds[$materialId])) {
                $error = 'Material already added.';
                break;
            }
            if ($materialId > 0) {
                $seenMaterialIds[$materialId] = true;
            }
            if ($itemType === 'material' && $materialId > 0) {
                $itemName = $materialNamesById[$materialId] ?? '';
            }
            if ($itemName === '' || strlen($itemName) > 180) {
                $error = 'Enter item name.';
                break;
            }
            if ($quantityRaw === '') {
                $error = 'Enter quantity.';
                break;
            }
            if (!is_numeric($quantityRaw) || !is_finite($quantity) || $quantity <= 0 || $quantity > 999999) {
                $error = 'Use quantity above 0.';
                break;
            }
            if ($unitCostRaw === '') {
                $error = 'Enter cost.';
                break;
            }
            $minimumUnitCost = $itemType === 'material' ? 0.01 : 0.0;
            if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $unitCostRaw) || !is_finite($unitCost) || $unitCost < $minimumUnitCost || $unitCost > 999999999) {
                $error = $itemType === 'material' ? 'Use material amount above 0.' : 'Use an amount of 0 or higher.';
                break;
            }
            if ($unit === '' || strlen($unit) > 30 || strlen($notes) > 2000) {
                $error = 'Pick a valid unit.';
                break;
            }
            if ($itemType === 'material' && $materialId > 0) {
                $materialUnit = $materialUnitsById[$materialId] ?? '';
                if ($materialUnit === '' || strcasecmp($unit, $materialUnit) !== 0) {
                $error = 'Material unit cannot change.';
                    break;
                }
            } elseif (!in_array(strtolower($unit), $unitOptionsByType[$itemType] ?? [], true)) {
                $error = 'Pick a valid unit.';
                break;
            }
            if (in_array(strtolower($unit), $wholeCountUnits, true) && $quantity !== floor($quantity)) {
                $error = 'Use a whole quantity.';
                break;
            }

            $lineTotal = round($quantity * $unitCost, 2);
            if ($shouldSendToClient && $itemType === 'material' && $materialId > 0
                && $quantity > (float)($materialAvailableById[$materialId] ?? 0)) {
                $stockShortageItems[$materialId] = $itemName;
            }
            $subtotal += $lineTotal;
            $quotationItems[] = [
                'type' => $itemType,
                'material_id' => $materialId > 0 ? $materialId : null,
                'name' => $itemName,
                'quantity' => $quantity,
                'unit' => $unit,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
                'notes' => $notes,
            ];
        }

        if ($error === '' && $subtotal <= 0) {
            $error = 'Quotation total must be greater than zero.';
        }

        if ($error === '' && $stockShortageItems !== []
            && array_diff(array_map('strval', array_keys($stockShortageItems)), $acknowledgedStockIds) !== []) {
            $error = 'Stock has changed. Review the shortage warning before sending the quotation.';
        }

        // Sa draft, huwag harangin kung parehong quotation no. lang ang naka-save na.
        // Kapag Send to Client, laging check para unique ang official quotation no.
        $savedDraftQuotationNo = $isEditMode ? trim((string)($quotationDraft['quotation_no'] ?? '')) : '';
        $quotationNumberChanged = !$isEditMode || $quotationNo !== $savedDraftQuotationNo;
        if ($error === '' && $quotationNo !== '' && ($shouldSendToClient || $quotationNumberChanged)) {
            $numberStmt = $conn->prepare(
                'SELECT id FROM inquiry_quotation_drafts WHERE quotation_no = ? AND id <> ? LIMIT 1'
            );
            if (!$numberStmt) {
                $error = 'Unable to check the quotation number.';
            } else {
                $numberStmt->bind_param('si', $quotationNo, $editId);
                $numberStmt->execute();
                if ($numberStmt->get_result()->fetch_assoc()) {
                    $error = 'Quotation number already exists.';
                }
            }
        }

        if ($error === '') {
            $storedQuotationNo = $quotationNo;
            if ($storedQuotationNo === '') {
                $storedQuotationNo = $isEditMode && inquiry_quote_is_system_placeholder_number((string)($quotationDraft['quotation_no'] ?? ''))
                    ? (string)$quotationDraft['quotation_no']
                    : inquiry_quote_generate_number();
            }
            $profitAmount = round($subtotal * ($marginPercent / 100), 2);
            $grandTotal = round($subtotal + $profitAmount, 2);
            $downPaymentPercent = 50.0;
            $status = 'Draft';
            $adminId = (int)($_SESSION['user_id'] ?? 0);
            $draftWasSaved = false;

            $conn->begin_transaction();
            try {
                if ($isEditMode) {
                    $lockStmt = $conn->prepare('SELECT status FROM inquiry_quotation_drafts WHERE id = ? FOR UPDATE');
                    if (!$lockStmt) {
                        throw new RuntimeException('Unable to lock quotation draft.');
                    }
                    $lockStmt->bind_param('i', $editId);
                    $lockStmt->execute();
                    $lockedDraft = $lockStmt->get_result()->fetch_assoc();
                    if (!$lockedDraft || inquiry_quote_normalize_status((string)$lockedDraft['status']) !== 'draft') {
                        throw new RuntimeException('Only draft quotations can be edited.');
                    }

                    $stmt = $conn->prepare(
                        'UPDATE inquiry_quotation_drafts
                         SET quotation_no = ?, subtotal = ?, profit_margin_percent = ?, profit_amount = ?, grand_total = ?, down_payment_percent = ?
                         WHERE id = ?'
                    );
                    if (!$stmt) {
                        throw new RuntimeException('Unable to prepare quotation update.');
                    }
                    $stmt->bind_param('sdddddi', $storedQuotationNo, $subtotal, $marginPercent, $profitAmount, $grandTotal, $downPaymentPercent, $editId);
                    $stmt->execute();
                    $draftId = $editId;

                    $deleteItems = $conn->prepare('DELETE FROM inquiry_quotation_items WHERE draft_id = ?');
                    if (!$deleteItems) {
                        throw new RuntimeException('Unable to prepare quotation item update.');
                    }
                    $deleteItems->bind_param('i', $draftId);
                    $deleteItems->execute();

                } else {
                    $stmt = $conn->prepare(
                        'INSERT INTO inquiry_quotation_drafts
                         (inquiry_id, inspection_id, quotation_no, subtotal, profit_margin_percent, profit_amount, grand_total, down_payment_percent, status, created_by)
                         VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    if (!$stmt) {
                        throw new RuntimeException('Unable to prepare quotation.');
                    }

                    $stmt->bind_param('isdddddsi', $inquiryId, $storedQuotationNo, $subtotal, $marginPercent, $profitAmount, $grandTotal, $downPaymentPercent, $status, $adminId);
                    $stmt->execute();
                    $draftId = (int)$conn->insert_id;
                }

                $itemStmt = $conn->prepare(
                    'INSERT INTO inquiry_quotation_items
                     (draft_id, item_type, material_id, item_name, quantity, unit, unit_cost, line_total, notes)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                if (!$itemStmt) {
                    throw new RuntimeException('Unable to prepare quotation items.');
                }

                foreach ($quotationItems as $item) {
                    $itemStmt->bind_param('isisdsdds', $draftId, $item['type'], $item['material_id'], $item['name'], $item['quantity'], $item['unit'], $item['unit_cost'], $item['line_total'], $item['notes']);
                    $itemStmt->execute();
                }

                if (!$isEditMode) {
                    inquiry_quote_add_history($conn, $draftId, null, 'draft', 'Admin created quotation from verified inquiry.', $adminId, 'admin');
                }
                $conn->commit();
                $draftWasSaved = true;

                $oldAuditData = $isEditMode ? [
                    'subtotal' => (float)$quotationDraft['subtotal'],
                    'profit_margin_percent' => (float)$quotationDraft['profit_margin_percent'],
                    'profit_amount' => (float)$quotationDraft['profit_amount'],
                    'grand_total' => (float)$quotationDraft['grand_total'],
                    'down_payment_percent' => (float)$quotationDraft['down_payment_percent'],
                ] : null;
                audit_log_event($conn, $adminId, $isEditMode ? 'update_inquiry_quotation_draft' : 'create_inquiry_quotation_direct', 'quotation', $draftId, $oldAuditData, [
                    'inquiry_id' => $inquiryId,
                    'quotation_no' => $storedQuotationNo,
                    'subtotal' => $subtotal,
                    'profit_margin_percent' => $marginPercent,
                    'grand_total' => $grandTotal,
                    'down_payment_percent' => $downPaymentPercent,
                ]);

                if ($shouldSendToClient) {
                    inquiry_quote_send_to_client($conn, $draftId, $adminId);
                    audit_log_event($conn, $adminId, 'send_inquiry_quotation_to_client', 'quotation', $draftId, ['status' => 'draft'], ['status' => 'sent']);
                }

                $_SESSION['auth_flash'] = [
                    'type' => 'success',
                    'message' => $shouldSendToClient
                        ? 'Quotation saved and sent to the client.'
                        : 'Draft saved.',
                ];
                if (!$shouldSendToClient && $leaveAfterSave !== '') {
                    header('Location: ' . $leaveAfterSave);
                    exit();
                }
                $redirectStatus = $shouldSendToClient ? 'sent' : 'draft';
                header('Location: /codesamplecaps/ADMIN/sidebar/quotations/php/quotations.php?status=' . $redirectStatus . '&id=' . $draftId);
                exit();
            } catch (Throwable $throwable) {
                if (!$draftWasSaved) {
                    $conn->rollback();
                }
                error_log('Inquiry quotation save failed: ' . $throwable->getMessage());
                if ($shouldSendToClient && $draftWasSaved) {
                    $_SESSION['auth_flash'] = [
                        'type' => 'warning',
                        'message' => 'Quotation was saved as Draft, but the email was not sent. Please try again.',
                    ];
                    header('Location: /codesamplecaps/ADMIN/sidebar/inquiries/php/create_quotation.php?edit_id=' . $draftId);
                    exit();
                }
                $error = $shouldSendToClient
                    ? 'Unable to save and send the quotation.'
                    : ($isEditMode ? 'Unable to update quotation draft.' : 'Unable to create quotation. Please check the quotation database setup.');
            }
        }
    }
}

$adminPageTitle = ($isEditMode ? 'Edit Quotation' : 'Create Quotation') . ' - Edge Automation';
$adminCssFiles = [
    '/codesamplecaps/ADMIN/common/css/admin-common.css',
    '/codesamplecaps/SHARED/toast/css/toast.css',
    '/codesamplecaps/SHARED/action-loading/css/action-loading.css?v=20261103-3',
    '/codesamplecaps/SHARED/form-validation/css/form-validation.css?v=20261116-1',
    '/codesamplecaps/SHARED/material-suggestions/css/material-suggestions.css?v=20261124-13',
    '/codesamplecaps/SHARED/material-row/css/material-row.css?v=20261124-4',
    '/codesamplecaps/SHARED/material-notes/css/material-notes.css?v=20261124-2',
    '/codesamplecaps/ADMIN/sidebar/inquiries/css/inquiries.css?v=20261206-1',
];
$adminJsFiles = [
    '/codesamplecaps/ADMIN/common/js/admin-common.js',
    '/codesamplecaps/SHARED/toast/js/toast.js',
    '/codesamplecaps/SHARED/action-loading/js/action-loading.js?v=20261103-2',
    '/codesamplecaps/SHARED/form-validation/js/form-validation.js?v=20261116-1',
    '/codesamplecaps/SHARED/form-validation/js/first-invalid-focus.js',
    '/codesamplecaps/SHARED/form-draft/js/form-draft.js?v=20261122-1',
    '/codesamplecaps/SHARED/costing/js/costing-values.js?v=20261123-1',
    '/codesamplecaps/SHARED/material-suggestions/js/material-suggestions.js?v=20261124-4',
    '/codesamplecaps/SHARED/material-notes/js/material-notes.js?v=20261124-2',
    '/codesamplecaps/ADMIN/sidebar/inquiries/js/inquiries.js?v=20261207-1',
];

include __DIR__ . '/../../../layout/header.php';
include __DIR__ . '/../../../admin_sidebar.php';
?>

<main class="main-content admin-dashboard-content initial-quotation-editor shared-page-surface">
    <div class="inquiries-shell quotation-create-shell" data-quotation-create>
        <?php if ($error !== ''): ?>
            <div class="shared-toast shared-toast--error" role="alert" data-shared-toast>
                <span><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></span>
                <button type="button" class="shared-toast__close" data-shared-toast-close aria-label="Close notification">&times;</button>
                <span class="shared-toast__progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <section class="quotation-create-card admin-flat-panel">
            <a href="<?php echo $isEditMode ? '/codesamplecaps/ADMIN/sidebar/quotations/php/quotations.php?status=draft' : '/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?inquiry_id=' . $inquiryId . '&amp;tab=quotation'; ?>" class="quotation-create-back shared-back-button" data-quotation-back>&larr; Back to <?php echo $isEditMode ? 'Quotations' : 'Inquiries'; ?></a>

            <div class="quotation-create-heading">
                <div class="quotation-create-title-row">
                    <h1><?php echo $isEditMode ? 'Edit Quotation' : 'Create Quotation'; ?></h1>
                    <span class="quotation-create-status">Draft</span>
                </div>
                <div class="quotation-create-number">
                    <label for="quotationNumber">Quotation No. <span class="quotation-required-mark" aria-hidden="true">*</span></label>
                    <input id="quotationNumber" form="quotationCreateForm" type="text" name="quotation_no" maxlength="80" value="<?php echo htmlspecialchars($quotationNo, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Enter official Edge number" autocomplete="off" aria-describedby="quotationNumberError"<?php echo !$isInitialQuotationDraft ? ' readonly aria-readonly="true"' : ''; ?>>
                    <span id="quotationNumberError" class="shared-field-error shared-field-error--reserved" data-quotation-number-error aria-live="polite" hidden></span>
                    <?php if (!$isInitialQuotationDraft): ?>
                        <small>Revision number is based on the original quotation.</small>
                    <?php endif; ?>
                </div>
            </div>

            <div class="shared-info-grid">
                <div class="shared-info-card"><span class="shared-info-label">Client</span><strong><?php echo htmlspecialchars((string)$inquiry['client_name'], ENT_QUOTES, 'UTF-8'); ?></strong><?php if (trim((string)$inquiry['company_name']) !== ''): ?><small><?php echo htmlspecialchars((string)$inquiry['company_name'], ENT_QUOTES, 'UTF-8'); ?></small><?php endif; ?></div>
                <div class="shared-info-card"><span class="shared-info-label">Service</span><strong><?php echo htmlspecialchars((string)$inquiry['service_category'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                <div class="shared-info-card"><span class="shared-info-label">Location</span><strong><?php echo htmlspecialchars(trim((string)$inquiry['site_address'] . ', ' . (string)$inquiry['barangay'] . ', ' . (string)$inquiry['city_municipality'] . ', ' . (string)$inquiry['province'], ' ,'), ENT_QUOTES, 'UTF-8'); ?></strong></div>
            </div>

            <?php $projectDescription = trim((string)($inquiry['description'] ?? '')); ?>
            <section class="quotation-create-scope" aria-labelledby="quotationProjectDescription">
                <span id="quotationProjectDescription">Project Description</span>
                <p><?php echo htmlspecialchars($projectDescription !== '' ? $projectDescription : 'No scope description provided.', ENT_QUOTES, 'UTF-8'); ?></p>
                <?php if (mb_strlen($projectDescription, 'UTF-8') > 160): ?>
                    <button type="button" class="quotation-create-scope__view" data-material-notes-open data-material-notes-title="Project Description" data-material-notes-hide-subject data-material-notes="<?php echo htmlspecialchars($projectDescription, ENT_QUOTES, 'UTF-8'); ?>">View Description</button>
                <?php endif; ?>
            </section>

            <form id="quotationCreateForm" method="POST" class="quotation-create-form" data-quotation-create-form data-quotation-edit-mode="<?php echo $isEditMode ? 'true' : 'false'; ?>" data-initial-quotation="<?php echo $isInitialQuotationDraft ? 'true' : 'false'; ?>" data-quotation-id="<?php echo $editId; ?>" data-quotation-inquiry-id="<?php echo $inquiryId; ?>" data-quotation-client-email="<?php echo htmlspecialchars((string)$inquiry['email'], ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="inquiry_id" value="<?php echo $inquiryId; ?>">
                <input type="hidden" name="quotation_submit_action" value="save_draft" data-quotation-submit-action>
                <input type="hidden" name="stock_warning_material_ids" value="" data-quotation-stock-warning-ids>
                <input type="hidden" name="leave_after_save" value="" data-quotation-leave-after-save>
                <?php if ($isEditMode): ?>
                    <input type="hidden" name="edit_id" value="<?php echo $editId; ?>">
                <?php endif; ?>

                <div class="quotation-create-section-head">
                    <div>
                        <h2>Quotation Cost Breakdown</h2>
                    </div>
                </div>

                <div class="quotation-create-items" data-quotation-items>
                    <?php foreach ($materialRowIndexes as $index): ?>
                        <?php
                        $postedName = (string)($postedNames[$index] ?? '');
                        $rowType = 'material';
                        $rowMaterialId = (int)($postedMaterialIds[$index] ?? 0);
                        $rowUnit = (string)($postedUnits[$index] ?? '');
                        $rowUnitLocked = $rowType === 'material' && $rowMaterialId > 0;
                        $rowNameLocked = $rowUnitLocked;
                        $rowIsNonStock = (string)($postedMaterialIds[$index] ?? '') === 'manual';
                        $rowQuantity = (string)($postedQuantities[$index] ?? '1');
                        if (in_array(strtolower($rowUnit), $wholeCountUnits, true) && is_numeric($rowQuantity)) {
                            $rowQuantity = (string)(int)round((float)$rowQuantity);
                        }
                        ?>
                        <div class="quotation-create-item shared-material-cost-row<?php echo $rowType === 'material' ? ' is-material-item' : ''; ?>" data-quotation-item data-material-suggestion-scope>
                            <label class="quotation-create-item__type" hidden><span>Type</span><select name="item_type[]" required><option value="material" selected>Materials</option></select></label>
                            <label class="quotation-create-item__material-reference shared-material-cost-row__reference" data-quotation-material-reference<?php echo $rowType !== 'material' ? ' hidden' : ''; ?>><span>Material Reference</span><span class="material-combobox" data-material-combobox><input type="text" data-material-combobox-input placeholder="Select Material" autocomplete="off" aria-label="Select material reference"><button type="button" data-material-combobox-toggle aria-label="Show material options"></button><span class="material-combobox__list" data-material-combobox-list></span></span><select class="material-picker-source" name="material_id[]" data-material-suggestion-source required tabindex="-1" aria-hidden="true">
                                    <option value="" disabled hidden<?php echo $rowMaterialId <= 0 && (string)($postedMaterialIds[$index] ?? '') !== 'manual' ? ' selected' : ''; ?>>Select material</option><?php foreach ($materialOptions as $material): ?><option value="<?php echo (int)$material['id']; ?>" data-material-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>" data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-material-suggestion-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>" data-material-suggestion-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-material-available="<?php echo htmlspecialchars((string)material_stock_available_quantity($material), ENT_QUOTES, 'UTF-8'); ?>" data-material-reorder="<?php echo htmlspecialchars((string)($material['reorder_level'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" <?php echo $rowMaterialId === (int)$material['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?><option value="manual" <?php echo (string)($postedMaterialIds[$index] ?? '') === 'manual' ? ' selected' : ''; ?>><?php echo htmlspecialchars(material_stock_non_stock_label(), ENT_QUOTES, 'UTF-8'); ?></option>
                                </select><span class="quotation-create-item__material-feedback" data-quotation-material-feedback aria-live="polite" hidden></span><span class="quotation-create-item__material-error" data-quotation-material-error aria-live="polite"></span></label>
                            <div class="quotation-create-item__name shared-material-cost-row__name"><label><span>Material Name</span><div class="shared-material-suggestion-field" data-material-suggestion-field><input type="text" name="item_name[]" data-material-suggestion-input maxlength="180" value="<?php echo htmlspecialchars((string)$postedName, ENT_QUOTES, 'UTF-8'); ?>" required<?php echo $rowNameLocked ? ' class="is-linked-material-name" readonly aria-readonly="true"' : ''; ?>><span class="shared-material-suggestions" data-material-suggestion-list hidden></span></div></label><input type="hidden" name="non_stock_choice[]" value="<?php echo htmlspecialchars((string)($postedNonStockChoices[$index] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" data-non-stock-choice><span class="shared-material-decision" data-manual-material-decision hidden><span class="shared-material-decision__actions"><button type="button" data-use-existing-material>Use from stock</button><button type="button" data-keep-non-stock>Keep as Non-stock</button></span></span><label class="quotation-create-item__notes shared-material-cost-row__notes" data-quotation-notes-wrap<?php echo !$rowIsNonStock ? ' hidden' : ''; ?>><span data-quotation-notes-label>Notes (Optional)</span><input type="text" name="item_notes[]" data-quotation-item-notes maxlength="200" value="<?php echo htmlspecialchars((string)($postedNotes[$index] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" placeholder="Add a note if needed"></label></div>
                            <label class="quotation-create-item__quantity shared-material-cost-row__quantity"><span>Qty</span><input type="number" name="quantity[]" min="0.01" step="<?php echo in_array(strtolower($rowUnit), $wholeCountUnits, true) ? '1' : '0.01'; ?>" value="<?php echo htmlspecialchars($rowQuantity, ENT_QUOTES, 'UTF-8'); ?>" required><span class="quotation-create-item__quantity-error" data-quotation-quantity-error aria-live="polite"></span></label>
                            <label class="quotation-create-item__unit shared-material-cost-row__unit"><span>Unit</span><select name="unit[]" required data-quotation-unit class="<?php echo $rowUnitLocked ? 'is-locked' : ''; ?>" <?php echo $rowUnitLocked ? ' aria-readonly="true" tabindex="-1"' : ''; ?>><?php inquiry_quote_render_unit_options($unitOptionsByType, $materialUnitsById, $rowType, $rowMaterialId, $rowUnit); ?></select><span class="quotation-create-item__unit-error" data-quotation-unit-error aria-live="polite"></span></label>
                            <label class="quotation-create-item__cost shared-material-cost-row__cost"><span>Actual Unit Cost (PHP)</span><input type="number" name="unit_cost[]" min="<?php echo $rowType === 'material' ? '0.01' : '0'; ?>" step="0.01" placeholder="0.00" value="<?php echo htmlspecialchars(inquiry_quote_editable_unit_cost($postedUnitCosts[$index] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" required><span class="quotation-create-item__cost-error" data-quotation-cost-error aria-live="polite"></span></label>
                            <button type="button" class="quotation-create-remove shared-material-cost-row__remove" data-quotation-remove-item aria-label="Remove quotation item"><span class="quotation-create-remove__icon" aria-hidden="true">🗑</span><span>Remove</span></button>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="quotation-create-add-item-row">
                    <button type="button" class="btn-secondary quotation-create-add-item" data-quotation-add-item>+ Add Material</button>
                </div>

                <template data-quotation-item-template>
                    <div class="quotation-create-item shared-material-cost-row is-material-item" data-quotation-item data-material-suggestion-scope>
                        <label class="quotation-create-item__type" hidden><span>Type</span><select name="item_type[]" required><option value="material" selected>Materials</option></select></label>
                        <label class="quotation-create-item__material-reference shared-material-cost-row__reference" data-quotation-material-reference><span>Material Reference</span><span class="material-combobox" data-material-combobox><input type="text" data-material-combobox-input placeholder="Select Material" autocomplete="off" aria-label="Select material reference"><button type="button" data-material-combobox-toggle aria-label="Show material options"></button><span class="material-combobox__list" data-material-combobox-list></span></span><select class="material-picker-source" name="material_id[]" data-material-suggestion-source required tabindex="-1" aria-hidden="true">
                                <option value="" selected disabled hidden>Select material</option><?php foreach ($materialOptions as $material): ?><option value="<?php echo (int)$material['id']; ?>" data-material-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>" data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-material-suggestion-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>" data-material-suggestion-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-material-available="<?php echo htmlspecialchars((string)material_stock_available_quantity($material), ENT_QUOTES, 'UTF-8'); ?>" data-material-reorder="<?php echo htmlspecialchars((string)($material['reorder_level'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?><option value="manual"><?php echo htmlspecialchars(material_stock_non_stock_label(), ENT_QUOTES, 'UTF-8'); ?></option>
                            </select><span class="quotation-create-item__material-feedback" data-quotation-material-feedback aria-live="polite" hidden></span><span class="quotation-create-item__material-error" data-quotation-material-error aria-live="polite"></span></label>
                        <div class="quotation-create-item__name shared-material-cost-row__name"><label><span>Material Name</span><div class="shared-material-suggestion-field" data-material-suggestion-field><input type="text" name="item_name[]" data-material-suggestion-input maxlength="180" required><span class="shared-material-suggestions" data-material-suggestion-list hidden></span></div></label><input type="hidden" name="non_stock_choice[]" value="" data-non-stock-choice><span class="shared-material-decision" data-manual-material-decision hidden><span class="shared-material-decision__actions"><button type="button" data-use-existing-material>Use from stock</button><button type="button" data-keep-non-stock>Keep as Non-stock</button></span></span><label class="quotation-create-item__notes shared-material-cost-row__notes" data-quotation-notes-wrap hidden><span data-quotation-notes-label>Notes (Optional)</span><input type="text" name="item_notes[]" data-quotation-item-notes maxlength="200" placeholder="Add a note if needed"></label></div>
                        <label class="quotation-create-item__quantity shared-material-cost-row__quantity"><span>Qty</span><input type="number" name="quantity[]" min="0.01" step="0.01" required><span class="quotation-create-item__quantity-error" data-quotation-quantity-error aria-live="polite"></span></label>
                        <label class="quotation-create-item__unit shared-material-cost-row__unit"><span>Unit</span><select name="unit[]" required data-quotation-unit>
                                <option value="" selected disabled>Select unit</option>
                                <option value="pcs">pcs</option>
                                <option value="meter">meter</option>
                                <option value="roll">roll</option>
                                <option value="box">box</option>
                                <option value="pack">pack</option>
                                <option value="set">set</option>
                                <option value="kg">kg</option>
                                <option value="liter">liter</option>
                            </select><span class="quotation-create-item__unit-error" data-quotation-unit-error aria-live="polite"></span></label>
                        <label class="quotation-create-item__cost shared-material-cost-row__cost"><span>Actual Unit Cost (PHP)</span><input type="number" name="unit_cost[]" min="0.01" step="0.01" placeholder="0.00" required><span class="quotation-create-item__cost-error" data-quotation-cost-error aria-live="polite"></span></label>
                        <button type="button" class="quotation-create-remove shared-material-cost-row__remove" data-quotation-remove-item aria-label="Remove quotation item"><span class="quotation-create-remove__icon" aria-hidden="true">🗑</span><span>Remove</span></button>
                    </div>
                </template>

                <section class="quotation-create-direct-costs" aria-labelledby="quotationDirectCostsTitle">
                    <div class="quotation-create-direct-costs__heading">
                        <strong id="quotationDirectCostsTitle">Other Cost Categories</strong>
                    </div>
                    <div class="quotation-create-direct-costs__grid">
                        <?php foreach ($directCostTypes as $directType => $directLabel): ?>
                            <label class="quotation-create-direct-cost">
                                <span><?php echo htmlspecialchars($directLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                                <span class="quotation-create-direct-cost__input">
                                    <b aria-hidden="true">PHP</b>
                                    <input type="number" name="unit_cost[]" min="0" step="0.01" placeholder="0.00" value="<?php echo (float)($directCostValues[$directType] ?? 0) > 0 ? htmlspecialchars(number_format((float)$directCostValues[$directType], 2, '.', ''), ENT_QUOTES, 'UTF-8') : ''; ?>" data-quotation-direct-cost>
                                </span>
                                <input type="hidden" name="item_type[]" value="<?php echo htmlspecialchars($directType, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="material_id[]" value="">
                                <input type="hidden" name="item_name[]" value="<?php echo htmlspecialchars($directLabel, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="quantity[]" value="1">
                                <input type="hidden" name="unit[]" value="lot">
                                <input type="hidden" name="item_notes[]" value="">
                            </label>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="quotation-create-summary" aria-label="Quotation summary">
                    <div class="quotation-create-summary__group">
                        <h3>Cost Summary</h3>
                        <div class="quotation-create-summary__row"><span>Subtotal</span><strong>PHP <span data-quotation-subtotal>0.00</span></strong></div>
                        <label class="quotation-create-summary__markup"><span>Markup (%) <small>Optional for draft</small></span><input type="number" name="profit_margin_percent" min="0" max="100" step="0.01" value="<?php echo htmlspecialchars($marginPercentRaw, ENT_QUOTES, 'UTF-8'); ?>"><span class="quotation-create-summary__error" data-quotation-markup-error aria-live="polite"><?php echo htmlspecialchars($markupError, ENT_QUOTES, 'UTF-8'); ?></span></label>
                        <div class="quotation-create-summary__row"><span>Markup Amount</span><strong>PHP <span data-quotation-profit>0.00</span></strong></div>
                        <div class="quotation-create-summary__row quotation-create-grand-total"><span>Quotation Total</span><strong>PHP <span data-quotation-total>0.00</span></strong></div>
                    </div>
                    <div class="quotation-create-summary__group quotation-create-summary__group--payment">
                        <h3>Payment Summary</h3>
                        <div class="quotation-create-summary__terms"><span>Payment Terms</span><strong>50% Down Payment</strong></div>
                        <div class="quotation-create-summary__row"><span>Down Payment</span><strong>PHP <span data-quotation-down-payment>0.00</span></strong></div>
                        <div class="quotation-create-summary__row"><span>Remaining Balance</span><strong>PHP <span data-quotation-balance>0.00</span></strong></div>
                    </div>
                </section>

                <div class="quotation-create-actions">
                    <div class="quotation-create-actions__primary">
                        <button type="submit" class="btn-secondary" data-quotation-save-draft<?php echo $isEditMode ? ' disabled' : ''; ?>>Save Draft</button>
                        <button type="submit" class="btn-primary" data-confirm-quotation-send formnovalidate>Send to Client</button>
                    </div>
                </div>
            </form>
        </section>
    </div>
</main>

<?php include __DIR__ . '/../../../layout/footer.php'; ?>
