<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/asset_delivery.php';

require_role('admin');
$csrfToken = auth_csrf_token('super_admin');
$requestToken = asset_stock_issue_once_token();
$flashKey = 'asset_delivery_flash';
$pageUrl = '/codesamplecaps/ADMIN/sidebar/assets/php/asset_delivery.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $values = [
        'inventory_id' => (int)($_POST['inventory_id'] ?? 0),
        'quantity' => trim((string)($_POST['stock_quantity'] ?? '')),
        'reference' => trim((string)($_POST['stock_remarks'] ?? '')),
    ];
    try {
        if (!auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'super_admin')) throw new RuntimeException('Security check failed. Please try again.');
        if (!asset_delivery_ready($conn)) throw new RuntimeException('Asset delivery setup is not ready. Apply the migration first.');
        if ($action === 'create_asset_delivery') {
            if (!asset_stock_consume_once_token($_POST['stock_request_token'] ?? null)) throw new RuntimeException('This form was already sent. Refresh and try again.');
            asset_delivery_create($conn, $values['inventory_id'], $values['quantity'], $values['reference'], (int)($_SESSION['user_id'] ?? 0));
            $_SESSION[$flashKey] = ['type' => 'success', 'message' => 'Delivery saved. Waiting for Clerk count.'];
        } elseif ($action === 'review_asset_delivery') {
            $decision = (string)($_POST['decision'] ?? '');
            asset_delivery_review($conn, (int)($_POST['delivery_id'] ?? 0), $decision, (int)($_SESSION['user_id'] ?? 0));
            $_SESSION[$flashKey] = ['type' => 'success', 'message' => $decision === 'accept' ? 'Delivery count accepted.' : 'Delivery recount requested.'];
        } else {
            throw new RuntimeException('Invalid action.');
        }
    } catch (Throwable $exception) {
        $_SESSION[$flashKey] = ['type' => 'error', 'message' => $exception->getMessage()];
        if ($action === 'create_asset_delivery') $_SESSION[$flashKey]['values'] = $values;
    }
    header('Location: ' . $pageUrl);
    exit;
}

$flash = $_SESSION[$flashKey] ?? null;
unset($_SESSION[$flashKey]);
$values = is_array($flash['values'] ?? null) ? $flash['values'] : ['inventory_id' => 0, 'quantity' => '', 'reference' => ''];
$ready = asset_delivery_ready($conn);
$assets = [];
$result = $conn->query('SELECT i.id, a.asset_name FROM inventory i JOIN assets a ON a.id = i.asset_id WHERE a.deleted_at IS NULL ORDER BY a.asset_name, i.id');
if ($result instanceof mysqli_result) $assets = $result->fetch_all(MYSQLI_ASSOC);
$deliveries = [];
if ($ready) {
    $result = $conn->query("SELECT d.*, a.asset_name FROM asset_deliveries d JOIN inventory i ON i.id = d.inventory_id JOIN assets a ON a.id = i.asset_id WHERE d.status IN ('pending_count', 'pending_review', 'recount') AND a.deleted_at IS NULL ORDER BY d.id DESC");
    if ($result instanceof mysqli_result) $deliveries = $result->fetch_all(MYSQLI_ASSOC);
}

