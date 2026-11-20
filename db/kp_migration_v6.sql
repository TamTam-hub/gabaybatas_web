-- ============================================================
-- GabayBatas — Migration v6: settlement carried out at signing, "comply by" date
-- ADDITIVE ONLY; safe to re-run.
-- ============================================================

-- Date agreed by the parties for carrying out the terms (within the 6 months of LGC Sec. 417).
ALTER TABLE kp_settlements ADD COLUMN IF NOT EXISTS comply_by DATE DEFAULT NULL AFTER repudiation_deadline;

-- 1 when the terms were carried out when the settlement was signed; the case is closed that day.
ALTER TABLE kp_settlements ADD COLUMN IF NOT EXISTS complied_at_signing TINYINT(1) NOT NULL DEFAULT 0 AFTER comply_by;
