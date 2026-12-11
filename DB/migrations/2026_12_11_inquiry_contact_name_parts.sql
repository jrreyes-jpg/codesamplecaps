-- Existing client_name values remain unchanged for older inquiries.
ALTER TABLE service_inquiries
    ADD COLUMN contact_first_name VARCHAR(60) NULL,
    ADD COLUMN contact_middle_name VARCHAR(60) NULL,
    ADD COLUMN contact_last_name VARCHAR(60) NULL,
    ADD COLUMN contact_suffix VARCHAR(20) NULL;
