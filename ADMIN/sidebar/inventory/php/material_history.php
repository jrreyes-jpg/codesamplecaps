<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/material_stock.php';
require_once __DIR__ . '/../../../../config/material_physical_count.php';
require_once __DIR__ . '/../../../../config/material_delivery_verification.php';

require_role('admin');

$deliveryReviewCsrf = auth_csrf_token('admin_delivery_count_review');
$deliveryReviewFlashKey = 'admin_delivery_count_review_flash';
$deliveryReviewFlash = $_SESSION[$deliveryReviewFlashKey] ?? null;
unset($_SESSION[$deliveryReviewFlashKey]);

$historyRedirect = static function (): void {
    $query = ['view' => 'history'];
    if (isset($_POST['material_id']) && (int)$_POST['material_id'] > 0) {
        $query['material_id'] = (int)$_POST['material_id'];
    }
    if (in_array($_POST['type'] ?? '', material_stock_history_filter_types(), true)) {
        $query['type'] = (string)$_POST['type'];
    }
    if (($_POST['return'] ?? '') === 'delivery') {
        $query['return'] = 'delivery';
    }
    header('Location: /codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php?' . http_build_query($query));
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'admin_delivery_count_review')) {
            throw new RuntimeException('Security check failed. Please try again.');
        }
        $deliveryId = filter_var($_POST['delivery_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $action = is_string($_POST['delivery_review_action'] ?? null) ? (string)$_POST['delivery_review_action'] : '';
        if ($deliveryId === 0) {
            throw new RuntimeException('Delivery count was not found.');
        }
        if ($action === 'accept_actual') {
            material_delivery_verification_accept_discrepancy($conn, $deliveryId, (int)$_SESSION['user_id']);
            $_SESSION[$deliveryReviewFlashKey] = ['type' => 'success', 'message' => 'Actual Clerk count accepted. Stock was updated.'];
        } elseif ($action === 'request_recount') {
            material_delivery_verification_request_recount($conn, $deliveryId, (int)$_SESSION['user_id']);
            $_SESSION[$deliveryReviewFlashKey] = ['type' => 'success', 'message' => 'Recount request sent to the Inventory Clerk.'];
        } else {
            throw new RuntimeException('Invalid delivery review action.');
        }
    } catch (Throwable $exception) {
        $_SESSION[$deliveryReviewFlashKey] = ['type' => 'error', 'message' => $exception->getMessage()];
    }
    $historyRedirect();
}

