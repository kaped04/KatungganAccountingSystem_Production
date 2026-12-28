-- Remove Record Supplier Payment, Short Close Purchase Orders, and Guest Deposit Refund.
-- Feature-specific historical rows are copied into audit_log before their storage is removed.

INSERT INTO audit_log (user_id, actor, action, entity, record_id, details)
SELECT
    NULL,
    'Feature removal migration',
    'Archive removed supplier payment record',
    'supplier_payments',
    sp.id,
    JSON_OBJECT(
        'invoice_id', sp.invoice_id,
        'receipt_id', sp.receipt_id,
        'payment_reference', sp.payment_reference,
        'payment_date', sp.payment_date,
        'amount', sp.amount,
        'payment_method', sp.payment_method,
        'payment_key', sp.payment_key,
        'remarks', sp.remarks,
        'recorded_by', sp.recorded_by,
        'created_at', sp.created_at
    )
FROM supplier_payments sp;

INSERT INTO audit_log (user_id, actor, action, entity, record_id, details)
SELECT
    NULL,
    'Feature removal migration',
    'Archive removed purchase order short-close fields',
    'purchase_orders',
    po.id,
    JSON_OBJECT('po_number', po.po_number, 'closed_by', po.closed_by, 'closed_at', po.closed_at, 'close_reason', po.close_reason)
FROM purchase_orders po
WHERE po.closed_by IS NOT NULL OR po.closed_at IS NOT NULL OR po.close_reason IS NOT NULL;

INSERT INTO audit_log (user_id, actor, action, entity, record_id, details)
SELECT
    NULL,
    'Feature removal migration',
    'Archive removed guest deposit refund fields',
    'guest_deposits',
    gd.id,
    JSON_OBJECT(
        'deposit_number', gd.deposit_number,
        'legacy_status', gd.status,
        'refund_status', gd.refund_status,
        'refund_exception_category', gd.refund_exception_category,
        'refund_requested_amount', gd.refund_requested_amount,
        'refund_approved_amount', gd.refund_approved_amount,
        'refund_actual_amount', gd.refund_actual_amount,
        'refund_reason', gd.refund_reason,
        'refund_supporting_notes', gd.refund_supporting_notes,
        'refund_requested_by', gd.refund_requested_by,
        'refund_requested_at', gd.refund_requested_at,
        'refund_reviewed_by', gd.refund_reviewed_by,
        'refund_reviewed_at', gd.refund_reviewed_at,
        'refund_review_notes', gd.refund_review_notes,
        'refund_paid_at', gd.refund_paid_at,
        'refund_paid_by', gd.refund_paid_by,
        'refund_payment_method', gd.refund_payment_method,
        'refund_payment_reference', gd.refund_payment_reference
    )
FROM guest_deposits gd
WHERE gd.status IN ('Refunded', 'Partially Refunded')
   OR gd.refund_status <> 'No Refund Requested'
   OR gd.refund_exception_category IS NOT NULL
   OR gd.refund_requested_amount <> 0
   OR gd.refund_approved_amount <> 0
   OR gd.refund_actual_amount <> 0
   OR gd.refund_reason IS NOT NULL
   OR gd.refund_supporting_notes IS NOT NULL
   OR gd.refund_requested_by IS NOT NULL
   OR gd.refund_requested_at IS NOT NULL
   OR gd.refund_reviewed_by IS NOT NULL
   OR gd.refund_reviewed_at IS NOT NULL
   OR gd.refund_review_notes IS NOT NULL
   OR gd.refund_paid_at IS NOT NULL
   OR gd.refund_paid_by IS NOT NULL
   OR gd.refund_payment_method IS NOT NULL
   OR gd.refund_payment_reference IS NOT NULL;

DELETE FROM app_user_permissions WHERE permission_name = 'approve_refund';
DELETE FROM app_user_permissions WHERE module_name = 'Guest Deposits' AND permission_name = 'record_payment';
DELETE FROM app_role_permissions WHERE permission_name = 'approve_refund';
DELETE FROM app_role_permissions WHERE module_name = 'Guest Deposits' AND permission_name = 'record_payment';
DELETE FROM app_user_permissions WHERE module_name = 'Purchase & Payables' AND permission_name = 'record_payment';
DELETE FROM app_role_permissions WHERE module_name = 'Purchase & Payables' AND permission_name = 'record_payment';
DELETE FROM accounting_category_mappings WHERE module_name = 'Guest Deposits' AND transaction_category = 'Deposit Refund';
DELETE FROM accounting_category_mappings WHERE module_name = 'Purchases' AND transaction_category = 'Supplier Payment';

DROP TABLE supplier_payments;

ALTER TABLE purchase_orders
    DROP COLUMN closed_by,
    DROP COLUMN closed_at,
    DROP COLUMN close_reason;

ALTER TABLE guest_deposits
    MODIFY status varchar(40) NOT NULL DEFAULT 'Active Deposit',
    DROP INDEX idx_gd_refund_status,
    DROP COLUMN refund_status,
    DROP COLUMN refund_exception_category,
    DROP COLUMN refund_requested_amount,
    DROP COLUMN refund_approved_amount,
    DROP COLUMN refund_actual_amount,
    DROP COLUMN refund_reason,
    DROP COLUMN refund_supporting_notes,
    DROP COLUMN refund_requested_by,
    DROP COLUMN refund_requested_at,
    DROP COLUMN refund_reviewed_by,
    DROP COLUMN refund_reviewed_at,
    DROP COLUMN refund_review_notes,
    DROP COLUMN refund_paid_at,
    DROP COLUMN refund_paid_by,
    DROP COLUMN refund_payment_method,
    DROP COLUMN refund_payment_reference;

ALTER TABLE app_role_permissions
    MODIFY permission_name enum('view','add','edit','delete','export','submit','check','return','stock_in','stock_out','receive_delivery','manage_users','manage_permissions','manage_accounts','manage_mappings','post','reverse','record_payment','void','adjust_stock','manage_catalog','view_audit_log','approve_excess_delivery','reset_liza_password','reset_password','deactivate','save_and_quit','manage_maintenance','manage_security_pin_recovery','manage_backup_retention','manage_backup_storage','view_system_diagnostics','view_error_logs') NOT NULL;
