<?php
require_once __DIR__ . '/../../../../config/auth_middleware.php';
require_once __DIR__ . '/../../../../config/database.php';
require_once __DIR__ . '/../../../../config/inquiry_quotation_module.php';
require_once __DIR__ . '/../../../../config/user_notifications.php';
require_once __DIR__ . '/../../../../SHARED/quotation-project-confirm/php/modal.php';

require_role('admin');

function admin_quote_details_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function admin_quote_details_date($value): string
{
    $time = strtotime((string)$value);
    return $time ? date('M d, Y g:i A', $time) : 'Not recorded';
}

function admin_quote_details_status_class(string $status): string
{
    return match ($status) {
        'accepted' => 'is-success',
        'sent' => 'is-active',
        'revision_requested' => 'is-warning',
        'rejected' => 'is-error',
        'approved' => 'is-neutral',
        default => 'is-neutral',
    };
}

$quotationId = (int)($_GET['id'] ?? 0);
$quotation = $quotationId > 0 ? inquiry_quote_fetch_full($conn, $quotationId) : null;
if ($quotation && user_notifications_table_exists($conn)) {
    $readAcceptedStmt = $conn->prepare(
        "UPDATE user_notifications SET read_at = NOW()
         WHERE user_id = ? AND reference_id = ? AND type = 'client_quotation_response'
           AND title = 'Quotation Accepted by Client' AND read_at IS NULL"
    );
    if ($readAcceptedStmt) {
        $adminId = (int)($_SESSION['user_id'] ?? 0);
        $readAcceptedStmt->bind_param('ii', $adminId, $quotationId);
        $readAcceptedStmt->execute();
        $readAcceptedStmt->close();
    }
}
$items = $quotation ? inquiry_quote_fetch_items($conn, $quotationId) : [];
$history = $quotation ? inquiry_quote_fetch_history($conn, $quotationId) : [];
$visibleItems = array_values(array_filter($items, static function (array $item): bool {
    return (float)($item['line_total'] ?? 0) > 0;
}));
$materialsNote = '';
foreach ($items as $quotationItem) {
    if (inquiry_quote_normalize_item_type((string)($quotationItem['item_type'] ?? '')) === 'material'
        && trim((string)($quotationItem['notes'] ?? '')) !== '') {
        $materialsNote = trim((string)$quotationItem['notes']);
        break;
    }
}
$sendCsrfToken = auth_csrf_token('admin_inquiries');
$clientEmail = trim((string)($quotation['email'] ?? ''));
$quotationTotal = (float)($quotation['grand_total'] ?? 0);
$quotationDownPayment = round($quotationTotal * 0.5, 2);
$quotationBalance = round($quotationTotal - $quotationDownPayment, 2);
$statusLabels = [
    'draft' => 'Draft',
    'approved' => 'Draft',
    'sent' => 'Awaiting Client',
    'revision_requested' => 'Revision Requested',
    'accepted' => 'Accepted',
    'rejected' => 'Rejected',
];
$selectedStatus = $quotation
    ? inquiry_quote_normalize_status((string)($quotation['status'] ?? 'draft'))
    : 'draft';
$projectId = (int)($quotation['project_id'] ?? 0);
$projectStatus = '';
if ($projectId > 0) {
    $projectStatusStmt = $conn->prepare('SELECT status FROM projects WHERE id = ? AND deleted_at IS NULL LIMIT 1');
    if ($projectStatusStmt) {
        $projectStatusStmt->bind_param('i', $projectId);
        $projectStatusStmt->execute();
        $projectStatus = strtolower(trim((string)(($projectStatusStmt->get_result()->fetch_assoc() ?: [])['status'] ?? '')));
    }
}
$lastHistoryStatus = $history
    ? inquiry_quote_normalize_status((string)($history[count($history) - 1]['to_status'] ?? 'draft'))
    : '';
$quotationNumber = trim((string)($quotation['quotation_no'] ?? ''));
$quotationNumberLabel = $quotationNumber === '' || inquiry_quote_is_system_placeholder_number($quotationNumber)
    ? 'Quotation number not assigned'
    : $quotationNumber;
$hasOfficialQuotationNumber = $quotationNumber !== '' && !inquiry_quote_is_system_placeholder_number($quotationNumber);
$canSendQuotation = in_array($selectedStatus, ['draft', 'approved'], true)
    && $clientEmail !== ''
    && $hasOfficialQuotationNumber;
