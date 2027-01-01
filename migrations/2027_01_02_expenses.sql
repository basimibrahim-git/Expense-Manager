-- ─────────────────────────────────────────────────────────────────────────────
-- Expenses release (2027-01-02): subscription billing cycle and refunds.
-- Run once in phpMyAdmin (SQL tab). The new PHP files also work before it has been run:
-- the billing cycle and refund features stay hidden until then.
-- Safe to re-run: every statement checks whether the change already exists.
-- Requires 2027_01_01_bugfix_release.sql to have been run first, and MariaDB 10.0+.
-- ─────────────────────────────────────────────────────────────────────────────

-- 1. How often a subscription is charged: weekly, monthly, quarterly or yearly.
--    Existing subscriptions become monthly, which is how they were treated until now.
ALTER TABLE `expenses`
  ADD COLUMN IF NOT EXISTS `billing_cycle` VARCHAR(10) NOT NULL DEFAULT 'monthly';

-- 2. Refunds: a refund is an expense row with a negative amount that points to the expense it
--    refunds. No foreign key on purpose: the archive script may move the original away while a
--    newer refund stays; the app itself refuses to delete an expense that still has refunds.
ALTER TABLE `expenses`
  ADD COLUMN IF NOT EXISTS `refund_of_expense_id` INT(11) DEFAULT NULL;
ALTER TABLE `expenses`
  ADD INDEX IF NOT EXISTS `idx_expenses_refund_of` (`tenant_id`, `refund_of_expense_id`);
