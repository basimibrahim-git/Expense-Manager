-- ─────────────────────────────────────────────────────────────────────────────
-- Loans release (2027-01-02): instalment plans and part repayments on lending.
-- Run once in phpMyAdmin (SQL tab). Requires 2027_01_01_bugfix_release.sql first
-- (expenses.balance_amount) and 2026_10_05_feature_release.sql (notification_log).
-- Until it is run the app keeps working, without these two features.
-- Safe to re-run. No existing row is changed.
-- ─────────────────────────────────────────────────────────────────────────────

-- ─────────────────────────────────────────────────────────────────────────────
-- Instalment plans (car loan, card instalment plan, personal loan). Amounts in AED.
-- Instalments 1 to installment_count are monthly from first_due_date; the last one
-- is total_amount minus all the others. Instalments up to paid_before were paid
-- before the plan was entered and have no payment row.
-- default_card_id / default_bank_id only preselect the payment source: they are checked
-- against the family's cards and banks on every use, so a deleted one is simply ignored.
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `installment_plans` (
  `id`                 INT(11)       NOT NULL AUTO_INCREMENT,
  `tenant_id`          INT(11)       NOT NULL,
  `name`               VARCHAR(100)  NOT NULL,
  `plan_type`          ENUM('loan','card','other') NOT NULL DEFAULT 'loan',
  `total_amount`       DECIMAL(15,2) NOT NULL,
  `installment_count`  INT(11)       NOT NULL,
  `installment_amount` DECIMAL(15,2) NOT NULL,
  `first_due_date`     DATE          NOT NULL,
  `paid_before`        INT(11)       NOT NULL DEFAULT 0,
  `category`           VARCHAR(50)   NOT NULL DEFAULT 'Other',
  `default_card_id`    INT(11)       DEFAULT NULL,
  `default_bank_id`    INT(11)       DEFAULT NULL,
  `reminder_enabled`   TINYINT(1)    NOT NULL DEFAULT 1,
  `status`             ENUM('active','closed') NOT NULL DEFAULT 'active',
  `created_by`         INT(11)       DEFAULT NULL,
  `created_at`         TIMESTAMP     NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_installment_plans_tenant` (`tenant_id`, `status`),
  CONSTRAINT `installment_plans_ibfk_1` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per paid instalment. Deleting the expense removes the row, which makes the
-- instalment unpaid again. uniq_installment_no stops a double submission from paying twice.
CREATE TABLE IF NOT EXISTS `installment_payments` (
  `id`             INT(11)       NOT NULL AUTO_INCREMENT,
  `tenant_id`      INT(11)       NOT NULL,
  `plan_id`        INT(11)       NOT NULL,
  `installment_no` INT(11)       NOT NULL,
  `amount`         DECIMAL(15,2) NOT NULL,
  `expense_id`     INT(11)       NOT NULL,
  `created_by`     INT(11)       DEFAULT NULL,
  `created_at`     TIMESTAMP     NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_installment_no` (`plan_id`, `installment_no`),
  UNIQUE KEY `uniq_installment_expense` (`expense_id`),
  KEY `idx_installment_payments_tenant` (`tenant_id`, `plan_id`),
  CONSTRAINT `installment_payments_ibfk_1` FOREIGN KEY (`tenant_id`)  REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `installment_payments_ibfk_2` FOREIGN KEY (`plan_id`)    REFERENCES `installment_plans` (`id`) ON DELETE CASCADE,
  CONSTRAINT `installment_payments_ibfk_3` FOREIGN KEY (`expense_id`) REFERENCES `expenses` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─────────────────────────────────────────────────────────────────────────────
-- Part repayments of money lent to others, in the loan's own currency.
-- Loans without rows here keep their old meaning: Paid = fully repaid,
-- Pending / Partially Paid = the full amount is still open.
-- ─────────────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `lending_repayments` (
  `id`         INT(11)       NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT(11)       NOT NULL,
  `lending_id` INT(11)       NOT NULL,
  `amount`     DECIMAL(15,2) NOT NULL,
  `repaid_on`  DATE          NOT NULL,
  `note`       VARCHAR(255)  DEFAULT NULL,
  `created_by` INT(11)       DEFAULT NULL,
  `created_at` TIMESTAMP     NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lending_repayments_loan` (`tenant_id`, `lending_id`),
  CONSTRAINT `lending_repayments_ibfk_1` FOREIGN KEY (`tenant_id`)  REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `lending_repayments_ibfk_2` FOREIGN KEY (`lending_id`) REFERENCES `lending_tracker` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