$adminPageTitle = 'Log Asset Delivery - Admin';
$adminBodyClass = 'admin-light-page';
$adminCssFiles = [
    '/codesamplecaps/ADMIN/common/css/admin-common.css',
    '/codesamplecaps/ADMIN/sidebar/inventory/css/inventory.css?v=20261203-6',
    '/codesamplecaps/ADMIN/sidebar/assets/css/assets.css',
];
$adminJsFiles = ['/codesamplecaps/ADMIN/common/js/admin-common.js'];
include __DIR__ . '/../../../layout/header.php';
include __DIR__ . '/../../../admin_sidebar.php';
?>
<main class="main-content admin-dashboard-content inventory-main-content inventory-light-main inventory-secondary-main shared-page-surface">
    <div class="shared-page-container page-stack inventory-page-stack material-stock-in-page">
        <?php if (is_array($flash)): ?>
            <div class="alert alert-<?php echo ($flash['type'] ?? '') === 'success' ? 'success' : 'error'; ?>" role="status"><?php echo htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <section class="form-panel admin-material-stock-in-panel">
            <div class="inventory-centered-header material-stock-in-heading">
                <a class="admin-sticky-back-button inventory-centered-header__back" href="/codesamplecaps/ADMIN/sidebar/assets/php/assets.php">&larr; Back to Assets</a>
                <h1 class="section-title-inline inventory-centered-header__title">Log Delivery Receipt</h1>
                <div class="inventory-centered-header__action"><a class="btn-secondary" href="/codesamplecaps/ADMIN/sidebar/assets/php/asset_stock_history.php">Stock History</a></div>
            </div>
            <?php if (!$ready): ?><div class="alert alert-error">Asset delivery setup is not ready. Apply the migration first.</div><?php endif; ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="stock_request_token" value="<?php echo htmlspecialchars($requestToken, ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="create_asset_delivery">
                <div class="material-delivery-meta-grid">
                    <div class="input-group"><label for="deliveryAsset">Asset <span class="required-marker" aria-hidden="true">*</span></label><select id="deliveryAsset" name="inventory_id" required><option value="">Select asset</option><?php foreach ($assets as $asset): ?><option value="<?php echo (int)$asset['id']; ?>" <?php echo (int)$values['inventory_id'] === (int)$asset['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars((string)$asset['asset_name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                    <div class="input-group"><label for="deliveryQuantity">Expected Quantity <span class="required-marker" aria-hidden="true">*</span></label><input id="deliveryQuantity" type="number" name="stock_quantity" min="1" max="100" step="1" required value="<?php echo htmlspecialchars((string)$values['quantity'], ENT_QUOTES, 'UTF-8'); ?>"></div>
                    <div class="input-group"><label for="deliveryReference">Reference / Note <span class="required-marker" aria-hidden="true">*</span></label><input id="deliveryReference" name="stock_remarks" maxlength="500" required value="<?php echo htmlspecialchars((string)$values['reference'], ENT_QUOTES, 'UTF-8'); ?>"></div>
                </div>
                <button type="submit" class="btn-primary" <?php echo (!$ready || $assets === []) ? 'disabled' : ''; ?>>Send for Count</button>
            </form>
            <?php if ($assets === []): ?><p>Add an asset first.</p><?php endif; ?>
            <section class="asset-opening-review" aria-labelledby="assetDeliveryListTitle">
                <h2 id="assetDeliveryListTitle">Asset Deliveries</h2>
                <?php if ($deliveries === []): ?><p>No pending deliveries.</p><?php endif; ?>
                <?php foreach ($deliveries as $delivery): ?>
                    <details class="asset-opening-review__item"><summary><?php echo htmlspecialchars((string)$delivery['asset_name'], ENT_QUOTES, 'UTF-8'); ?> — <?php echo $delivery['status'] === 'pending_review' ? 'For review' : ($delivery['status'] === 'recount' ? 'Recount requested' : 'Waiting for count'); ?></summary>
                        <p>Expected: <?php echo (int)$delivery['expected_quantity']; ?><?php if ($delivery['counted_quantity'] !== null): ?> · Counted: <?php echo (int)$delivery['counted_quantity']; ?><?php endif; ?></p>
                        <p>Reference: <?php echo htmlspecialchars((string)$delivery['reference_note'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php if ($delivery['status'] === 'pending_review'): ?>
                            <form method="post" class="asset-opening-review__actions"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="review_asset_delivery"><input type="hidden" name="delivery_id" value="<?php echo (int)$delivery['id']; ?>"><button type="submit" name="decision" value="recount" class="btn-secondary">Request Recount</button><button type="submit" name="decision" value="accept" class="btn-primary">Accept Count</button></form>
                        <?php endif; ?>
                    </details>
                <?php endforeach; ?>
            </section>
        </section>
    </div>
</main>
<?php include __DIR__ . '/../../../layout/footer.php'; ?>
