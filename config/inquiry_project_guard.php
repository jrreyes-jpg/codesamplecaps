<?php

// Tawagin habang may active transaction para hindi magsabay ang close at project creation.
function inquiry_project_lock_active_inquiry(mysqli $conn, int $quotationId): void
{
    $quote = $conn->prepare('SELECT inquiry_id FROM inquiry_quotation_drafts WHERE id = ? LIMIT 1');
    if (!$quote) throw new RuntimeException('Unable to check the inquiry.');
    $quote->bind_param('i', $quotationId);
    $quote->execute();
    $inquiryId = (int)($quote->get_result()->fetch_assoc()['inquiry_id'] ?? 0);
    $quote->close();
    if ($inquiryId <= 0) throw new RuntimeException('Inquiry not found for this quotation.');

    $inquiry = $conn->prepare('SELECT archived_at FROM service_inquiries WHERE id = ? FOR UPDATE');
    if (!$inquiry) throw new RuntimeException('Unable to check the inquiry.');
    $inquiry->bind_param('i', $inquiryId);
    $inquiry->execute();
    $row = $inquiry->get_result()->fetch_assoc();
    $inquiry->close();
    if (!$row || !empty($row['archived_at'])) {
        throw new RuntimeException('This inquiry is closed. Restore it before creating a project.');
    }
}
