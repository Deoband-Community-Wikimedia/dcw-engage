-- Allow the "Info Requested" status on reimbursement claims.

ALTER TABLE reimbursement_requests
  MODIFY status ENUM(
    'Submitted',
    'Under Review',
    'Rejected',
    'Approved for Payment',
    'Paid',
    'Payment Failed',
    'Discarded',
    'Info Requested'
  ) NOT NULL DEFAULT 'Submitted';
