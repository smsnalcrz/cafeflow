-- =====================================================================
-- CafeFlow PostgreSQL Migration: 007_gcash_active_ref_unique.sql
-- Enforces DB-level uniqueness of active GCash reference numbers
-- (status IN ('Pending', 'Completed')) via a partial unique index.
-- =====================================================================

DO $$
DECLARE
  dup_count INTEGER;
BEGIN
  SELECT COUNT(*) INTO dup_count
  FROM (
    SELECT reference_number
      FROM transactions
     WHERE reference_number IS NOT NULL
       AND status IN ('Pending', 'Completed')
     GROUP BY reference_number
    HAVING COUNT(*) > 1
  ) AS dup_refs;

  IF dup_count > 0 THEN
    RAISE EXCEPTION 'Migration 007 aborted: % duplicate active reference_number group(s) exist in transactions.', dup_count;
  END IF;
END $$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_tx_active_ref
  ON transactions (reference_number)
  WHERE reference_number IS NOT NULL AND status IN ('Pending', 'Completed');
