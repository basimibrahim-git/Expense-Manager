-- ─────────────────────────────────────────────────────────────────────────────
-- Transfers between own banks + undo of card payments (2027-01-02)
-- Run once in phpMyAdmin (SQL tab) BEFORE uploading the new PHP files.
-- Safe to re-run: every statement checks whether the change already exists.
-- Requires MariaDB 10.0+ (IF NOT EXISTS on columns).
-- ─────────────────────────────────────────────────────────────────────────────

-- 1. Transfers between the family's own bank accounts. Each side is stored in that bank's own
--    currency: the source lost amount_sent + fee, the target gained amount_received.
--    The bank names are kept so the history stays readable after a bank is deleted.
CREATE TABLE IF NOT EXISTS `bank_transfers` (
  `id`              INT(11)       NOT NULL AUTO_INCREMENT,
  `tenant_id`       INT(11)       NOT NULL,
  `user_id`         INT(11)       NOT NULL,
  `from_bank_id`    INT(11)       DEFAULT NULL,
  `to_bank_id`      INT(11)       DEFAULT NULL,
  `from_bank_name`  VARCHAR(255)  NOT NULL,
  `to_bank_name`    VARCHAR(255)  NOT NULL,
  `from_currency`   VARCHAR(3)    NOT NULL DEFAULT 'AED',
  `to_currency`     VARCHAR(3)    NOT NULL DEFAULT 'AED',
  `amount_sent`     DECIMAL(15,2) NOT NULL,
  `fee`             DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `amount_received` DECIMAL(15,2) NOT NULL,
  `transfer_date`   DATE          NOT NULL,
  `note`            VARCHAR(255)  DEFAULT NULL,
  `created_at`      TIMESTAMP     NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_transfers_tenant_date` (`tenant_id`, `transfer_date`),
  KEY `idx_transfers_from_bank` (`from_bank_id`),
  KEY `idx_transfers_to_bank` (`to_bank_id`),
  CONSTRAINT `bank_transfers_ibfk_1` FOREIGN KEY (`tenant_id`)    REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `bank_transfers_ibfk_2` FOREIGN KEY (`from_bank_id`) REFERENCES `banks` (`id`)   ON DELETE SET NULL,
  CONSTRAINT `bank_transfers_ibfk_3` FOREIGN KEY (`to_bank_id`)   REFERENCES `banks` (`id`)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Amount a card payment took from the source bank, in the bank's own currency, so deleting
--    the payment can give back exactly that. Existing rows stay NULL.
ALTER TABLE `card_payments`
  ADD COLUMN IF NOT EXISTS `balance_amount` DECIMAL(15,2) DEFAULT NULL;
