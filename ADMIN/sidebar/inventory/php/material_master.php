<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/material_stock.php';
require_once __DIR__ . '/../../../../config/material_physical_count.php';
require_once __DIR__ . '/../../../../config/material_detail_suggestion_service.php';
require_once __DIR__ . '/../../../../config/material_category_service.php';

require_role('admin');

// Admin lang ang puwedeng magbago ng material master data.
$materialCsrfToken = auth_csrf_token('admin_material_master');
$materialFlashKey = 'admin_material_master_flash';
$materialFormStateKey = 'admin_material_master_form_state';
$materialFilter = in_array($_GET['material_filter'] ?? 'active', ['active', 'inactive'], true)
    ? (string)($_GET['material_filter'] ?? 'active')
    : 'active';
try {
    $materialCategories = material_category_list($conn);
    $materialCategoryReady = true;
} catch (mysqli_sql_exception $exception) {
    error_log('Material category list unavailable: ' . $exception->getMessage());
    $materialCategories = array_values(array_diff(material_detail_suggestion_categories(), ['Other']));
    $materialCategoryReady = false;
}
$materialCategories[] = 'Other'; // Para mabuksan ang lumang material records.
$materialUnits = material_detail_suggestion_units();
$wholeCountUnits = material_stock_whole_count_units();
$materialNameMaxLength = 180;
$materialSpecificCategoryMaxLength = 80;
$materialDescriptionMaxLength = 255;

$materialPostText = static function (mixed $value): string {
    return is_string($value) || is_numeric($value) ? (string)$value : '';
};

$materialTextLength = static function (string $value): int {
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
};

$materialRedirect = static function (string $filter = 'active'): void {
    header('Location: /codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?view=materials&material_filter=' . urlencode($filter));
    exit;
};

$materialDuplicateStatus = static function (mysqli $conn, string $name, int $excludeMaterialId = 0): ?string {
    $normalized = material_detail_name_identity($name);
    $result = $conn->query('SELECT id, material_name, status FROM materials');
    if (!$result) {
        throw new RuntimeException('Unable to check existing materials.');
    }
    while ($row = $result->fetch_assoc()) {
        if ((int)$row['id'] === $excludeMaterialId) {
            continue;
        }
        $saved = material_detail_name_identity((string)$row['material_name']);
        if ($saved === $normalized) {
            return (string)$row['status'];
        }
    }
    return null;
};

