-- Apply once before using the inquiry close email flow.
ALTER TABLE service_inquiries
    ADD COLUMN close_email_status VARCHAR(20) NULL DEFAULT NULL AFTER archive_reason;

-- Rollback (only when no longer needed):
-- ALTER TABLE service_inquiries DROP COLUMN close_email_status;