$quotationReturnUrl = '/codesamplecaps/ADMIN/sidebar/quotations/php/quotation_details.php?id=' . $quotationId;
$openInquiryUrl = '/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?' . http_build_query([
    'details' => (int)($quotation['inquiry_id'] ?? 0),
    'tab' => 'inspection',
    'return_url' => $quotationReturnUrl,
]);
$siteLocationParts = array_values(array_filter([
    trim((string)($quotation['site_address'] ?? '')),
    trim((string)($quotation['barangay'] ?? '')),
    trim((string)($quotation['city_municipality'] ?? '')),
    trim((string)($quotation['province'] ?? '')),
], static fn(string $part): bool => $part !== ''));
$siteLocation = $siteLocationParts ? implode(', ', $siteLocationParts) : 'Not provided';
$sentDate = !empty($quotation['sent_at'])
    ? admin_quote_details_date($quotation['sent_at'])
    : 'Not sent';

$adminPageTitle = 'Quotation Details - Edge Automation';
$adminCssFiles = [
    '/codesamplecaps/ADMIN/common/css/admin-common.css?v=20261112-1',
    '/codesamplecaps/SHARED/action-loading/css/action-loading.css?v=20261103-3',
    '/codesamplecaps/SHARED/quotation-project-confirm/css/modal.css?v=20261123-1',
    '/codesamplecaps/ADMIN/sidebar/quotations/css/quotations.css?v=20261123-2',
];
$adminJsFiles = [
    '/codesamplecaps/ADMIN/common/js/admin-common.js',
    '/codesamplecaps/SHARED/action-loading/js/action-loading.js?v=20261103-2',
    '/codesamplecaps/SHARED/quotation-project-confirm/js/modal.js?v=20261123-1',
    '/codesamplecaps/ADMIN/sidebar/quotations/js/quotation-details.js?v=20261123-1',
];

