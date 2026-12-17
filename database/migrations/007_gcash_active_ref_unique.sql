-- =====================================================================
-- CafeFlow Database Migration: 007_gcash_active_ref_unique.sql
-- Enforces DB-level uniqueness of active GCash reference numbers
-- (status IN ('Pending', 'Completed')) via a PERSISTENT generated column
-- compatible with MariaDB 10.2+ / 10.4+, while permitting reuse once
-- Cancelled or Voided and allowing unlimited NULL Cash rows.
-- Fails cleanly with ER_DUP_ENTRY (1062) if duplicate active references exist.
-- =====================================================================

ALTER TABLE transactions
  ADD COLUMN IF NOT EXISTS active_ref_key VARCHAR(100)
    AS (CASE WHEN status IN ('Pending','Completed') THEN reference_number ELSE NULL END) PERSISTENT AFTER idempotency_key,
  ADD UNIQUE INDEX IF NOT EXISTS uq_tx_active_ref (active_ref_key);
