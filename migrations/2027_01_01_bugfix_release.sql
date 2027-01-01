-- ─────────────────────────────────────────────────────────────────────────────
-- Bug-fix release (2027-01-01)
-- Run once in phpMyAdmin (SQL tab) BEFORE uploading the new PHP files.
-- Safe to re-run: every statement checks whether the change already exists.
-- Requires MariaDB 10.0+ (IF NOT EXISTS on columns).
-- ─────────────────────────────────────────────────────────────────────────────

-- 1. Revoked members (Family Management > Revoke access). 0 = revoked: no sign-in, no
--    password reset by email, no notification emails.
--    Members revoked BEFORE this migration stay active (1), because nothing recorded that
--    they were revoked: open Family Management and revoke them once more.
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `is_active` TINYINT(1) NOT NULL DEFAULT 1;

-- 2. Amount that was actually applied to the bank balance, in the bank's own currency, so
--    editing or deleting an entry can reverse exactly that change. Existing rows stay NULL.
ALTER TABLE `expenses`
  ADD COLUMN IF NOT EXISTS `balance_amount` DECIMAL(15,2) DEFAULT NULL;
ALTER TABLE `income`
  ADD COLUMN IF NOT EXISTS `balance_amount` DECIMAL(15,2) DEFAULT NULL;

-- 3. Day of the month a recurring reminder is meant for, so one set for the 31st returns to the
--    31st after a shorter month. Filled by the daily cron job.
ALTER TABLE `reminders`
  ADD COLUMN IF NOT EXISTS `anchor_day` TINYINT UNSIGNED DEFAULT NULL;