include __DIR__ . '/../../../layout/header.php';
include __DIR__ . '/../../../admin_sidebar.php';
?>
<main class="main-content admin-dashboard-content shared-page-surface">
    <div class="admin-quotation-page admin-quotation-details-page">
        <nav class="admin-quotation-back-row" aria-label="Quotation navigation">
            <a class="admin-quotation-back shared-back-button" href="/codesamplecaps/ADMIN/sidebar/quotations/php/quotations.php">&larr; Back to Quotations</a>
        </nav>

        <?php if (!$quotation): ?>
            <section class="admin-quotation-detail admin-flat-panel">
                <div class="admin-quotation-empty">
                    <h1>Quotation not found</h1>
                    <p>The quotation may have been removed or is not available.</p>
                </div>
            </section>
        <?php else: ?>
            <section class="admin-quotation-detail admin-flat-panel" data-quotation-live-status data-quotation-id="<?php echo $quotationId; ?>" data-current-status="<?php echo admin_quote_details_e($selectedStatus); ?>" data-current-updated-at="<?php echo admin_quote_details_e($quotation['updated_at'] ?? ''); ?>">
                <div class="admin-quotation-detail-head">
                    <div>
                        <h1><?php echo admin_quote_details_e($quotation['client_name'] ?? 'Client'); ?></h1>
                        <p class="admin-quotation-inquiry-reference">INQ-<?php echo str_pad((string)(int)($quotation['inquiry_id'] ?? 0), 6, '0', STR_PAD_LEFT); ?></p>
                    </div>
                    <div class="admin-quotation-detail-status">
                        <span class="quote-status <?php echo admin_quote_details_status_class($selectedStatus); ?>" data-quotation-status-badge><?php echo admin_quote_details_e($statusLabels[$selectedStatus] ?? inquiry_quote_status_label($selectedStatus)); ?></span>
                        <p class="admin-quotation-kicker">Quotation No. <?php echo admin_quote_details_e($quotationNumberLabel); ?></p>
                    </div>
                </div>

                <div class="shared-info-grid">
                    <article class="shared-info-card"><span class="shared-info-label">Client</span><strong><?php echo admin_quote_details_e($quotation['client_name'] ?? 'Client'); ?></strong></article>
                    <article class="shared-info-card"><span class="shared-info-label">Service</span><strong><?php echo admin_quote_details_e($quotation['service_category'] ?? 'Not provided'); ?></strong></article>
                    <article class="shared-info-card"><span class="shared-info-label">Location</span><strong><?php echo admin_quote_details_e($siteLocation); ?></strong></article>
                </div>

                <div class="admin-quotation-revision-note" data-quotation-revision-note <?php echo $selectedStatus === 'revision_requested' && trim((string)($quotation['client_decision_note'] ?? '')) !== '' ? '' : 'hidden'; ?>>
                    <strong>Client revision request</strong>
                    <p data-quotation-revision-note-text><?php echo admin_quote_details_e($quotation['client_decision_note'] ?? ''); ?></p>
                </div>

                <?php if ($selectedStatus === 'rejected' && trim((string)($quotation['client_decision_note'] ?? '')) !== ''): ?>
                    <div class="admin-quotation-revision-note is-rejected" id="clientDecisionNote">
                        <strong>Client rejection reason</strong>
                        <p><?php echo nl2br(admin_quote_details_e($quotation['client_decision_note'])); ?></p>
                    </div>
                <?php endif; ?>

                <div class="admin-quotation-section">
                    <h2>Quotation Items</h2>
                    <?php if ($materialsNote !== ''): ?>
                        <p class="admin-quotation-materials-note"><strong>Materials Note:</strong> <?php echo admin_quote_details_e($materialsNote); ?></p>
                    <?php endif; ?>
                    <div class="admin-quotation-table-wrap">
                        <table>
                            <thead><tr><th>Item</th><th>Qty</th><th>Unit</th><th>Unit Cost</th><th>Line Total</th></tr></thead>
                            <tbody>
                            <?php if (!$visibleItems): ?><tr><td colspan="5">No charged quotation items.</td></tr><?php endif; ?>
                            <?php foreach ($visibleItems as $item): ?>
                                <tr>
                                    <td data-label="Item">
                                        <strong><?php echo admin_quote_details_e($item['item_name'] ?? 'Item'); ?></strong>
                                        <small><?php echo admin_quote_details_e(inquiry_quote_item_type_label((string)($item['item_type'] ?? ''))); ?></small>
                                        <?php if (inquiry_quote_normalize_item_type((string)($item['item_type'] ?? '')) !== 'material' && trim((string)($item['notes'] ?? '')) !== ''): ?><small>Note: <?php echo admin_quote_details_e($item['notes']); ?></small><?php endif; ?>
                                    </td>
                                    <td data-label="Qty"><?php echo admin_quote_details_e($item['quantity'] ?? 0); ?></td>
                                    <td data-label="Unit"><?php echo admin_quote_details_e($item['unit'] ?? 'unit'); ?></td>
                                    <td data-label="Unit Cost"><?php echo admin_quote_details_e(inquiry_quote_format_money((float)($item['unit_cost'] ?? 0))); ?></td>
                                    <td data-label="Line Total"><?php echo admin_quote_details_e(inquiry_quote_format_money((float)($item['line_total'] ?? 0))); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="admin-quotation-totals">
                        <p><span>Subtotal</span><strong><?php echo admin_quote_details_e(inquiry_quote_format_money((float)($quotation['subtotal'] ?? 0))); ?></strong></p>
                        <p><span>Markup (<?php echo admin_quote_details_e(number_format((float)($quotation['profit_margin_percent'] ?? 0), 2)); ?>%)</span><strong><?php echo admin_quote_details_e(inquiry_quote_format_money((float)($quotation['profit_amount'] ?? 0))); ?></strong></p>
                        <p class="is-total"><span>Grand Total</span><strong><?php echo admin_quote_details_e(inquiry_quote_format_money((float)($quotation['grand_total'] ?? 0))); ?></strong></p>
                        <p><span>50% Down Payment</span><strong><?php echo admin_quote_details_e(inquiry_quote_format_money($quotationDownPayment)); ?></strong></p>
                        <p><span>Remaining Balance</span><strong><?php echo admin_quote_details_e(inquiry_quote_format_money($quotationBalance)); ?></strong></p>
                    </div>
                </div>

                <div class="admin-quotation-actions">
                    <?php if (in_array($selectedStatus, ['draft', 'approved'], true)): ?>
                        <a class="<?php echo $canSendQuotation ? 'button-secondary' : 'button-primary'; ?>" href="/codesamplecaps/ADMIN/sidebar/inquiries/php/create_quotation.php?edit_id=<?php echo $quotationId; ?>" data-quotation-edit-draft>Edit Quotation</a>
                    <?php endif; ?>
                    <a class="button-primary" data-quotation-revise-action href="/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php?open=inquiryModal<?php echo (int)$quotation['inquiry_id']; ?>&amp;tab=quotation" <?php echo $selectedStatus === 'revision_requested' ? '' : 'hidden'; ?>>Revise Quotation</a>
                    <a class="button-secondary" href="/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiry_quotation_pdf.php?id=<?php echo $quotationId; ?>">Preview Quotation</a>
                    <button type="button" class="button-secondary" data-quotation-history-open>View History</button>
                    <a class="button-secondary" href="<?php echo admin_quote_details_e($openInquiryUrl); ?>">View Inquiry</a>
                    <?php if ($canSendQuotation): ?>
                        <form method="POST" action="/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php" class="admin-quotation-send-form" data-quotation-send-form>
                            <input type="hidden" name="csrf_token" value="<?php echo admin_quote_details_e($sendCsrfToken); ?>">
                            <input type="hidden" name="action" value="send_quotation_to_client">
                            <input type="hidden" name="inquiry_id" value="<?php echo (int)$quotation['inquiry_id']; ?>">
                            <input type="hidden" name="draft_id" value="<?php echo $quotationId; ?>">
                            <button type="submit" class="button-primary">Send to Client</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($projectId <= 0): ?>
                        <form method="POST" action="/codesamplecaps/ADMIN/sidebar/inquiries/php/inquiries.php" class="admin-quotation-project-form" data-quotation-create-project <?php echo $selectedStatus === 'accepted' ? '' : 'hidden'; ?>>
                            <input type="hidden" name="csrf_token" value="<?php echo admin_quote_details_e($sendCsrfToken); ?>">
                            <input type="hidden" name="action" value="prepare_project_from_quote">
                            <input type="hidden" name="inquiry_id" value="<?php echo (int)$quotation['inquiry_id']; ?>">
                            <input type="hidden" name="draft_id" value="<?php echo $quotationId; ?>">
                            <button type="submit" class="button-primary">Create Project</button>
                        </form>
                    <?php elseif ($projectId > 0): ?>
                        <a class="button-primary admin-quotation-project-action" href="/codesamplecaps/ADMIN/sidebar/projects/php/project_details.php?id=<?php echo $projectId; ?>"><?php echo $projectStatus === 'draft' ? 'Continue Project Draft' : 'View Project'; ?></a>
                    <?php endif; ?>
                </div>

                <div class="admin-quotation-history-modal" data-quotation-history-modal hidden>
                    <div class="admin-quotation-history-modal__backdrop" data-quotation-history-close></div>
                    <section class="admin-quotation-history-modal__card" role="dialog" aria-modal="true" aria-labelledby="quotationHistoryTitle">
                        <div class="admin-quotation-history-modal__head">
                            <h2 id="quotationHistoryTitle">Status History</h2>
                            <button type="button" class="admin-quotation-history-modal__close" data-quotation-history-close aria-label="Close status history">&times;</button>
                        </div>
                        <div class="admin-quotation-history" data-quotation-status-history>
                        <?php if (!$history && $selectedStatus === 'draft'): ?><p>No status history yet.</p><?php endif; ?>
                        <?php foreach ($history as $entry): ?>
                            <?php
                            $entry['status'] = $entry['to_status'] ?? 'draft';
                            $historyLabel = inquiry_quote_normalize_status((string)$entry['status']) === 'draft' && empty($entry['from_status'])
                                ? 'Draft Created'
                                : inquiry_quote_status_label((string)$entry['status']);
                            ?>
                            <article>
                                <span class="history-dot" aria-hidden="true"></span>
                                <div><strong><?php echo admin_quote_details_e($historyLabel); ?></strong><p><?php echo admin_quote_details_e($entry['full_name'] ?? 'System'); ?> - <?php echo admin_quote_details_e(admin_quote_details_date($entry['created_at'] ?? '')); ?></p></div>
                            </article>
                        <?php endforeach; ?>
                        <?php if ($selectedStatus !== 'draft' && $lastHistoryStatus !== $selectedStatus): ?>
                            <article>
                                <span class="history-dot" aria-hidden="true"></span>
                                <div><strong><?php echo admin_quote_details_e($statusLabels[$selectedStatus] ?? inquiry_quote_status_label($selectedStatus)); ?></strong><p>Current quotation status</p></div>
                            </article>
                        <?php endif; ?>
                        </div>
                    </section>
                </div>
            </section>

            <div class="admin-quotation-send-modal" data-quotation-send-modal hidden>
                <div class="admin-quotation-send-modal__backdrop admin-modal-backdrop" data-quotation-send-cancel></div>
                <section class="admin-quotation-send-modal__card" role="dialog" aria-modal="true" aria-labelledby="quotationSendTitle">
                    <h2 id="quotationSendTitle">Send quotation to client?</h2>
                    <p>Review the saved quotation before sending it by email.</p>
                    <dl>
                        <div><dt>Client</dt><dd><?php echo admin_quote_details_e($quotation['client_name'] ?? 'Client'); ?></dd></div>
                        <div><dt>Email</dt><dd><?php echo admin_quote_details_e($clientEmail); ?></dd></div>
                        <div><dt>Total</dt><dd><?php echo admin_quote_details_e(inquiry_quote_format_money((float)($quotation['grand_total'] ?? 0))); ?></dd></div>
                    </dl>
                    <div class="admin-quotation-send-modal__actions">
                        <button type="button" class="button-secondary" data-quotation-send-cancel>Cancel</button>
                        <button type="button" class="button-primary" data-quotation-send-confirm>Send Quotation</button>
                    </div>
                </section>
            </div>

        <?php endif; ?>
    </div>
</main>
<?php render_quotation_project_confirm_modal(); ?>
<?php include __DIR__ . '/../../../layout/footer.php'; ?>
