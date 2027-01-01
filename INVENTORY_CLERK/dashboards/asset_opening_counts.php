<?php
require_once __DIR__ . '/../includes/stock_helpers.php';
require_once __DIR__ . '/../includes/page_shell.php';
require_once __DIR__ . '/../../config/asset_opening_count.php';
require_once __DIR__ . '/../../config/asset_delivery.php';

$csrfToken = auth_csrf_token('asset_opening_count');
$flashKey = 'asset_opening_count_flash';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!auth_is_valid_csrf($_POST['csrf_token'] ?? null, 'asset_opening_count')) throw new RuntimeException('Security check failed.');
        if (($_POST['action'] ?? '') === 'delivery_count') {
            if (!asset_delivery_ready($conn)) throw new RuntimeException('Asset delivery setup is not ready.');
            asset_delivery_count($conn, (int)($_POST['delivery_id'] ?? 0), $_POST['counted'] ?? '', (int)($_SESSION['user_id'] ?? 0));
        } else {
            if (!asset_opening_count_ready($conn)) throw new RuntimeException('Asset opening count setup is not ready.');
            asset_opening_count_submit($conn, (int)($_POST['count_id'] ?? 0), $_POST['available'] ?? '', $_POST['maintenance'] ?? '', (int)($_SESSION['user_id'] ?? 0));
        }
        $_SESSION[$flashKey] = ['type' => 'success', 'message' => 'Count sent to Admin.'];
    } catch (Throwable $exception) {
        $_SESSION[$flashKey] = ['type' => 'error', 'message' => $exception->getMessage()];
    }
    header('Location: /codesamplecaps/INVENTORY_CLERK/dashboards/asset_opening_counts.php');
    exit;
}

$flash = $_SESSION[$flashKey] ?? null;
unset($_SESSION[$flashKey]);
$ready = asset_opening_count_ready($conn);
$counts = [];
$deliveries = [];
if (asset_delivery_ready($conn)) {
    $result = $conn->query("SELECT d.id, d.status, a.asset_name FROM asset_deliveries d JOIN inventory i ON i.id = d.inventory_id JOIN assets a ON a.id = i.asset_id WHERE d.status IN ('pending_count', 'recount') AND a.deleted_at IS NULL ORDER BY d.id ASC");
    if ($result instanceof mysqli_result) $deliveries = $result->fetch_all(MYSQLI_ASSOC);
}
if ($ready) {
    $result = $conn->query("SELECT c.id, c.status, a.asset_name FROM asset_opening_counts c JOIN inventory i ON i.id = c.inventory_id JOIN assets a ON a.id = i.asset_id WHERE c.status IN ('pending_count', 'recount') AND a.deleted_at IS NULL ORDER BY c.id ASC");
    if ($result instanceof mysqli_result) $counts = $result->fetch_all(MYSQLI_ASSOC);
}

inventory_clerk_render_page('Asset Counts', function () use ($flash, $ready, $counts, $deliveries, $csrfToken): void {
?>
<div class="shared-page-container delivery-verification-page">
    <section class="shared-flat-panel delivery-verification-panel">
        <h1 class="section-title-inline">Asset Counts</h1>
        <p>Count assets at the company. Do not include items still at a project.</p>
        <?php if ($flash): ?>
            <div class="alert alert-<?php echo $flash['type'] === 'success' ? 'success' : 'error'; ?>" role="status"><?php echo htmlspecialchars((string)$flash['message'], ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <h2>Delivery Counts</h2>
        <?php if ($deliveries === []): ?>
            <div class="table-empty-state">No deliveries to count.</div>
        <?php else: ?>
            <div class="table-responsive"><table class="data-table delivery-verification-table"><thead><tr><th>Asset</th><th>Actual Count</th><th>Action</th></tr></thead><tbody>
            <?php foreach ($deliveries as $delivery): $id = (int)$delivery['id']; $formId = 'asset_delivery_' . $id; ?>
                <tr><td data-label="Asset"><?php echo htmlspecialchars((string)$delivery['asset_name'], ENT_QUOTES, 'UTF-8'); ?><?php if ($delivery['status'] === 'recount'): ?> <small>Recount</small><?php endif; ?></td>
                    <td data-label="Actual Count"><label class="sr-only" for="delivery_count_<?php echo $id; ?>">Actual count</label><input class="delivery-verification-input" id="delivery_count_<?php echo $id; ?>" form="<?php echo $formId; ?>" name="counted" type="number" min="0" max="100" step="1" required></td>
                    <td data-label="Action"><form id="<?php echo $formId; ?>" method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="action" value="delivery_count"><input type="hidden" name="delivery_id" value="<?php echo $id; ?>"><button type="submit" class="btn-primary">Submit Count</button></form></td></tr>
            <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
        <h2>Opening Counts</h2>
        <?php if (!$ready): ?>
            <div class="alert alert-error">Asset opening count setup is not ready. Contact Admin.</div>
        <?php elseif ($counts === []): ?>
            <div class="table-empty-state">No asset counts to do.</div>
        <?php else: ?>
            <div class="table-responsive"><table class="data-table delivery-verification-table">
                <thead><tr><th>Asset</th><th>Available</th><th>Maintenance</th><th>Action</th></tr></thead><tbody>
                <?php foreach ($counts as $count): $id = (int)$count['id']; $formId = 'asset_count_' . $id; ?>
                    <tr>
                        <td data-label="Asset"><?php echo htmlspecialchars((string)$count['asset_name'], ENT_QUOTES, 'UTF-8'); ?><?php if ($count['status'] === 'recount'): ?> <small>Recount</small><?php endif; ?></td>
                        <td data-label="Available"><label class="sr-only" for="available_<?php echo $id; ?>">Available count</label><input class="delivery-verification-input" id="available_<?php echo $id; ?>" form="<?php echo $formId; ?>" name="available" type="number" min="0" max="100" step="1" required></td>
                        <td data-label="Maintenance"><label class="sr-only" for="maintenance_<?php echo $id; ?>">Maintenance count</label><input class="delivery-verification-input" id="maintenance_<?php echo $id; ?>" form="<?php echo $formId; ?>" name="maintenance" type="number" min="0" max="100" step="1" required></td>
                        <td data-label="Action"><form id="<?php echo $formId; ?>" method="post"><input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="count_id" value="<?php echo $id; ?>"><button type="submit" class="btn-primary">Submit Count</button></form></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
        <?php endif; ?>
    </section>
</div>
<?php
}, ['/codesamplecaps/SHARED/admin_ui/css/surfaces.css', '/codesamplecaps/INVENTORY_CLERK/css/delivery_verification.css'], 'shared-page-surface');
