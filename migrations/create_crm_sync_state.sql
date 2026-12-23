-- GRM CRM: Multi-Window Synchronization State & Performance Indexes
-- Safe, idempotent migration (MySQL 5.7+ / 8.0+ / MariaDB)

CREATE TABLE IF NOT EXISTS `crm_sync_state` (
  `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
  `data_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `crm_sync_state` (`id`, `data_version`) VALUES (1, 1);

-- Recommended indexes for fast unbounded COUNT(*) / GROUP BY and pagination:
-- Run individually if any index already exists in your MySQL version.
ALTER TABLE `queries`
  ADD INDEX `idx_queries_account_assigned_status` (`account_id`, `assigned_to`, `status`),
  ADD INDEX `idx_queries_created_at` (`created_at`);

ALTER TABLE `messages`
  ADD INDEX `idx_messages_customer_id_id` (`customer_id`, `id`);

ALTER TABLE `orders`
  ADD INDEX `idx_orders_staff_created` (`staff_id`, `created_at`);
