<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/material_stock.php';
require_once __DIR__ . '/../../../../config/material_delivery_verification.php';

require_role('admin');

$csrfToken = auth_csrf_token('admin_material_stock_in');
$requestToken = material_stock_issue_once_token('admin_material_stock_in');
$flashKey = 'admin_material_stock_in_flash';
$postText = static fn(mixed $value): string => is_string($value) || is_numeric($value) ? trim((string)$value) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $postText($_POST['action'] ?? 'create_delivery');
    $postedMaterialIds = is_array($_POST['material_ids'] ?? null) ? $_POST['material_ids'] : [];
    $postedQuantities = is_array($_POST['expected_quantities'] ?? null) ? $_POST['expected_quantities'] : [];
    $materialRows = [];
    foreach ($postedMaterialIds as $index => $postedMaterialId) {
        $materialRows[] = [
            'material_id' => filter_var($postText($postedMaterialId), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0,
            'expected_quantity' => $postText($postedQuantities[$index] ?? ''),
        ];
    }
    $supplierName = $postText($_POST['supplier_name'] ?? '');
    $receiptNo = $postText($_POST['receipt_no'] ?? '');
    $deliveryDate = $postText($_POST['delivery_date'] ?? '');
    $remarks = $postText($_POST['remarks'] ?? '');

    try {
        if (!auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'admin_material_stock_in')) {
            throw new RuntimeException('Security check failed. Please try again.');
        }
        if ($action === 'update_pending_delivery') {
            $postedEditMaterialIds = is_array($_POST['edit_material_ids'] ?? null) ? $_POST['edit_material_ids'] : [];
            $postedEditQuantities = is_array($_POST['edit_quantities'] ?? null) ? $_POST['edit_quantities'] : [];
            $editMaterialRows = [];
            foreach ($postedEditMaterialIds as $index => $postedEditMaterialId) {
                $editMaterialRows[] = [
                    'material_id' => filter_var($postText($postedEditMaterialId), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0,
                    'expected_quantity' => $postText($postedEditQuantities[$index] ?? ''),
                ];
            }
            material_delivery_verification_update_pending(
                $conn,
                $postText($_POST['original_receipt_no'] ?? ''),
                $receiptNo,
                $supplierName,
                $deliveryDate,
                $remarks,
                $editMaterialRows,
                (int)$_SESSION['user_id']
            );
            $_SESSION[$flashKey] = ['type' => 'success', 'message' => 'Pending receipt was updated.'];
        } elseif ($action === 'cancel_pending_delivery') {
            material_delivery_verification_cancel_pending($conn, $postText($_POST['original_receipt_no'] ?? ''), (int)$_SESSION['user_id']);
            $_SESSION[$flashKey] = ['type' => 'success', 'message' => 'Receipt entry was voided.'];
        } else {
            if (!material_stock_consume_once_token('admin_material_stock_in', $_POST['request_token'] ?? null)) {
                throw new RuntimeException('This delivery receipt was already sent. Please try again.');
            }
            material_delivery_verification_create_batch(
                $conn,
                $materialRows,
                $supplierName,
                $receiptNo,
                $remarks,
                (int)$_SESSION['user_id'],
                $deliveryDate
            );
            $_SESSION[$flashKey] = [
                'type' => 'success',
                'message' => 'Delivery receipt sent to the Inventory Clerk for verification. Stock is not updated yet.',
            ];
        }
    } catch (Throwable $exception) {
        $_SESSION[$flashKey] = [
            'type' => 'error',
            'message' => $exception->getMessage(),
        ];
        if ($action === 'create_delivery') {
            $_SESSION[$flashKey]['values'] = ['materials' => $materialRows, 'supplier_name' => $supplierName, 'receipt_no' => $receiptNo, 'delivery_date' => $deliveryDate, 'remarks' => $remarks];
        }
    }

    header('Location: /codesamplecaps/ADMIN/sidebar/inventory/php/material_stock_in.php');
    exit;
}

$flash = $_SESSION[$flashKey] ?? null;
unset($_SESSION[$flashKey]);
$values = is_array($flash['values'] ?? null) ? $flash['values'] : ['materials' => [['material_id' => 0, 'expected_quantity' => '']], 'supplier_name' => '', 'receipt_no' => '', 'delivery_date' => date('Y-m-d'), 'remarks' => ''];
$materialRows = is_array($values['materials'] ?? null) && $values['materials'] !== []
    ? $values['materials']
    : [['material_id' => 0, 'expected_quantity' => '']];