$selectedMaterialId = filter_input(INPUT_GET, 'material_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$selectedType = is_string($_GET['type'] ?? null) ? trim((string)$_GET['type']) : '';
$returnToDelivery = ($_GET['return'] ?? '') === 'delivery';
if (!in_array($selectedType, material_stock_history_filter_types(), true)) {
    $selectedType = '';
}
$selectedMaterial = null;
$historyMaterials = material_stock_fetch_materials($conn, 'all');
if ($selectedMaterialId > 0) {
    $materialStmt = $conn->prepare('SELECT id, material_code, material_name, status FROM materials WHERE id = ?');
    if (!$materialStmt) {
        throw new RuntimeException('Unable to load material filter.');
    }
    $materialStmt->bind_param('i', $selectedMaterialId);
    $materialStmt->execute();
    $selectedMaterial = $materialStmt->get_result()->fetch_assoc() ?: null;
    if (!$selectedMaterial) {
        $selectedMaterialId = 0;
    }
}

$movements = material_stock_fetch_history($conn, $selectedMaterialId, $selectedType);
$physicalCounts = material_physical_count_fetch_history($conn, $selectedMaterialId);
$deliveryCounts = array_values(array_filter(
    material_delivery_verification_fetch($conn),
    static function (array $delivery) use ($selectedMaterialId, $selectedType): bool {
        if (!in_array((string)$delivery['status'], ['verified', 'discrepancy'], true)) {
            return false;
        }
        if ($selectedMaterialId > 0 && (int)$delivery['material_id'] !== $selectedMaterialId) {
            return false;
        }
        if ($selectedType === 'stock_in' && (string)$delivery['status'] !== 'verified') {
            return false;
        }
        if ($selectedType === 'discrepancy' && (string)$delivery['status'] !== 'discrepancy') {
            return false;
        }
        return $selectedType !== 'reserved';
    }
));
$displayQuantity = static function (float $quantity): string {
    return rtrim(rtrim(number_format($quantity, 2, '.', ','), '0'), '.');
};

$adminPageTitle = 'Consumable Stock History - Admin';
$adminBodyClass = 'admin-light-page';
$adminCssFiles = [
    '/codesamplecaps/ADMIN/common/css/admin-common.css?v=20261112-4',
    '/codesamplecaps/ADMIN/sidebar/inventory/css/inventory.css?v=20261203-6',
];
$adminJsFiles = [
    '/codesamplecaps/ADMIN/common/js/admin-common.js',
    '/codesamplecaps/ADMIN/sidebar/inventory/js/inventory.js?v=20261202-5',
];
include __DIR__ . '/../../../layout/header.php';
include __DIR__ . '/../../../admin_sidebar.php';
?>
<main class="main-content admin-dashboard-content inventory-main-content inventory-light-main inventory-secondary-main shared-page-surface">
    <div class="shared-page-container page-stack inventory-page-stack material-history-page">
        <?php if (is_array($deliveryReviewFlash)): ?>
            <div class="shared-toast shared-toast--<?php echo $deliveryReviewFlash['type'] === 'success' ? 'success' : 'error'; ?>" role="<?php echo $deliveryReviewFlash['type'] === 'success' ? 'status' : 'alert'; ?>" data-shared-toast>
                <span><?php echo htmlspecialchars((string)$deliveryReviewFlash['message']); ?></span>
                <button type="button" class="shared-toast__close" data-shared-toast-close aria-label="Close notification">&times;</button>
                <span class="shared-toast__progress" aria-hidden="true"></span>
            </div>
        <?php endif; ?>
        <section class="form-panel admin-flat-panel inventory-report-panel material-history-panel">
            <div class="inventory-centered-header material-history-heading">
                <a class="admin-sticky-back-button inventory-centered-header__back" href="<?php echo $returnToDelivery ? '/codesamplecaps/ADMIN/sidebar/inventory/php/material_stock_in.php' : '/codesamplecaps/ADMIN/sidebar/inventory/php/inventory.php'; ?>">&larr; <?php echo $returnToDelivery ? 'Back to Delivery Receipt' : 'Back to Inventory'; ?></a>
                <h1 class="section-title-inline inventory-centered-header__title">Consumable Stock History</h1>
                <div class="inventory-centered-header__action">
                    <?php if ($selectedMaterial || $selectedType !== ''): ?><a class="btn-secondary" href="?view=history<?php echo $returnToDelivery ? '&amp;return=delivery' : ''; ?>">Clear Filter</a><?php endif; ?>
                </div>
            </div>
            <form method="GET" class="form-grid material-history-filter">
                <input type="hidden" name="view" value="history">
                <?php if ($returnToDelivery): ?><input type="hidden" name="return" value="delivery"><?php endif; ?>
                <div class="input-group"><label for="history_material_id">Material</label><select id="history_material_id" name="material_id"><option value="">All materials</option><?php foreach ($historyMaterials as $material): ?><option value="<?php echo (int)$material['id']; ?>"<?php echo (int)$material['id'] === $selectedMaterialId ? ' selected' : ''; ?>><?php echo htmlspecialchars((string)$material['material_code'] . ' | ' . (string)$material['material_name'] . ((string)$material['status'] === 'inactive' ? ' (Archived)' : '')); ?></option><?php endforeach; ?></select></div>
                <div class="input-group"><label for="history_type">Type / Status</label><select id="history_type" name="type"><option value="">All</option><option value="stock_in"<?php echo $selectedType === 'stock_in' ? ' selected' : ''; ?>>Stock-In</option><option value="discrepancy"<?php echo $selectedType === 'discrepancy' ? ' selected' : ''; ?>>Discrepancy</option><option value="reserved"<?php echo $selectedType === 'reserved' ? ' selected' : ''; ?>>Reserved</option></select></div>
                <div class="form-actions"><button type="submit" class="btn-secondary">Apply Filter</button></div>
            </form>
            <?php if (!$selectedMaterial && isset($_GET['material_id']) && $_GET['material_id'] !== ''): ?><div class="alert alert-error">Selected material was not found.</div><?php endif; ?>

            <h2 id="delivery-count-history" class="material-history-subtitle material-history-subtitle--first">Delivery Count History</h2>
            <div class="table-responsive">
                <table class="data-table material-history-table material-delivery-history-table mobile-card-table">
                    <thead><tr><th>Date</th><th>DR No.</th><th>Material</th><th>Expected</th><th>Actual</th><th>Variance</th><th>Status</th><th>Counted By</th><th>Clerk Notes</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if ($deliveryCounts === []): ?><tr><td colspan="10" class="empty-state">No completed delivery count yet.</td></tr><?php endif; ?>
                    <?php foreach ($deliveryCounts as $delivery): ?>
                        <?php
                        $expected = (float)$delivery['expected_quantity'];
                        $actual = (float)($delivery['verified_quantity'] ?? 0);
                        $variance = $actual - $expected;
                        $isDiscrepancy = (string)$delivery['status'] === 'discrepancy';
                        ?>
                        <tr>
                            <td data-label="Date"><?php echo htmlspecialchars((string)($delivery['verified_at'] ?? $delivery['created_at'])); ?></td>
                            <td data-label="DR No."><?php echo htmlspecialchars((string)$delivery['delivery_receipt_no']); ?></td>
                            <td data-label="Material"><?php echo htmlspecialchars((string)$delivery['material_name']); ?></td>
                            <td data-label="Expected"><?php echo htmlspecialchars($displayQuantity($expected) . ' ' . (string)$delivery['unit']); ?></td>
                            <td data-label="Actual"><?php echo htmlspecialchars($displayQuantity($actual) . ' ' . (string)$delivery['unit']); ?></td>
                            <td data-label="Variance" class="<?php echo $isDiscrepancy ? 'material-history-variance--error' : ''; ?>"><?php echo htmlspecialchars(($variance > 0 ? '+' : '') . $displayQuantity($variance) . ' ' . (string)$delivery['unit']); ?></td>
                            <td data-label="Status"><span class="material-delivery-status material-delivery-status--<?php echo htmlspecialchars((string)$delivery['status']); ?>"><?php echo $isDiscrepancy ? 'Needs Review' : 'Verified'; ?></span></td>
                            <td data-label="Counted By"><?php echo htmlspecialchars(trim((string)($delivery['verified_by_name'] ?? '')) ?: 'Inventory Clerk'); ?></td>
                            <td data-label="Clerk Notes"><?php echo htmlspecialchars(trim((string)($delivery['clerk_notes'] ?? '')) ?: 'None'); ?></td>
                            <td data-label="Action">
                                <?php if ($isDiscrepancy): ?>
                                    <div class="material-history-actions">
                                        <form method="POST" data-material-confirm-form data-confirm-title="Accept actual count?" data-confirm-message="Stock will increase using the Clerk actual count." data-confirm-label="Accept Count">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($deliveryReviewCsrf); ?>">
                                            <input type="hidden" name="delivery_review_action" value="accept_actual">
                                            <input type="hidden" name="delivery_id" value="<?php echo (int)$delivery['id']; ?>">
                                            <input type="hidden" name="material_id" value="<?php echo $selectedMaterialId; ?>">
                                            <input type="hidden" name="type" value="<?php echo htmlspecialchars($selectedType); ?>">
                                            <?php if ($returnToDelivery): ?><input type="hidden" name="return" value="delivery"><?php endif; ?>
                                            <button type="submit" class="btn-primary btn-compact">Accept Actual</button>
                                        </form>
                                        <form method="POST" data-material-confirm-form data-confirm-title="Request another count?" data-confirm-message="This item will return to the Clerk count list. Stock will not change." data-confirm-label="Request Recount">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($deliveryReviewCsrf); ?>">
                                            <input type="hidden" name="delivery_review_action" value="request_recount">
                                            <input type="hidden" name="delivery_id" value="<?php echo (int)$delivery['id']; ?>">
                                            <input type="hidden" name="material_id" value="<?php echo $selectedMaterialId; ?>">
                                            <input type="hidden" name="type" value="<?php echo htmlspecialchars($selectedType); ?>">
                                            <?php if ($returnToDelivery): ?><input type="hidden" name="return" value="delivery"><?php endif; ?>
                                            <button type="submit" class="btn-secondary btn-compact">Request Recount</button>
                                        </form>
                                    </div>
                                <?php else: ?>
                                    <span class="material-history-action-done">Done</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h2 class="material-history-subtitle">Stock Movement History</h2>
            <div class="table-responsive">
                <table class="data-table material-history-table mobile-card-table">
                    <thead><tr><th>Date</th><th>Material</th><th>Type / Status</th><th>Qty</th><th>Before</th><th>After</th><th>Recorded By</th><th>Reference / Remarks</th></tr></thead>
                    <tbody>
                    <?php if ($movements === []): ?><tr><td colspan="8" class="empty-state">No consumable stock movement yet.</td></tr><?php endif; ?>
                    <?php foreach ($movements as $movement): ?><tr><td data-label="Date"><?php echo htmlspecialchars((string)$movement['created_at']); ?></td><td data-label="Material"><?php echo htmlspecialchars((string)$movement['material_name']); ?></td><td data-label="Type / Status"><?php echo htmlspecialchars(material_stock_history_type_label((string)$movement['movement_type'])); ?></td><td data-label="Qty"><?php echo htmlspecialchars((string)$movement['quantity'] . ' ' . (string)$movement['unit']); ?></td><td data-label="Before"><?php echo htmlspecialchars((string)$movement['physical_before']); ?></td><td data-label="After"><?php echo htmlspecialchars((string)$movement['physical_after']); ?></td><td data-label="Recorded By"><?php echo htmlspecialchars((string)($movement['full_name'] ?? 'System')); ?></td><td data-label="Reference / Remarks"><?php echo htmlspecialchars((string)($movement['remarks'] ?? '')); ?></td></tr><?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <h2 class="material-history-subtitle">Clerk Physical Count History</h2>
            <div class="table-responsive">
                <table class="data-table material-history-table mobile-card-table">
                    <thead><tr><th>Date</th><th>Material</th><th>Expected Stock</th><th>Clerk Count</th><th>Variance</th><th>Review Status</th><th>Counted By</th><th>Remarks</th></tr></thead>
                    <tbody>
                    <?php if ($physicalCounts === []): ?><tr><td colspan="8" class="empty-state">No Clerk physical count yet.</td></tr><?php endif; ?>
                    <?php foreach ($physicalCounts as $count): ?>
                        <?php $variance = (float)$count['counted_quantity'] - (float)$count['expected_quantity_snapshot']; $countStatus = material_physical_count_status($count); ?>
                        <tr>
                            <td data-label="Date"><?php echo htmlspecialchars((string)$count['counted_at']); ?></td>
                            <td data-label="Material"><?php echo htmlspecialchars((string)$count['material_name']); ?></td>
                            <td data-label="Expected Stock"><?php echo htmlspecialchars($displayQuantity((float)$count['expected_quantity_snapshot']) . ' ' . (string)$count['unit']); ?></td>
                            <td data-label="Clerk Count"><?php echo htmlspecialchars($displayQuantity((float)$count['counted_quantity']) . ' ' . (string)$count['unit']); ?></td>
                            <td data-label="Variance"><?php echo htmlspecialchars(($variance > 0 ? '+' : '') . $displayQuantity($variance) . ' ' . (string)$count['unit']); ?></td>
                            <td data-label="Review Status"><?php echo htmlspecialchars($countStatus['label']); ?></td>
                            <td data-label="Counted By"><?php echo htmlspecialchars(trim((string)$count['counted_by_name']) ?: 'Inventory Clerk'); ?></td>
                            <td data-label="Remarks"><?php echo htmlspecialchars(trim((string)$count['remarks']) ?: '—'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="material-remove-modal" data-material-archive-modal hidden>
            <section class="material-remove-modal__panel" role="dialog" aria-modal="true" aria-labelledby="deliveryReviewTitle" aria-describedby="deliveryReviewMessage">
                <h2 id="deliveryReviewTitle" data-material-confirm-title>Confirm action?</h2>
                <p id="deliveryReviewMessage" data-material-archive-message></p>
                <div class="material-remove-modal__actions">
                    <button type="button" class="btn-secondary" data-material-archive-close>Cancel</button>
                    <button type="button" class="btn-primary" data-material-archive-confirm>Confirm</button>
                </div>
            </section>
        </div>
    </div>
</main>
<?php include __DIR__ . '/../../../layout/footer.php'; ?>
