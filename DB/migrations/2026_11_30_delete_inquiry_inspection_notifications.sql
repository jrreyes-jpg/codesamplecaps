-- I-backup muna ang database at tingnan ang existing triggers bago patakbuhin.
-- DELETE lang ito; hindi tumatakbo ang triggers sa TRUNCATE.
DELIMITER $$

CREATE TRIGGER trg_delete_inspection_notifications
BEFORE DELETE ON site_inspections
FOR EACH ROW
BEGIN
    DELETE FROM user_notifications
    WHERE reference_id = OLD.id
      AND type IN (
          'site_inspection_assignment',
          'site_inspection_schedule_updated',
          'client_inspection_reschedule_requested',
          'engineer_inspection_reschedule_requested',
          'engineer_reschedule_approved',
          'inspection_returned_for_revision',
          'inspection_costing_approved',
          'engineer_inspection_report_submitted'
      );
END$$

CREATE TRIGGER trg_delete_inquiry_notifications
BEFORE DELETE ON service_inquiries
FOR EACH ROW
BEGIN
    DELETE FROM user_notifications
    WHERE (type = 'client_inquiry_review' AND reference_id = OLD.id)
       OR (type = 'client_quotation_response' AND reference_id IN (
           SELECT id FROM inquiry_quotation_drafts WHERE inquiry_id = OLD.id
       ))
       OR (type IN (
           'site_inspection_assignment',
           'site_inspection_schedule_updated',
           'client_inspection_reschedule_requested',
           'engineer_inspection_reschedule_requested',
           'engineer_reschedule_approved',
           'inspection_returned_for_revision',
           'inspection_costing_approved',
           'engineer_inspection_report_submitted'
       ) AND reference_id IN (
           SELECT id FROM site_inspections WHERE inquiry_id = OLD.id
       ));
END$$

DELIMITER ;