$validateMaterialValues = static function (array $values) use (
    $materialCategories,
    $materialUnits,
    $materialTextLength,
    $materialNameMaxLength,
    $materialSpecificCategoryMaxLength,
    $materialDescriptionMaxLength
): array {
    $name = material_detail_normalize_name((string)$values['material_name']);
    $description = trim((string)$values['description']);
    $category = trim((string)$values['category']);
    $specificCategory = material_detail_normalize_name((string)($values['specific_category'] ?? ''));
    $unit = trim((string)$values['unit']);
    $reorderRaw = trim((string)$values['reorder_level']);
    $maximumRaw = trim((string)($values['maximum_stock_level'] ?? ''));
    $stockEntryType = ($values['stock_entry_type'] ?? 'new') === 'existing' ? 'existing' : 'new';
    $openingStockRaw = trim((string)($values['opening_stock_expected'] ?? ''));
    $fieldErrors = [];

    if ($name === '') {
        $fieldErrors['material_name'] = 'Enter a material name.';
    } elseif ($materialTextLength($name) > $materialNameMaxLength) {
        $fieldErrors['material_name'] = 'Material name must be 180 characters or less.';
    } elseif (!material_detail_suggestion_valid_name($name)) {
        $fieldErrors['material_name'] = 'Enter a valid material name.';
    }
    if (!in_array($category, $materialCategories, true)) {
        $fieldErrors['category'] = 'Select a category.';
    }
    if ($category === 'Other') {
        if ($specificCategory === '') {
            $fieldErrors['specific_category'] = 'Enter the specific category.';
        } elseif ($materialTextLength($specificCategory) > $materialSpecificCategoryMaxLength) {
            $fieldErrors['specific_category'] = 'Specific category must be 80 characters or less.';
        } elseif (!material_detail_suggestion_valid_name($specificCategory)) {
            $fieldErrors['specific_category'] = 'Enter a valid specific category.';
        }
    } else {
        $specificCategory = '';
    }
    if (!in_array($unit, $materialUnits, true)) {
        $fieldErrors['unit'] = 'Select a unit.';
    }

    $thresholdUnit = in_array($unit, $materialUnits, true) ? $unit : 'this unit';
    $thresholdError = material_stock_threshold_error($reorderRaw, $thresholdUnit);
    if ($thresholdError !== null || (float)$reorderRaw <= 0) {
        $fieldErrors['reorder_level'] = 'Enter a low stock alert level greater than zero.';
    }
    $maximumError = material_stock_threshold_error($maximumRaw, $thresholdUnit);
    if ($maximumError !== null || (float)$maximumRaw <= 0) {
        $fieldErrors['maximum_stock_level'] = 'Enter a value above zero.';
    } elseif ($thresholdError === null && (float)$reorderRaw > 0 && (float)$maximumRaw <= (float)$reorderRaw) {
        $fieldErrors['maximum_stock_level'] = 'Must be higher than low stock.';
    }

    if ($materialTextLength($description) > $materialDescriptionMaxLength) {
        $fieldErrors['description'] = 'Description must be 255 characters or less.';
    } else {
        $descriptionControlCheck = preg_replace('/[\r\n\t]/u', '', $description);
        if ($descriptionControlCheck === null || preg_match('/\p{C}/u', $descriptionControlCheck) === 1) {
            $fieldErrors['description'] = 'Description contains invalid characters.';
        }
    }

    $openingStockExpected = null;
    if ($stockEntryType === 'existing') {
        $openingStockExpected = is_numeric($openingStockRaw) ? (float)$openingStockRaw : null;
        if ($openingStockExpected === null
            || $openingStockExpected <= 0
            || $openingStockExpected > (float)material_stock_decimal_max()
            || (material_stock_unit_requires_whole_number($unit) && $openingStockExpected !== floor($openingStockExpected))) {
            $fieldErrors['opening_stock_expected'] = 'Enter expected opening stock above zero.';
        } elseif ($maximumError === null && (float)$maximumRaw > 0 && $openingStockExpected > (float)$maximumRaw) {
            $fieldErrors['opening_stock_expected'] = 'Expected opening stock cannot exceed the maximum stock level.';
        }
    }

    return [
        'name' => $name,
        'description' => $description,
        'category' => $category,
        'specific_category' => $specificCategory,
        'unit' => $unit,
        'reorder' => $thresholdError === null && (float)$reorderRaw > 0 ? (float)$reorderRaw : null,
        'maximum_stock_level' => $maximumError === null && (float)$maximumRaw > 0 ? (float)$maximumRaw : null,
        'stock_entry_type' => $stockEntryType,
        'opening_stock_expected' => $openingStockExpected,
        'errors' => $fieldErrors,
    ];
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $materialPostText($_POST['material_action'] ?? '');
    $redirectFilter = in_array($_POST['material_filter'] ?? '', ['active', 'inactive'], true)
        ? (string)$_POST['material_filter']
        : 'active';
    $submittedMaterialValues = [];

    try {
        if (!auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'admin_material_master')) {
            throw new RuntimeException('Security check failed. Please try again.');
        }

        if ($action === 'create' || $action === 'update') {
            $tokenScope = $action === 'update' ? 'admin_material_update' : 'admin_material_create';
            if (!material_stock_consume_once_token($tokenScope, $_POST['request_token'] ?? null)) {
                throw new RuntimeException('This material was already submitted. Please try again.');
            }
            $materialId = $action === 'update'
                ? filter_var($materialPostText($_POST['material_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
                : 0;
            $submittedMaterialValues = [
                'material_name' => $materialPostText($_POST['material_name'] ?? ''),
                'category' => $materialPostText($_POST['category'] ?? ''),
                'specific_category' => $materialPostText($_POST['specific_category'] ?? ''),
                'unit' => $materialPostText($_POST['unit'] ?? ($_POST['locked_unit'] ?? '')),
                'reorder_level' => $materialPostText($_POST['reorder_level'] ?? ''),
                'maximum_stock_level' => $materialPostText($_POST['maximum_stock_level'] ?? ''),
                'description' => $materialPostText($_POST['description'] ?? ''),
                'stock_entry_type' => $materialPostText($_POST['stock_entry_type'] ?? 'new'),
                'opening_stock_expected' => $materialPostText($_POST['opening_stock_expected'] ?? ''),
            ];
            $validated = $validateMaterialValues($submittedMaterialValues);
            $fieldErrors = $validated['errors'];

            if ($action === 'create' && $validated['category'] === 'Other') {
                $fieldErrors['category'] = 'Select an available category.';
            }

            if (!isset($fieldErrors['material_name'])) {
                $duplicateStatus = $materialDuplicateStatus($conn, $validated['name'], (int)$materialId);
                if ($duplicateStatus !== null) {
                    $fieldErrors['material_name'] = $duplicateStatus === 'inactive'
                        ? 'This material already exists and is archived.'
                        : 'This material already exists.';
                }
            }

            if ($fieldErrors !== []) {
                $_SESSION[$materialFormStateKey] = [
                    'mode' => $action === 'update' ? 'edit' : 'add',
                    'material_id' => (int)$materialId,
                    'errors' => $fieldErrors,
                    'values' => $submittedMaterialValues,
                ];
                $materialRedirect($redirectFilter);
            }

            if ($action === 'update') {
                material_stock_update_material(
                    $conn,
                    (int)$materialId,
                    $validated['name'],
                    $validated['category'],
                    $validated['specific_category'],
                    $validated['unit'],
                    (float)$validated['reorder'],
                    $validated['maximum_stock_level'],
                    $validated['description'],
                    (int)$_SESSION['user_id']
                );
                $_SESSION[$materialFlashKey] = ['type' => 'success', 'action' => 'update', 'message' => 'Material updated successfully.'];
            } else {
                $code = material_stock_create_material(
                    $conn,
                    $validated['name'],
                    $validated['category'],
                    $validated['specific_category'],
                    $validated['unit'],
                    (float)$validated['reorder'],
                    $validated['maximum_stock_level'],
                    $validated['description'],
                    $validated['stock_entry_type'],
                    $validated['opening_stock_expected']
                );
                $_SESSION[$materialFlashKey] = ['type' => 'success', 'action' => 'create', 'message' => 'Material ' . $code . ' created.'];
            }
        } else {
            $materialId = filter_var($materialPostText($_POST['material_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $countId = filter_var($materialPostText($_POST['count_id'] ?? ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            if ($action === 'accept_physical_count' || $action === 'request_physical_recount') {
                material_physical_count_review(
                    $conn,
                    $countId,
                    $action === 'accept_physical_count' ? 'accept' : 'recount',
                    (int)$_SESSION['user_id']
                );
                $_SESSION[$materialFlashKey] = [
                    'type' => 'success',
                    'message' => $action === 'accept_physical_count'
                        ? 'Physical count accepted. System stock was updated.'
                        : 'Recount request sent to the Inventory Clerk.',
                ];
            } elseif ($action === 'archive') {
                material_stock_archive_material($conn, $materialId);
                $_SESSION[$materialFlashKey] = ['type' => 'success', 'message' => 'Material archived.'];
            } elseif ($action === 'restore') {
                material_stock_restore_material($conn, $materialId);
                $_SESSION[$materialFlashKey] = ['type' => 'success', 'message' => 'Material restored.'];
            } elseif ($action === 'permanent_delete') {
                material_stock_permanently_delete_material($conn, $materialId);
                $_SESSION[$materialFlashKey] = ['type' => 'success', 'message' => 'Material permanently deleted.'];
            } else {
                throw new RuntimeException('Invalid material action.');
            }
        }
    } catch (Throwable $exception) {
        if ($action === 'create' || $action === 'update') {
            $isUnitRestriction = $exception->getMessage() === 'Unit cannot be changed because this material has stock or history.';
            if ($isUnitRestriction && isset($materialId) && (int)$materialId > 0) {
                $savedUnitStatement = $conn->prepare('SELECT unit FROM materials WHERE id = ? LIMIT 1');
                if ($savedUnitStatement) {
                    $savedMaterialId = (int)$materialId;
                    $savedUnitStatement->bind_param('i', $savedMaterialId);
                    $savedUnitStatement->execute();
                    $savedUnitRow = $savedUnitStatement->get_result()->fetch_assoc();
                    if ($savedUnitRow) {
                        $submittedMaterialValues['unit'] = (string)$savedUnitRow['unit'];
                    }
                }
            }
            $safeError = in_array($exception->getMessage(), [
                'Security check failed. Please try again.',
                'This material was already submitted. Please try again.',
                'Material not found. Refresh the report and try again.',
                'Category no longer exists. Please select another category.',
            ], true)
                ? $exception->getMessage()
                : 'We could not save the material. Please try again.';
            $_SESSION[$materialFormStateKey] = [
                'mode' => $action === 'update' ? 'edit' : 'add',
                'material_id' => isset($materialId) ? (int)$materialId : 0,
                'general_error' => $isUnitRestriction ? '' : $safeError,
                'errors' => $isUnitRestriction ? ['unit' => $exception->getMessage()] : [],
                'values' => $submittedMaterialValues !== [] ? $submittedMaterialValues : [
                    'material_name' => $materialPostText($_POST['material_name'] ?? ''),
                    'category' => $materialPostText($_POST['category'] ?? ''),
                    'specific_category' => $materialPostText($_POST['specific_category'] ?? ''),
                    'unit' => $materialPostText($_POST['unit'] ?? ($_POST['locked_unit'] ?? '')),
                    'reorder_level' => $materialPostText($_POST['reorder_level'] ?? ''),
                    'maximum_stock_level' => $materialPostText($_POST['maximum_stock_level'] ?? ''),
                    'description' => $materialPostText($_POST['description'] ?? ''),
                    'stock_entry_type' => $materialPostText($_POST['stock_entry_type'] ?? 'new'),
                    'opening_stock_expected' => $materialPostText($_POST['opening_stock_expected'] ?? ''),
                ],
            ];
        } else {
            $_SESSION[$materialFlashKey] = ['type' => 'error', 'message' => $exception->getMessage()];
        }
    }
    $materialRedirect($redirectFilter);
}

$materialFlash = $_SESSION[$materialFlashKey] ?? null;
unset($_SESSION[$materialFlashKey]);
$materialCreateSucceeded = is_array($materialFlash) && ($materialFlash['action'] ?? '') === 'create';
$materialFormState = $_SESSION[$materialFormStateKey] ?? null;
unset($_SESSION[$materialFormStateKey]);
$materialFormValues = is_array($materialFormState['values'] ?? null) ? $materialFormState['values'] : [];
$materialFormErrors = is_array($materialFormState['errors'] ?? null) ? $materialFormState['errors'] : [];
$materialFieldError = static fn(string $field): string => (string)($materialFormErrors[$field] ?? '');
$materialFormMode = ($materialFormState['mode'] ?? 'add') === 'edit' ? 'edit' : 'add';
$materialFormMaterialId = (int)($materialFormState['material_id'] ?? 0);
$materialCreateRequestToken = material_stock_issue_once_token('admin_material_create');
$materialUpdateRequestToken = material_stock_issue_once_token('admin_material_update');
$materials = material_stock_fetch_materials($conn, $materialFilter);
$allMaterials = material_stock_fetch_materials($conn, 'all');
$usedMaterialCategories = [];
foreach ($allMaterials as $savedMaterial) {
    $savedCategory = (string)($savedMaterial['category'] ?? '');
    $effectiveCategory = $savedCategory === 'Other' ? (string)($savedMaterial['specific_category'] ?? '') : $savedCategory;
    if (trim($effectiveCategory) !== '') $usedMaterialCategories[material_detail_name_identity($effectiveCategory)] = true;
}
$materialNameIndex = array_map(
    static fn(array $material): array => [
        'id' => (int)$material['id'],
        'name' => (string)$material['material_name'],
        'code' => (string)$material['material_code'],
        'category' => trim((string)($material['specific_category'] ?: $material['category'] ?? '')),
        'unit' => (string)$material['unit'],
        'status' => (string)$material['status'],
    ],
    $allMaterials
);
$archiveBlockReasons = $materialFilter === 'active'
    ? material_stock_fetch_archive_block_reasons($conn, $materials)
    : [];
$latestPhysicalCounts = material_physical_count_fetch_latest($conn);
$deletableMaterialIds = array_fill_keys(material_stock_fetch_deletable_material_ids($conn), true);
$materialFormUnitEditable = $materialFormMode !== 'edit' || isset($deletableMaterialIds[$materialFormMaterialId]);
$displayMaterialQuantity = static function (float $quantity): string {
    return rtrim(rtrim(number_format($quantity, 2, '.', ','), '0'), '.');
};
$adminPageTitle = 'Consumable Material Master - Admin';
$adminBodyClass = 'admin-light-page';
$adminCssFiles = [
    '/codesamplecaps/ADMIN/common/css/admin-common.css?v=20261112-4',
    '/codesamplecaps/SHARED/form-validation/css/form-validation.css?v=20261202-1',
    '/codesamplecaps/SHARED/list-controls/css/list-controls.css?v=20261130-1',
    '/codesamplecaps/SHARED/action-loading/css/action-loading.css',
    '/codesamplecaps/ADMIN/sidebar/inventory/css/inventory.css?v=20261202-7',
];
$adminJsFiles = [
    '/codesamplecaps/ADMIN/common/js/admin-common.js',
    '/codesamplecaps/SHARED/action-loading/js/action-loading.js',
    '/codesamplecaps/SHARED/list-controls/js/list-controls.js?v=20261130-1',
    '/codesamplecaps/ADMIN/sidebar/inventory/js/inventory.js?v=20261202-5',
];
include __DIR__ . '/../../../layout/header.php';
include __DIR__ . '/../../../admin_sidebar.php';
?>
<main class="main-content inventory-main-content inventory-light-main material-master-main">
    <div class="shared-page-container page-stack inventory-page-stack material-master-page">
        <?php if ($materialFlash): ?>
            <div class="shared-toast shared-toast--<?php echo $materialFlash['type'] === 'success' ? 'success' : 'error'; ?>" role="<?php echo $materialFlash['type'] === 'success' ? 'status' : 'alert'; ?>" data-shared-toast>
                <span><?php echo htmlspecialchars((string)$materialFlash['message']); ?></span>
                <button type="button" class="shared-toast__close" data-shared-toast-close aria-label="Close notification">&times;</button>
                <span class="shared-toast__progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>

        <section class="form-panel inventory-report-panel admin-flat-panel">
            <div class="inventory-report-heading">
                <div>
                    <h1 class="shared-list-title"><?php echo $materialFilter === 'inactive' ? 'Archived Materials' : 'Inventory'; ?></h1>
                </div>
                <div class="inventory-report-heading__actions">
                    <a class="btn-secondary" href="/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?view=history">Stock History</a>
                    <a class="btn-secondary" href="/codesamplecaps/ADMIN/sidebar/inventory/php/material_stock_in.php">Log Delivery Receipt</a>
                    <div class="material-add-menu" data-material-add-menu>
                        <button type="button" class="btn-primary" data-material-modal-open aria-haspopup="menu" aria-expanded="false">+ Add Material</button>
                        <div class="material-add-menu__options" data-material-add-options role="menu" hidden>
                            <button type="button" role="menuitem" data-material-entry-select="new">
                                <strong>New Material</strong>
                                <span>No Current Stock</span>
                            </button>
                            <button type="button" role="menuitem" data-material-entry-select="existing">
                                <strong>Existing Material</strong>
                                <span>With Current Stock</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
            <div class="inventory-report-search" data-shared-list-controls data-shared-list-target=".material-master-table" data-shared-list-item="[data-inventory-report-row]" data-shared-list-empty="[data-inventory-report-empty]">
                <label class="sr-only" for="inventoryReportSearch">Search inventory</label>
                <div class="shared-list-search-field">
                    <input id="inventoryReportSearch" type="search" placeholder="Search item, description, or unit" data-shared-list-search>
                    <button type="button" class="shared-list-search-clear" data-shared-list-clear aria-label="Clear search" hidden>&times;</button>
                    <span class="shared-list-search-icon" aria-hidden="true"></span>
                </div>
            </div>
            <div class="material-list-filters" aria-label="Material status filter">
                <a class="action-chip<?php echo $materialFilter === 'active' ? ' active-chip' : ''; ?>" href="/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?view=materials&amp;material_filter=active">Active</a>
                <a class="action-chip<?php echo $materialFilter === 'inactive' ? ' active-chip' : ''; ?>" href="/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?view=materials&amp;material_filter=inactive">Archived</a>
            </div>
            <div class="table-responsive">
                <table class="data-table material-master-table mobile-card-table">
                    <colgroup>
                        <col class="material-col-item"><col class="material-col-unit"><col class="material-col-stock"><col class="material-col-stock"><col class="material-col-stock"><col class="material-col-count"><col class="material-col-variance"><col class="material-col-status"><col class="material-col-remarks"><col class="material-col-actions">
                    </colgroup>
                    <thead><tr><th>Item</th><th>Unit</th><th>On-Hand</th><th>Reserved</th><th>Available</th><th>Clerk Count</th><th>Variance</th><th>Count Status</th><th>Remarks</th><th><span class="sr-only">More actions</span></th></tr></thead>
                    <tbody>
                    <?php if ($materials === []): ?><tr><td colspan="10" class="empty-state"><?php echo $materialFilter === 'inactive' ? 'No archived materials.' : 'No active materials yet.'; ?></td></tr><?php endif; ?>
                    <?php foreach ($materials as $material): ?>
                        <?php
                        $latestCount = $latestPhysicalCounts[(int)$material['id']] ?? null;
                        $variance = $latestCount === null
                            ? null
                            : (float)$latestCount['counted_quantity'] - (float)$latestCount['expected_quantity_snapshot'];
                        $isShortage = $variance !== null && $variance < -0.005;
                        $archiveBlockReason = $archiveBlockReasons[(int)$material['id']] ?? '';
                        $canArchive = $archiveBlockReason === '';
                        $archiveHelpText = str_contains($archiveBlockReason, 'Clerk count is pending')
                            ? 'Complete the clerk count before archiving.'
                            : $archiveBlockReason;
                        $countStatus = material_physical_count_status($latestCount);
                        $stockStatus = material_stock_alert_status($material);
                        $description = trim((string)$material['description']);
                        ?>
                        <tr class="<?php echo $isShortage ? 'material-master-row--shortage' : ''; ?>" data-inventory-report-row data-list-search="<?php echo htmlspecialchars(implode(' ', [(string)$material['material_name'], (string)$material['material_code'], $description, (string)$material['unit']]), ENT_QUOTES, 'UTF-8'); ?>">
                            <td data-label="Item" class="material-item-cell">
                                <strong><?php echo htmlspecialchars((string)$material['material_name']); ?></strong>
                                <small><?php echo htmlspecialchars((string)$material['material_code']); ?></small>
                                <?php if ($description !== ''): ?><button type="button" class="material-description-view" data-material-description-open data-material-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>" data-material-description="<?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?>">View Description</button><?php endif; ?>
                            </td>
                            <td data-label="Unit"><?php echo htmlspecialchars((string)$material['unit']); ?></td>
                            <td data-label="On-Hand Stock" class="material-master-number">
                                <strong><?php echo htmlspecialchars($displayMaterialQuantity((float)$material['physical_quantity'])); ?></strong>
                                <?php if (in_array((string)($material['opening_stock_status'] ?? ''), ['pending_count', 'pending_review', 'recount'], true)): ?>
                                    <small>Expected opening: <?php echo htmlspecialchars($displayMaterialQuantity((float)$material['opening_stock_expected'])); ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Reserved Stock" class="material-master-number"><strong><?php echo htmlspecialchars($displayMaterialQuantity((float)$material['reserved_quantity'])); ?></strong></td>
                            <td data-label="Available Stock" class="material-master-number material-stock-cell">
                                <strong><?php echo htmlspecialchars($displayMaterialQuantity(material_stock_available_quantity($material))); ?></strong>
                                <?php if ($stockStatus !== 'available'): ?>
                                    <span class="material-stock-status material-stock-status--<?php echo htmlspecialchars($stockStatus); ?>"><?php echo $stockStatus === 'out-of-stock' ? 'Out of Stock' : 'Low Stock'; ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Clerk Physical Count" class="material-master-count">
                                <?php if ($latestCount === null): ?>
                                    <span class="material-audit-pending">Not yet counted</span>
                                <?php else: ?>
                                    <strong><?php echo htmlspecialchars($displayMaterialQuantity((float)$latestCount['counted_quantity'])); ?></strong>
                                <?php endif; ?>
                            </td>
                            <td data-label="Variance" class="material-master-number material-variance<?php echo $isShortage ? ' material-variance--shortage' : ''; ?>">
                                <?php echo $variance === null ? '&mdash;' : htmlspecialchars($displayMaterialQuantity($variance)); ?>
                            </td>
                            <td data-label="Count Status" class="material-count-review">
                                <span class="material-count-status material-count-status--<?php echo htmlspecialchars($countStatus['tone'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($countStatus['label']); ?></span>
                                <?php if ($latestCount && $countStatus['needs_review']): ?>
                                    <div class="material-count-review__actions">
                                        <form method="POST" data-material-confirm-form data-confirm-title="Accept physical count?" data-confirm-message="System stock will be changed to the Clerk count." data-confirm-label="Accept Count">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                                            <input type="hidden" name="material_action" value="accept_physical_count">
                                            <input type="hidden" name="count_id" value="<?php echo (int)$latestCount['id']; ?>">
                                            <input type="hidden" name="material_filter" value="active">
                                            <button type="submit" class="material-count-action material-count-action--accept">Accept Count</button>
                                        </form>
                                        <form method="POST">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                                            <input type="hidden" name="material_action" value="request_physical_recount">
                                            <input type="hidden" name="count_id" value="<?php echo (int)$latestCount['id']; ?>">
                                            <input type="hidden" name="material_filter" value="active">
                                            <button type="submit" class="material-count-action material-count-action--recount">Request Recount</button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Remarks" class="material-report-remarks">
                                <?php echo $latestCount === null || trim((string)($latestCount['remarks'] ?? '')) === '' ? '&mdash;' : nl2br(htmlspecialchars((string)$latestCount['remarks'])); ?>
                            </td>
                            <td data-label="More">
                                <div class="material-row-menu" data-material-row-menu>
                                    <button type="button" class="material-row-menu__toggle" data-material-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-label="More actions for <?php echo htmlspecialchars((string)$material['material_name']); ?>">&#8942;</button>
                                    <div class="material-row-menu__panel" data-material-menu-panel role="menu" hidden>
                                        <?php if ($materialFilter === 'active'): ?>
                                            <button
                                                type="button"
                                                class="material-row-menu__edit"
                                                data-material-edit-open
                                                data-material-id="<?php echo (int)$material['id']; ?>"
                                                data-material-name="<?php echo htmlspecialchars((string)$material['material_name'], ENT_QUOTES, 'UTF-8'); ?>"
                                                data-material-description="<?php echo htmlspecialchars((string)($material['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                data-material-category="<?php echo htmlspecialchars((string)($material['category'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                data-material-specific-category="<?php echo htmlspecialchars((string)($material['specific_category'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                data-material-unit="<?php echo htmlspecialchars((string)$material['unit'], ENT_QUOTES, 'UTF-8'); ?>"
                                                data-material-reorder="<?php echo htmlspecialchars((string)($material['reorder_level'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                data-material-maximum="<?php echo htmlspecialchars((string)($material['maximum_stock_level'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                data-unit-editable="<?php echo isset($deletableMaterialIds[(int)$material['id']]) ? 'true' : 'false'; ?>"
                                                role="menuitem"
                                            >Edit</button>
                                        <?php endif; ?>
                                        <?php if ($materialFilter === 'active'): ?>
                                            <?php if ($canArchive): ?>
                                                <form method="POST" data-material-archive-form>
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                                                    <input type="hidden" name="material_id" value="<?php echo (int)$material['id']; ?>">
                                                    <input type="hidden" name="material_action" value="archive">
                                                    <input type="hidden" name="material_filter" value="active">
                                                    <button type="submit" class="material-row-menu__archive" data-material-name="<?php echo htmlspecialchars((string)$material['material_name']); ?>" role="menuitem">Archive</button>
                                                </form>
                                            <?php else: ?>
                                                <button type="button" class="material-row-menu__archive" role="menuitem" data-material-archive-blocked="<?php echo htmlspecialchars($archiveHelpText, ENT_QUOTES, 'UTF-8'); ?>">Archive</button>
                                            <?php endif; ?>
                                        <?php elseif (isset($deletableMaterialIds[(int)$material['id']])): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                                                <input type="hidden" name="material_id" value="<?php echo (int)$material['id']; ?>">
                                                <input type="hidden" name="material_action" value="restore">
                                                <input type="hidden" name="material_filter" value="inactive">
                                                <button type="submit" class="material-row-menu__edit" role="menuitem">Restore</button>
                                            </form>
                                            <form method="POST" data-material-remove-form>
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                                                <input type="hidden" name="material_id" value="<?php echo (int)$material['id']; ?>">
                                                <input type="hidden" name="material_filter" value="inactive">
                                                <input type="hidden" name="material_action" value="permanent_delete">
                                                <button type="button" class="material-row-menu__remove" data-material-remove-open data-material-name="<?php echo htmlspecialchars((string)$material['material_name']); ?>" role="menuitem">Remove</button>
                                            </form>
                                        <?php else: ?>
                                            <?php if ($materialFilter === 'inactive'): ?>
                                                <form method="POST">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                                                    <input type="hidden" name="material_id" value="<?php echo (int)$material['id']; ?>">
                                                    <input type="hidden" name="material_action" value="restore">
                                                    <input type="hidden" name="material_filter" value="inactive">
                                                    <button type="submit" class="material-row-menu__edit" role="menuitem">Restore</button>
                                                </form>
                                                <button type="button" class="material-row-menu__remove" role="menuitem" disabled>Remove</button>
                                                <small>Cannot remove: this item has stock or history.</small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr data-inventory-report-empty hidden><td colspan="<?php echo $materialFilter === 'active' ? '10' : '9'; ?>" class="empty-state">No matching materials.</td></tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="material-description-modal" data-material-description-modal hidden>
            <section class="material-description-modal__panel" role="dialog" aria-modal="true" aria-labelledby="materialDescriptionModalTitle" aria-describedby="materialDescriptionModalText" tabindex="-1">
                <div class="material-description-modal__header">
                    <h2 id="materialDescriptionModalTitle" data-material-description-title>Material Description</h2>
                    <button type="button" data-material-description-close aria-label="Close description">&times;</button>
                </div>
                <p id="materialDescriptionModalText" data-material-description-text></p>
                <div class="material-description-modal__actions">
                    <button type="button" class="btn-secondary" data-material-description-close>Close</button>
                </div>
            </section>
        </div>

        <div class="material-create-modal" data-material-modal data-material-name-index="<?php echo htmlspecialchars((string)json_encode($materialNameIndex, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8'); ?>" data-draft-scope="<?php echo (int)$_SESSION['user_id'] . ':' . (int)($_SESSION['logged_in_at'] ?? 0); ?>" data-create-token="<?php echo htmlspecialchars($materialCreateRequestToken); ?>" data-update-token="<?php echo htmlspecialchars($materialUpdateRequestToken); ?>" data-auto-mode="<?php echo htmlspecialchars($materialFormMode); ?>" data-auto-material-id="<?php echo $materialFormMaterialId; ?>" data-create-succeeded="<?php echo $materialCreateSucceeded ? 'true' : 'false'; ?>" <?php echo $materialFormState ? 'data-auto-open="true"' : ''; ?> hidden>
            <section class="material-create-modal__panel" role="dialog" aria-modal="true" aria-labelledby="materialCreateModalTitle" tabindex="-1">
                <div class="material-create-modal__header">
                    <h2 id="materialCreateModalTitle"><?php echo $materialFormMode === 'edit' ? 'Edit Material' : 'Add Material'; ?></h2>
                    <button type="button" class="material-create-modal__close" data-material-modal-close aria-label="Close material form">&times;</button>
                </div>
                <?php if (!empty($materialFormState['general_error'])): ?>
                    <div class="alert alert-error" role="alert" tabindex="-1" data-material-general-error><?php echo htmlspecialchars((string)$materialFormState['general_error']); ?></div>
                <?php endif; ?>
                <form method="POST" data-material-create-form<?php echo $materialFormMode === 'add' && !$materialFormState ? ' hidden' : ''; ?> novalidate>
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($materialCsrfToken); ?>">
                    <input type="hidden" name="request_token" value="<?php echo htmlspecialchars($materialFormMode === 'edit' ? $materialUpdateRequestToken : $materialCreateRequestToken); ?>" data-material-request-token>
                    <input type="hidden" name="material_action" value="<?php echo $materialFormMode === 'edit' ? 'update' : 'create'; ?>" data-material-form-action>
                    <input type="hidden" name="material_id" value="<?php echo $materialFormMode === 'edit' ? $materialFormMaterialId : ''; ?>" data-material-form-id>
                    <input type="hidden" name="stock_entry_type" value="<?php echo htmlspecialchars((string)($materialFormValues['stock_entry_type'] ?? 'new')); ?>" data-material-entry-type>
                    <input type="hidden" name="locked_unit" value="<?php echo htmlspecialchars((string)($materialFormValues['unit'] ?? '')); ?>" data-material-locked-unit <?php echo $materialFormUnitEditable ? 'disabled' : ''; ?>>
                    <div class="form-grid material-master-form-grid">
                        <div class="input-group material-master-name">
                            <label for="material_name">Material Name <span class="required-indicator" aria-hidden="true">*</span></label>
                            <input id="material_name" name="material_name" maxlength="180" placeholder="e.g., CAT6 Cable or PVC Pipe 1/2&quot;" value="<?php echo htmlspecialchars((string)($materialFormValues['material_name'] ?? '')); ?>" <?php echo $materialFieldError('material_name') !== '' ? 'aria-invalid="true" aria-describedby="materialNameError"' : ''; ?> required>
                            <small id="materialNameError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="material_name"<?php echo $materialFieldError('material_name') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('material_name')); ?></small>
                        </div>
                        <div class="input-group">
                            <label for="category" id="materialCategoryLabel">Category <span class="required-indicator" aria-hidden="true">*</span></label>
                            <select id="category" name="category" <?php echo $materialFieldError('category') !== '' ? 'aria-invalid="true" aria-describedby="materialCategoryError"' : ''; ?> required><option value="" disabled<?php echo empty($materialFormValues['category']) ? ' selected' : ''; ?>>Select category</option><?php foreach ($materialCategories as $category): ?><option value="<?php echo htmlspecialchars($category); ?>" data-category-used="<?php echo isset($usedMaterialCategories[material_detail_name_identity($category)]) ? 'true' : 'false'; ?>"<?php echo $category === 'Other' ? ' hidden' . ($materialFormMode === 'edit' && ($materialFormValues['category'] ?? '') === 'Other' ? '' : ' disabled') : ''; ?><?php echo ($materialFormValues['category'] ?? '') === $category && ($category !== 'Other' || $materialFormMode === 'edit') ? ' selected' : ''; ?>><?php echo htmlspecialchars($category); ?></option><?php endforeach; ?></select>
                            <?php if ($materialCategoryReady): ?>
                                <details class="material-category-dropdown" data-category-dropdown hidden>
                                    <summary data-category-trigger aria-labelledby="materialCategoryLabel materialCategoryValue"><span id="materialCategoryValue" data-category-value>Select category</span><span aria-hidden="true">&#9662;</span></summary>
                                    <div class="material-category-dropdown__panel">
                                        <div id="materialCategoryList" class="material-category-list" data-category-manage-list></div>
                                        <button type="button" class="material-category-toggle" data-material-category-toggle aria-expanded="false" aria-controls="materialCategoryAdd">+ Add Category</button>
                                        <div id="materialCategoryAdd" class="material-category-add" data-material-category-add hidden>
                                            <label for="new_material_category">New category name</label>
                                            <input id="new_material_category" maxlength="80" placeholder="e.g., Plumbing" data-material-category-name>
                                            <button type="button" class="btn-primary material-category-save" data-material-category-save disabled>Save Category</button>
                                            <small class="material-form-error" data-material-category-error role="alert" hidden></small>
                                        </div>
                                        <small class="material-form-error" data-category-manage-error role="alert" hidden></small>
                                    </div>
                                </details>
                            <?php else: ?>
                                <small class="material-field-hint">Category setup is needed before adding categories.</small>
                            <?php endif; ?>
                            <small id="materialCategoryError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="category"<?php echo $materialFieldError('category') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('category')); ?></small>
                        </div>
                        <div class="input-group material-specific-category" data-material-specific-category-field<?php echo ($materialFormValues['category'] ?? '') === 'Other' ? '' : ' hidden'; ?>>
                            <label for="specific_category">Specific Category <span class="required-indicator" aria-hidden="true">*</span></label>
                            <input id="specific_category" name="specific_category" maxlength="80" placeholder="e.g., Abrasives and Cutting Accessories" value="<?php echo htmlspecialchars((string)($materialFormValues['specific_category'] ?? '')); ?>" <?php echo $materialFieldError('specific_category') !== '' ? 'aria-invalid="true" aria-describedby="materialSpecificCategoryError"' : ''; ?> <?php echo ($materialFormValues['category'] ?? '') === 'Other' ? 'required' : 'disabled'; ?>>
                            <small id="materialSpecificCategoryError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="specific_category"<?php echo $materialFieldError('specific_category') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('specific_category')); ?></small>
                            <small class="material-field-hint">Use a short and clear category name.</small>
                        </div>
                        <div class="input-group">
                            <label for="unit">Unit <span class="required-indicator" aria-hidden="true">*</span></label>
                            <?php $materialUnitDescriptions = trim(($materialFormUnitEditable ? '' : 'materialUnitLockReason ') . ($materialFieldError('unit') !== '' ? 'materialUnitError' : '')); ?>
                            <select id="unit" name="unit" <?php echo $materialFormUnitEditable ? '' : 'disabled '; ?><?php echo $materialFieldError('unit') !== '' ? 'aria-invalid="true" ' : ''; ?><?php echo $materialUnitDescriptions !== '' ? 'aria-describedby="' . htmlspecialchars($materialUnitDescriptions) . '" ' : ''; ?>required><option value="" disabled<?php echo empty($materialFormValues['unit']) ? ' selected' : ''; ?>>Select unit</option><?php foreach ($materialUnits as $unit): ?><option value="<?php echo htmlspecialchars($unit); ?>" data-whole-number="<?php echo in_array($unit, $wholeCountUnits, true) ? 'true' : 'false'; ?>"<?php echo ($materialFormValues['unit'] ?? '') === $unit ? ' selected' : ''; ?>><?php echo htmlspecialchars($unit); ?></option><?php endforeach; ?></select>
                            <small id="materialUnitLockReason" class="material-field-hint" data-material-unit-lock<?php echo $materialFormUnitEditable ? ' hidden' : ''; ?>>Unit cannot be changed because this material has stock or history.</small>
                            <small id="materialUnitError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="unit"<?php echo $materialFieldError('unit') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('unit')); ?></small>
                        </div>
                        <div class="input-group material-master-reorder">
                            <div class="material-field-label-row">
                                <label for="reorder_level">Low Stock Alert Level <span class="required-indicator" aria-hidden="true">*</span></label>
                                <span class="material-field-info" data-material-tooltip>
                                    <button type="button" aria-label="About Low Stock Alert Level" aria-describedby="materialReorderTooltip" aria-expanded="false">i</button>
                                    <span id="materialReorderTooltip" role="tooltip">You will receive an alert when stock reaches or falls below this level.</span>
                                </span>
                            </div>
                            <input id="reorder_level" name="reorder_level" type="number" min="<?php echo material_stock_unit_requires_whole_number((string)($materialFormValues['unit'] ?? '')) ? '1' : '0.01'; ?>" max="<?php echo htmlspecialchars(material_stock_threshold_max_for_unit((string)($materialFormValues['unit'] ?? ''))); ?>" step="<?php echo material_stock_unit_requires_whole_number((string)($materialFormValues['unit'] ?? '')) ? '1' : '0.01'; ?>" value="<?php echo htmlspecialchars((string)($materialFormValues['reorder_level'] ?? '')); ?>" placeholder="Enter alert level" <?php echo $materialFieldError('reorder_level') !== '' ? 'aria-invalid="true" aria-describedby="materialReorderError"' : ''; ?> required>
                            <small id="materialReorderError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="reorder_level"<?php echo $materialFieldError('reorder_level') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('reorder_level')); ?></small>
                        </div>
                        <div class="input-group material-master-maximum">
                            <div class="material-field-label-row">
                                <label for="maximum_stock_level">Maximum Stock Level <span class="required-indicator" aria-hidden="true">*</span></label>
                                <span class="material-field-info" data-material-tooltip>
                                    <button type="button" aria-label="About Maximum Stock Level" aria-describedby="materialMaximumTooltip" aria-expanded="false">i</button>
                                    <span id="materialMaximumTooltip" role="tooltip">You will receive a warning when a delivery exceeds this level.</span>
                                </span>
                            </div>
                            <input id="maximum_stock_level" name="maximum_stock_level" type="number" min="0.01" max="<?php echo htmlspecialchars(material_stock_threshold_max_for_unit((string)($materialFormValues['unit'] ?? ''))); ?>" step="<?php echo material_stock_unit_requires_whole_number((string)($materialFormValues['unit'] ?? '')) ? '1' : '0.01'; ?>" value="<?php echo htmlspecialchars((string)($materialFormValues['maximum_stock_level'] ?? '')); ?>" <?php echo $materialFieldError('maximum_stock_level') !== '' ? 'aria-invalid="true" aria-describedby="materialMaximumError"' : ''; ?> required>
                            <small id="materialMaximumError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="maximum_stock_level"<?php echo $materialFieldError('maximum_stock_level') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('maximum_stock_level')); ?></small>
                        </div>
                        <div class="input-group material-opening-stock" data-material-opening-stock-field<?php echo ($materialFormValues['stock_entry_type'] ?? 'new') === 'existing' ? '' : ' hidden'; ?>>
                            <label for="opening_stock_expected">Expected Opening Stock <span class="required-indicator" aria-hidden="true">*</span></label>
                            <input id="opening_stock_expected" name="opening_stock_expected" type="number" min="0.01" max="<?php echo htmlspecialchars(material_stock_decimal_max()); ?>" step="0.01" value="<?php echo htmlspecialchars((string)($materialFormValues['opening_stock_expected'] ?? '')); ?>" placeholder="Enter expected stock" <?php echo $materialFieldError('opening_stock_expected') !== '' ? 'aria-invalid="true" aria-describedby="materialOpeningStockError"' : ''; ?> <?php echo ($materialFormValues['stock_entry_type'] ?? 'new') === 'existing' ? 'required' : 'disabled'; ?>>
                            <small id="materialOpeningStockError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="opening_stock_expected"<?php echo $materialFieldError('opening_stock_expected') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('opening_stock_expected')); ?></small>
                        </div>
                        <div class="input-group material-master-description">
                            <label for="description">Description (Optional)</label>
                            <textarea id="description" name="description" maxlength="255" rows="3" placeholder="e.g., Blue cable for indoor network runs" <?php echo $materialFieldError('description') !== '' ? 'aria-invalid="true" aria-describedby="materialDescriptionError"' : ''; ?>><?php echo htmlspecialchars((string)($materialFormValues['description'] ?? '')); ?></textarea>
                            <small id="materialDescriptionError" class="material-form-error shared-field-error shared-field-error--reserved" data-material-field-error="description"<?php echo $materialFieldError('description') === '' ? ' hidden' : ''; ?>><?php echo htmlspecialchars($materialFieldError('description')); ?></small>
                        </div>
                    </div>
                    <div class="material-create-modal__actions">
                        <div class="material-create-modal__actions-end">
                            <button type="button" class="btn-secondary" data-material-modal-close>Cancel</button>
                            <button type="submit" class="btn-primary" data-material-submit><?php echo $materialFormMode === 'edit' ? 'Save Changes' : 'Add Material'; ?></button>
                        </div>
                    </div>
                </form>
            </section>
        </div>

        <div class="material-remove-modal" data-material-discard-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="materialDiscardTitle" aria-describedby="materialDiscardMessage">
                <h2 id="materialDiscardTitle">Discard unsaved material?</h2>
                <p id="materialDiscardMessage">Your entered details will be removed.</p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-material-discard-continue>Continue Editing</button>
                    <button type="button" class="btn-danger" data-material-discard-confirm>Discard</button>
                </div>
            </section>
        </div>

        <div class="material-remove-modal" data-category-delete-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="categoryDeleteTitle" aria-describedby="categoryDeleteMessage">
                <h2 id="categoryDeleteTitle">Delete category?</h2>
                <p id="categoryDeleteMessage" data-category-delete-message></p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-category-delete-cancel>Cancel</button>
                    <button type="button" class="btn-danger" data-category-delete-confirm>Delete</button>
                </div>
            </section>
        </div>

        <div class="material-remove-modal" data-material-archive-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="materialArchiveTitle" aria-describedby="materialArchiveMessage">
                <h2 id="materialArchiveTitle" data-material-confirm-title>Archive material?</h2>
                <p id="materialArchiveMessage" data-material-archive-message></p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-material-archive-close>Cancel</button>
                    <button type="button" class="btn-primary" data-material-archive-confirm>Archive</button>
                </div>
            </section>
        </div>

        <div class="material-remove-modal" data-material-remove-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="materialRemoveTitle" aria-describedby="materialRemoveMessage">
                <h2 id="materialRemoveTitle">Remove material?</h2>
                <p id="materialRemoveMessage" data-material-remove-message></p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-material-remove-close>Cancel</button>
                    <button type="button" class="btn-danger" data-material-remove-confirm>Remove</button>
                </div>
            </section>
        </div>
    </div>
</main>
<?php include __DIR__ . '/../../../layout/footer.php'; ?>
