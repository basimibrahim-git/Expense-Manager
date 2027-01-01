-- ─────────────────────────────────────────────────────────────────────────────
-- Phone/browser notifications + budget carry-over (2027-01-02)
-- Run once in phpMyAdmin (SQL tab) BEFORE uploading the new PHP files.
-- Requires 2026_10_05_feature_release.sql to have been run first.
-- Safe to re-run: every statement checks whether the change already exists.
-- ─────────────────────────────────────────────────────────────────────────────

-- 1. Budgets: 1 = the unused part of this month's budget is added to next month's.
ALTER TABLE `budgets`
  ADD COLUMN IF NOT EXISTS `rollover` TINYINT(1) NOT NULL DEFAULT 0;

-- 2. Devices that asked for notifications (one row per browser). endpoint_hash = SHA-256 of
--    endpoint; last_seen_id = newest user_notifications.id this device has already shown.
CREATE TABLE IF NOT EXISTS `push_subscriptions` (
  `id`            INT(11)       NOT NULL AUTO_INCREMENT,
  `user_id`       INT(11)       NOT NULL,
  `tenant_id`     INT(11)       NOT NULL,
  `endpoint_hash` CHAR(64)      NOT NULL,
  `endpoint`      VARCHAR(1024) NOT NULL,
  `p256dh`        VARCHAR(120)  DEFAULT NULL,
  `auth_key`      VARCHAR(60)   DEFAULT NULL,
  `device_label`  VARCHAR(80)   NOT NULL DEFAULT '',
  `last_seen_id`  INT(11)       NOT NULL DEFAULT 0,
  `created_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_push_endpoint` (`endpoint_hash`),
  KEY `idx_push_tenant_user` (`tenant_id`, `user_id`),
  CONSTRAINT `push_subscriptions_ibfk_1` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `push_subscriptions_ibfk_2` FOREIGN KEY (`user_id`)   REFERENCES `users` (`id`)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Short alert texts. The push itself carries no text: the phone fetches it from here.
CREATE TABLE IF NOT EXISTS `user_notifications` (
  `id`         INT(11)      NOT NULL AUTO_INCREMENT,
  `user_id`    INT(11)      NOT NULL,
  `tenant_id`  INT(11)      NOT NULL,
  `title`      VARCHAR(80)  NOT NULL,
  `body`       VARCHAR(200) NOT NULL,
  `url`        VARCHAR(255) NOT NULL DEFAULT 'dashboard.php',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `shown_at`   DATETIME     DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_notifications_user` (`tenant_id`, `user_id`, `id`),
  CONSTRAINT `user_notifications_ibfk_1` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE,
  CONSTRAINT `user_notifications_ibfk_2` FOREIGN KEY (`user_id`)   REFERENCES `users` (`id`)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
