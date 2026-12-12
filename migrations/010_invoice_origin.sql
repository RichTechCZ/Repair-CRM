ALTER TABLE invoices ADD COLUMN auto_created TINYINT(1) NULL;
UPDATE invoices SET auto_created = CASE
    WHEN BINARY notes = CONCAT('Auto-created from order #', order_id) THEN 1 ELSE 0 END
    WHERE auto_created IS NULL;
ALTER TABLE invoices MODIFY auto_created TINYINT(1) NOT NULL DEFAULT 0;