$materials = material_stock_fetch_active_materials($conn);
$deliveryReady = material_delivery_verification_is_ready($conn) && material_delivery_verification_has_delivery_date($conn);
$deliveries = material_delivery_verification_fetch($conn, 'for_verification');
$deliverySummaries = material_delivery_verification_summarize($deliveries);
$pendingMaterialIds = array_fill_keys(material_delivery_verification_pending_material_ids($conn), true);
$supplierNames = material_delivery_verification_supplier_names($conn);

$adminPageTitle = 'Log Delivery Receipt - Admin';
$adminBodyClass = 'admin-light-page';
$adminCssFiles = [
    '/codesamplecaps/SHARED/form-validation/css/form-validation.css?v=20261202-3',
    '/codesamplecaps/SHARED/form-suggestions/css/text-suggestions.css?v=20261202-1',
    '/codesamplecaps/ADMIN/common/css/admin-common.css?v=20261202-1',
    '/codesamplecaps/SHARED/material-suggestions/css/material-suggestions.css?v=20261202-1',
    '/codesamplecaps/ADMIN/sidebar/inventory/css/inventory.css?v=20261203-6',
    '/codesamplecaps/SHARED/modal/css/modal-scroll-lock.css?v=20261120-1',
];
$adminJsFiles = [
    '/codesamplecaps/ADMIN/common/js/admin-common.js',
    '/codesamplecaps/SHARED/modal/js/modal-scroll-lock.js?v=20261120-1',
    '/codesamplecaps/SHARED/modal/js/modal-controller.js?v=20261120-1',
    '/codesamplecaps/SHARED/form-validation/js/form-validation.js?v=20261202-1',
    '/codesamplecaps/SHARED/form-validation/js/first-invalid-focus.js?v=20261202-1',
    '/codesamplecaps/SHARED/form-validation/js/validation-timing.js?v=20261202-1',
    '/codesamplecaps/SHARED/form-suggestions/js/text-suggestions.js?v=20261203-1',
    '/codesamplecaps/SHARED/material-suggestions/js/material-suggestions.js?v=20261202-1',
    '/codesamplecaps/SHARED/material-delivery/js/delivery-receipt-validation.js?v=20261203-1',
    '/codesamplecaps/SHARED/material-delivery/js/material-delivery-rows.js?v=20261203-2',
    '/codesamplecaps/ADMIN/sidebar/inventory/js/material_stock_in.js?v=20261203-2',
];
include __DIR__ . '/../../../layout/header.php';
include __DIR__ . '/../../../admin_sidebar.php';
?>
<main class="main-content admin-dashboard-content inventory-main-content inventory-light-main inventory-secondary-main shared-page-surface">
    <div class="shared-page-container page-stack inventory-page-stack material-stock-in-page">
        <?php if (is_array($flash)): ?>
            <?php $flashType = ($flash['type'] ?? '') === 'success' ? 'success' : 'error'; ?>
            <div class="shared-toast shared-toast--<?php echo $flashType; ?>" data-shared-toast role="<?php echo $flashType === 'error' ? 'alert' : 'status'; ?>">
                <span><?php echo htmlspecialchars((string)($flash['message'] ?? 'Unable to save delivery receipt.')); ?></span>
                <button type="button" class="shared-toast__close" data-shared-toast-close aria-label="Close notification">&times;</button>
                <span class="shared-toast__progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <section class="form-panel admin-material-stock-in-panel">
            <div class="inventory-centered-header material-stock-in-heading">
                <a class="admin-sticky-back-button inventory-centered-header__back" href="/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php">&larr; Back to Inventory</a>
                <h1 class="section-title-inline inventory-centered-header__title">Log Delivery Receipt</h1>
                <div class="inventory-centered-header__action">
                    <a class="btn-secondary material-stock-in-history" href="/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?view=history&amp;return=delivery">Stock History</a>
                </div>
            </div>

            <?php if (!$deliveryReady): ?>
                <div class="alert alert-error">Delivery verification setup is not ready. Run the new database migration first.</div>
            <?php endif; ?>

            <form method="POST" data-stock-in-form data-delivery-ready="<?php echo $deliveryReady ? 'true' : 'false'; ?>" data-draft-scope="<?php echo (int)($_SESSION['user_id'] ?? 0); ?>" novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                <input type="hidden" name="request_token" value="<?php echo htmlspecialchars($requestToken); ?>">
                <div class="material-delivery-meta-grid">
                    <div class="input-group">
                        <label for="receipt_no">DR No. <span class="required-indicator" aria-hidden="true">*</span></label>
                        <input id="receipt_no" name="receipt_no" minlength="3" maxlength="120" required aria-describedby="receiptNoError" placeholder="Example: DR-1001" title="Use at least 3 characters. Dash and slash are allowed." value="<?php echo htmlspecialchars((string)$values['receipt_no']); ?>">
                        <small id="receiptNoError" class="shared-field-error shared-field-error--reserved" data-stock-in-error="receipt_no" aria-live="polite" hidden></small>
                    </div>
                    <div class="input-group">
                        <label for="supplier_name">Supplier <span class="required-indicator" aria-hidden="true">*</span></label>
                        <span class="shared-text-suggestion" data-text-suggestion>
                            <input id="supplier_name" name="supplier_name" minlength="2" maxlength="180" required aria-describedby="supplierNameError" placeholder="Search or enter supplier" title="Use at least 2 characters." value="<?php echo htmlspecialchars((string)$values['supplier_name']); ?>" autocomplete="off" data-text-suggestion-input>
                            <button type="button" class="shared-text-suggestion__toggle" data-text-suggestion-toggle aria-label="Search suppliers" title="Search suppliers"></button>
                            <span class="shared-text-suggestion__list" data-text-suggestion-list hidden></span>
                            <select data-text-suggestion-source hidden aria-hidden="true" tabindex="-1">
                                <option value=""></option>
                                <?php foreach ($supplierNames as $supplierName): ?>
                                    <option value="<?php echo htmlspecialchars((string)$supplierName, ENT_QUOTES, 'UTF-8'); ?>"></option>
                                <?php endforeach; ?>
                            </select>
                        </span>
                        <small id="supplierNameError" class="shared-field-error shared-field-error--reserved" data-stock-in-error="supplier_name" aria-live="polite" hidden></small>
                    </div>
                    <div class="input-group">
                        <label for="delivery_date">Delivery Date <span class="required-indicator" aria-hidden="true">*</span></label>
                        <input id="delivery_date" name="delivery_date" type="date" min="<?php echo (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" required aria-describedby="deliveryDateError" value="<?php echo htmlspecialchars((string)($values['delivery_date'] ?? date('Y-m-d'))); ?>">
                        <small id="deliveryDateError" class="shared-field-error shared-field-error--reserved" data-stock-in-error="delivery_date" aria-live="polite" hidden></small>
                    </div>
                    <div class="input-group">
                        <label for="remarks">Notes (Optional)</label>
                        <input id="remarks" name="remarks" maxlength="500" aria-describedby="deliveryNotesError" placeholder="Optional delivery note" value="<?php echo htmlspecialchars((string)$values['remarks']); ?>">
                        <small id="deliveryNotesError" class="shared-field-error shared-field-error--reserved" data-stock-in-error="remarks" aria-live="polite" hidden></small>
                    </div>
                </div>

                <div class="material-delivery-rows" data-stock-in-rows>
                    <?php foreach ($materialRows as $rowIndex => $row): ?>
                    <div class="material-delivery-row" data-stock-in-row data-material-suggestion-scope data-invalid-focus-scope>
                        <div class="input-group">
                            <label for="material_search_<?php echo $rowIndex; ?>">Material <span class="required-indicator" aria-hidden="true">*</span></label>
                            <span class="material-combobox" data-material-combobox>
                                <input id="material_search_<?php echo $rowIndex; ?>" type="text" data-material-combobox-input placeholder="Search or select material" autocomplete="off" aria-label="Search or select material">
                                <button type="button" data-material-combobox-toggle aria-label="Search materials"></button>
                                <span class="material-combobox__list" data-material-combobox-list></span>
                            </span>
                            <select class="material-picker-source" name="material_ids[]" data-stock-in-material data-material-suggestion-source data-invalid-focus-target="[data-material-combobox-input]" required tabindex="-1" aria-hidden="true">
                                <option value="" disabled<?php echo (int)($row['material_id'] ?? 0) === 0 ? ' selected' : ''; ?>>Select material</option>
                            <?php foreach ($materials as $material): ?>
                                <?php $isPendingMaterial = isset($pendingMaterialIds[(int)$material['id']]); ?>
                                <option value="<?php echo (int)$material['id']; ?>" data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-whole-number="<?php echo material_stock_unit_requires_whole_number((string)$material['unit']) ? 'true' : 'false'; ?>" data-current-stock="<?php echo htmlspecialchars((string)($material['physical_quantity'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" data-maximum-stock="<?php echo htmlspecialchars((string)($material['maximum_stock_level'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isPendingMaterial ? ' disabled data-pending-verification="true"' : ''; ?><?php echo (int)($row['material_id'] ?? 0) === (int)$material['id'] ? ' selected' : ''; ?>>
                                    <?php echo htmlspecialchars((string)$material['material_code'] . ' | ' . (string)$material['material_name'] . ' | ' . (string)$material['unit'] . ($isPendingMaterial ? ' - Pending Clerk Verification' : '')); ?>
                                </option>
                            <?php endforeach; ?>
                            </select>
                            <small class="shared-field-error shared-field-error--reserved" data-stock-in-material-error aria-live="polite" hidden></small>
                        </div>
                        <div class="input-group">
                            <label for="quantity_<?php echo $rowIndex; ?>">Expected Qty <span class="required-indicator" aria-hidden="true">*</span></label>
                            <div class="material-quantity-control">
                                <input id="quantity_<?php echo $rowIndex; ?>" name="expected_quantities[]" type="number" min="0.01" max="<?php echo htmlspecialchars(material_stock_decimal_max()); ?>" step="0.01" inputmode="decimal" data-stock-in-quantity required value="<?php echo htmlspecialchars((string)($row['expected_quantity'] ?? '')); ?>">
                                <span data-stock-in-unit>Unit</span>
                            </div>
                            <small class="material-stock-limit-warning shared-field-feedback--reserved" data-stock-limit-warning aria-live="polite"></small>
                        </div>
                        <button type="button" class="material-row-remove" data-stock-in-row-remove aria-label="Remove material"<?php echo count($materialRows) === 1 ? ' disabled hidden' : ''; ?>>&times;</button>
                    </div>
                    <?php endforeach; ?>
                </div>

                <template data-stock-in-row-template>
                    <div class="material-delivery-row" data-stock-in-row data-material-suggestion-scope data-invalid-focus-scope>
                        <div class="input-group">
                            <label>Material <span class="required-indicator" aria-hidden="true">*</span></label>
                            <span class="material-combobox" data-material-combobox>
                                <input type="text" data-material-combobox-input placeholder="Search or select material" autocomplete="off" aria-label="Search or select material">
                                <button type="button" data-material-combobox-toggle aria-label="Search materials"></button>
                                <span class="material-combobox__list" data-material-combobox-list></span>
                            </span>
                            <select class="material-picker-source" name="material_ids[]" data-stock-in-material data-material-suggestion-source data-invalid-focus-target="[data-material-combobox-input]" required tabindex="-1" aria-hidden="true">
                                <option value="" disabled selected>Select material</option>
                                <?php foreach ($materials as $material): ?>
                                <?php $isPendingMaterial = isset($pendingMaterialIds[(int)$material['id']]); ?>
                                <option value="<?php echo (int)$material['id']; ?>" data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-whole-number="<?php echo material_stock_unit_requires_whole_number((string)$material['unit']) ? 'true' : 'false'; ?>" data-current-stock="<?php echo htmlspecialchars((string)($material['physical_quantity'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" data-maximum-stock="<?php echo htmlspecialchars((string)($material['maximum_stock_level'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isPendingMaterial ? ' disabled data-pending-verification="true"' : ''; ?>><?php echo htmlspecialchars((string)$material['material_code'] . ' | ' . (string)$material['material_name'] . ' | ' . (string)$material['unit'] . ($isPendingMaterial ? ' - Pending Clerk Verification' : '')); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="shared-field-error shared-field-error--reserved" data-stock-in-material-error aria-live="polite" hidden></small>
                        </div>
                        <div class="input-group">
                            <label>Expected Qty <span class="required-indicator" aria-hidden="true">*</span></label>
                            <div class="material-quantity-control">
                                <input name="expected_quantities[]" type="number" min="0.01" max="<?php echo htmlspecialchars(material_stock_decimal_max()); ?>" step="0.01" inputmode="decimal" data-stock-in-quantity required>
                                <span data-stock-in-unit>Unit</span>
                            </div>
                            <small class="material-stock-limit-warning shared-field-feedback--reserved" data-stock-limit-warning aria-live="polite"></small>
                        </div>
                        <button type="button" class="material-row-remove" data-stock-in-row-remove aria-label="Remove material">&times;</button>
                    </div>
                </template>

                <div class="material-delivery-action-bar">
                    <div class="material-delivery-action-bar__start">
                        <button type="button" class="btn-secondary" data-stock-in-add>+ Add Material</button>
                        <small class="material-delivery-draft-status" data-stock-in-draft-status role="status" aria-live="polite" hidden></small>
                    </div>
                    <div class="material-delivery-action-bar__submit">
                        <button type="button" class="btn-secondary" data-stock-in-clear disabled>Clear Form</button>
                        <button type="submit" class="btn-primary" data-stock-in-submit<?php echo $deliveryReady ? '' : ' disabled'; ?>>Send for Verification</button>
                    </div>
                </div>
            </form>
        </section>

        <div class="material-remove-modal" data-stock-in-confirm-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="stockInConfirmTitle" aria-describedby="stockInConfirmMessage">
                <h2 id="stockInConfirmTitle">Send delivery for verification?</h2>
                <p id="stockInConfirmMessage">The Clerk will count the actual quantity. Stock will not change until the Clerk verifies it.</p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-stock-in-confirm-close>Cancel</button>
                    <button type="button" class="btn-primary" data-stock-in-confirm-submit>Send for Verification</button>
                </div>
            </section>
        </div>

        <div class="material-remove-modal" data-stock-in-clear-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="stockInClearTitle" aria-describedby="stockInClearMessage">
                <h2 id="stockInClearTitle">Clear this form?</h2>
                <p id="stockInClearMessage">All entered delivery details will be removed.</p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-stock-in-clear-close>Keep Editing</button>
                    <button type="button" class="btn-danger" data-stock-in-clear-confirm>Clear Form</button>
                </div>
            </section>
        </div>

        <div class="material-remove-modal" data-delivery-details-modal hidden>
            <section class="material-delivery-details-modal__panel" role="dialog" aria-modal="true" aria-labelledby="deliveryDetailsTitle">
                <header class="material-delivery-details-modal__header">
                    <h2 id="deliveryDetailsTitle" data-delivery-details-title>Receipt Details</h2>
                    <button type="button" class="material-delivery-details-modal__close" data-delivery-details-close aria-label="Close delivery details">&times;</button>
                </header>
                <div class="material-delivery-details-modal__content" data-delivery-details-content></div>
            </section>
        </div>

        <section class="form-panel admin-material-delivery-list">
            <div class="inventory-report-heading">
                <div>
                    <h2 class="section-title-inline">Pending Stock Verification</h2>
                </div>
            </div>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>DR Number</th><th>Material</th><th>Supplier</th><th>Date Received</th><th>Items</th><th>Status</th><th>Details</th></tr></thead>
                    <tbody>
                    <?php if ($deliverySummaries === []): ?>
                        <tr><td colspan="7" class="table-empty-cell">No pending stock verification.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($deliverySummaries as $deliveryIndex => $delivery): ?>
                        <?php $status = (string)$delivery['status']; ?>
                        <?php $detailTemplateId = 'deliveryDetails' . (int)$deliveryIndex; ?>
                        <?php $firstMaterial = (string)($delivery['items'][0]['material_name'] ?? 'Unknown material'); ?>
                        <?php $moreMaterialCount = max(0, count($delivery['items']) - 1); ?>
                        <tr class="material-delivery-summary-row">
                            <td data-label="DR Number"><strong><?php echo htmlspecialchars((string)$delivery['delivery_receipt_no']); ?></strong></td>
                            <td data-label="Material" class="material-delivery-name-cell">
                                <strong><?php echo htmlspecialchars($firstMaterial); ?></strong>
                                <?php if ($moreMaterialCount > 0): ?><small>+<?php echo $moreMaterialCount; ?> more</small><?php endif; ?>
                            </td>
                            <td data-label="Supplier"><?php echo htmlspecialchars((string)$delivery['supplier_name']); ?></td>
                            <td data-label="Date Received"><?php echo htmlspecialchars(date('M j, Y', strtotime((string)$delivery['delivery_date']))); ?></td>
                            <td data-label="Items" class="material-delivery-centered-cell"><?php echo count($delivery['items']); ?></td>
                            <td data-label="Status" class="material-delivery-centered-cell"><span class="material-delivery-status material-delivery-status--<?php echo htmlspecialchars($status); ?>"><?php echo match ($status) { 'verified' => 'Verified', 'discrepancy' => 'Discrepancy', default => 'Pending Verification' }; ?></span></td>
                            <td data-label="Details" class="material-delivery-centered-cell">
                                <button type="button" class="material-delivery-details-toggle" data-delivery-details-toggle data-delivery-details-template="<?php echo $detailTemplateId; ?>">View Details</button>
                                <template id="<?php echo $detailTemplateId; ?>">
                                    <div data-delivery-details-view>
                                    <div class="material-delivery-details-meta">
                                        <p><span>DR Number</span><strong><?php echo htmlspecialchars((string)$delivery['delivery_receipt_no']); ?></strong></p>
                                        <p><span>Supplier</span><strong><?php echo htmlspecialchars((string)$delivery['supplier_name']); ?></strong></p>
                                        <p><span>Delivery Date</span><strong><?php echo htmlspecialchars(date('M j, Y', strtotime((string)$delivery['delivery_date']))); ?></strong></p>
                                        <p><span>Status</span><strong class="material-delivery-inline-status material-delivery-inline-status--<?php echo htmlspecialchars($status); ?>"><?php echo match ($status) { 'verified' => 'Verified', 'discrepancy' => 'Discrepancy', default => 'Pending Verification' }; ?></strong></p>
                                    </div>
                                    <div class="material-delivery-details-notes">
                                        <span>Notes</span>
                                        <p><?php echo htmlspecialchars(trim((string)$delivery['admin_notes']) !== '' ? (string)$delivery['admin_notes'] : 'No notes provided.'); ?></p>
                                    </div>
                                    <h3>Received Materials</h3>
                                    <ul class="material-delivery-details-list">
                                        <?php foreach ($delivery['items'] as $item): ?>
                                            <?php
                                            $expected = (float)$item['expected_quantity'];
                                            $counted = $item['verified_quantity'] !== null ? (float)$item['verified_quantity'] : null;
                                            $difference = $counted !== null ? $counted - $expected : null;
                                            ?>
                                            <li>
                                                <strong><?php echo htmlspecialchars((string)$item['material_name']); ?></strong>
                                                <small class="material-delivery-expected">Expected: <?php echo htmlspecialchars(material_delivery_verification_format_quantity($expected) . ' ' . (string)$item['unit']); ?></small>
                                                <?php if ($counted !== null): ?>
                                                    <small>Counted: <?php echo htmlspecialchars(material_delivery_verification_format_quantity($counted) . ' ' . (string)$item['unit']); ?></small>
                                                    <small>Difference: <?php echo htmlspecialchars(($difference > 0 ? '+' : '') . material_delivery_verification_format_quantity($difference) . ' ' . (string)$item['unit']); ?></small>
                                                <?php else: ?>
                                                    <small class="material-delivery-waiting">Waiting for Clerk count</small>
                                                <?php endif; ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                    <?php if ($status === 'for_verification'): ?>
                                        <div class="material-delivery-details-actions">
                                            <button type="button" class="btn-secondary" data-delivery-edit-toggle>Edit Receipt</button>
                                            <button type="button" class="material-delivery-void-button" data-delivery-cancel-open <?php echo material_delivery_verification_has_cancellation($conn) ? '' : 'disabled title="Run the latest cancellation migration first."'; ?>>Void Receipt</button>
                                        </div>
                                    <?php endif; ?>
                                    </div>
                                    <?php if ($status === 'for_verification'): ?>
                                        <form method="post" class="material-delivery-edit-form" data-delivery-edit-form hidden>
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                            <input type="hidden" name="action" value="update_pending_delivery">
                                            <input type="hidden" name="original_receipt_no" value="<?php echo htmlspecialchars((string)$delivery['delivery_receipt_no']); ?>">
                                            <div class="material-delivery-edit-grid">
                                                <label><span class="material-delivery-field-label">DR Number <span class="required-indicator" aria-hidden="true">*</span></span><input name="receipt_no" value="<?php echo htmlspecialchars((string)$delivery['delivery_receipt_no']); ?>" required maxlength="120"><small class="shared-field-error shared-field-error--reserved" data-delivery-receipt-error="receipt_no" hidden></small></label>
                                                <label><span class="material-delivery-field-label">Supplier <span class="required-indicator" aria-hidden="true">*</span></span>
                                                    <span class="shared-text-suggestion" data-text-suggestion>
                                                        <input name="supplier_name" value="<?php echo htmlspecialchars((string)$delivery['supplier_name']); ?>" required minlength="2" maxlength="180" autocomplete="off" placeholder="Search or enter supplier" data-text-suggestion-input>
                                                        <button type="button" class="shared-text-suggestion__toggle" data-text-suggestion-toggle aria-label="Search suppliers" title="Search suppliers"></button>
                                                        <span class="shared-text-suggestion__list" data-text-suggestion-list hidden></span>
                                                        <select data-text-suggestion-source hidden aria-hidden="true" tabindex="-1">
                                                            <option value=""></option>
                                                            <?php foreach ($supplierNames as $supplierName): ?>
                                                                <option value="<?php echo htmlspecialchars((string)$supplierName, ENT_QUOTES, 'UTF-8'); ?>"></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </span>
                                                    <small class="shared-field-error shared-field-error--reserved" data-delivery-receipt-error="supplier_name" hidden></small>
                                                </label>
                                                <label><span class="material-delivery-field-label">Delivery Date <span class="required-indicator" aria-hidden="true">*</span></span><input type="date" name="delivery_date" value="<?php echo htmlspecialchars((string)$delivery['delivery_date']); ?>" required max="<?php echo date('Y-m-d'); ?>"><small class="shared-field-error shared-field-error--reserved" data-delivery-receipt-error="delivery_date" hidden></small></label>
                                                <label class="material-delivery-edit-notes">Notes (Optional)<textarea name="remarks" maxlength="500"><?php echo htmlspecialchars((string)$delivery['admin_notes']); ?></textarea><small class="shared-field-error shared-field-error--reserved" data-delivery-receipt-error="remarks" hidden></small></label>
                                            </div>
                                            <?php $receiptMaterialIds = array_fill_keys(array_map(static fn(array $item): int => (int)$item['material_id'], $delivery['items']), true); ?>
                                            <div class="material-delivery-edit-rows" data-delivery-row-scope data-delivery-edit-rows>
                                                <?php foreach ($delivery['items'] as $item): ?>
                                                    <div class="material-delivery-row" data-stock-in-row data-material-suggestion-scope>
                                                        <div class="input-group">
                                                            <label><span class="material-delivery-field-label">Material <span class="required-indicator" aria-hidden="true">*</span></span></label>
                                                            <span class="material-combobox" data-material-combobox>
                                                                <input type="text" data-material-combobox-input placeholder="Search or select material" autocomplete="off" aria-label="Search or select material">
                                                                <button type="button" data-material-combobox-toggle aria-label="Search materials"></button>
                                                                <span class="material-combobox__list" data-material-combobox-list></span>
                                                            </span>
                                                            <select class="material-picker-source" name="edit_material_ids[]" data-stock-in-material data-material-suggestion-source required tabindex="-1" aria-hidden="true">
                                                                <option value="" disabled>Select material</option>
                                                                <?php foreach ($materials as $material): ?>
                                                                    <?php $isPendingElsewhere = isset($pendingMaterialIds[(int)$material['id']]) && !isset($receiptMaterialIds[(int)$material['id']]); ?>
                                                                    <option value="<?php echo (int)$material['id']; ?>" data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-whole-number="<?php echo material_stock_unit_requires_whole_number((string)$material['unit']) ? 'true' : 'false'; ?>" data-current-stock="<?php echo htmlspecialchars((string)($material['physical_quantity'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" data-maximum-stock="<?php echo htmlspecialchars((string)($material['maximum_stock_level'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isPendingElsewhere ? ' disabled data-pending-verification="true"' : ''; ?><?php echo (int)$item['material_id'] === (int)$material['id'] ? ' selected' : ''; ?>><?php echo htmlspecialchars((string)$material['material_code'] . ' | ' . (string)$material['material_name'] . ' | ' . (string)$material['unit'] . ($isPendingElsewhere ? ' - Pending Clerk Verification' : '')); ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <small class="shared-field-error shared-field-error--reserved" data-stock-in-material-error aria-live="polite" hidden></small>
                                                        </div>
                                                        <div class="input-group">
                                                            <label><span class="material-delivery-field-label">Expected Qty <span class="required-indicator" aria-hidden="true">*</span></span></label>
                                                            <div class="material-quantity-control">
                                                                <input type="number" name="edit_quantities[]" value="<?php echo htmlspecialchars(material_delivery_verification_format_quantity((float)$item['expected_quantity'])); ?>" min="0.01" max="<?php echo htmlspecialchars(material_stock_decimal_max()); ?>" step="0.01" data-stock-in-quantity required>
                                                                <span data-stock-in-unit>Unit</span>
                                                            </div>
                                                            <small class="material-stock-limit-warning shared-field-feedback--reserved" data-stock-limit-warning aria-live="polite"></small>
                                                        </div>
                                                        <button type="button" class="material-row-remove" data-stock-in-row-remove aria-label="Remove material">&times;</button>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                            <template data-delivery-edit-row-template>
                                                <div class="material-delivery-row" data-stock-in-row data-material-suggestion-scope>
                                                    <div class="input-group">
                                                        <label><span class="material-delivery-field-label">Material <span class="required-indicator" aria-hidden="true">*</span></span></label>
                                                        <span class="material-combobox" data-material-combobox>
                                                            <input type="text" data-material-combobox-input placeholder="Search or select material" autocomplete="off" aria-label="Search or select material">
                                                            <button type="button" data-material-combobox-toggle aria-label="Search materials"></button>
                                                            <span class="material-combobox__list" data-material-combobox-list></span>
                                                        </span>
                                                        <select class="material-picker-source" name="edit_material_ids[]" data-stock-in-material data-material-suggestion-source required tabindex="-1" aria-hidden="true">
                                                            <option value="" disabled selected>Select material</option>
                                                            <?php foreach ($materials as $material): ?>
                                                                <?php $isPendingElsewhere = isset($pendingMaterialIds[(int)$material['id']]) && !isset($receiptMaterialIds[(int)$material['id']]); ?>
                                                                <option value="<?php echo (int)$material['id']; ?>" data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>" data-whole-number="<?php echo material_stock_unit_requires_whole_number((string)$material['unit']) ? 'true' : 'false'; ?>" data-current-stock="<?php echo htmlspecialchars((string)($material['physical_quantity'] ?? 0), ENT_QUOTES, 'UTF-8'); ?>" data-maximum-stock="<?php echo htmlspecialchars((string)($material['maximum_stock_level'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isPendingElsewhere ? ' disabled data-pending-verification="true"' : ''; ?>><?php echo htmlspecialchars((string)$material['material_code'] . ' | ' . (string)$material['material_name'] . ' | ' . (string)$material['unit'] . ($isPendingElsewhere ? ' - Pending Clerk Verification' : '')); ?></option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                        <small class="shared-field-error shared-field-error--reserved" data-stock-in-material-error aria-live="polite" hidden></small>
                                                    </div>
                                                    <div class="input-group">
                                                        <label><span class="material-delivery-field-label">Expected Qty <span class="required-indicator" aria-hidden="true">*</span></span></label>
                                                        <div class="material-quantity-control">
                                                            <input type="number" name="edit_quantities[]" min="0.01" max="<?php echo htmlspecialchars(material_stock_decimal_max()); ?>" step="0.01" data-stock-in-quantity required>
                                                            <span data-stock-in-unit>Unit</span>
                                                        </div>
                                                        <small class="material-stock-limit-warning shared-field-feedback--reserved" data-stock-limit-warning aria-live="polite"></small>
                                                    </div>
                                                    <button type="button" class="material-row-remove" data-stock-in-row-remove aria-label="Remove material">&times;</button>
                                                </div>
                                            </template>
                                            <button type="button" class="btn-secondary material-delivery-edit-add" data-delivery-edit-add>+ Add Material</button>
                                            <div class="material-delivery-edit-footer">
                                                <button type="button" class="btn-secondary" data-delivery-edit-cancel>Cancel Editing</button>
                                                <button type="submit" class="btn-primary">Save Changes</button>
                                            </div>
                                        </form>
                                        <form method="post" data-delivery-cancel-form hidden>
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                            <input type="hidden" name="action" value="cancel_pending_delivery">
                                            <input type="hidden" name="original_receipt_no" value="<?php echo htmlspecialchars((string)$delivery['delivery_receipt_no']); ?>">
                                        </form>
                                    <?php endif; ?>
                                </template>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="material-remove-modal" data-delivery-action-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="deliveryActionTitle" aria-describedby="deliveryActionMessage">
                <h2 id="deliveryActionTitle" data-delivery-action-title>Confirm change?</h2>
                <p id="deliveryActionMessage" data-delivery-action-message>Please check the delivery details.</p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-delivery-action-close>Go Back</button>
                    <button type="button" class="btn-primary" data-delivery-action-confirm>Confirm</button>
                </div>
            </section>
        </div>
    </div>
</main>
<?php include __DIR__ . '/../../../layout/footer.php'; ?>
