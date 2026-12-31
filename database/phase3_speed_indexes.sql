-- =========================================================================
-- GRM WHATSAPP CRM — PHASE 3 DATABASE SPEED INDEXES (100% ADDITIVE / SAFE)
-- Zero DROP / Zero TRUNCATE / Zero data modification.
-- Back up your database in phpMyAdmin before running.
-- =========================================================================

-- 1. Fast message thread pagination & lookup by customer
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'messages' AND index_name = 'idx_messages_cust_id_desc');
SET @sql := IF(@idx = 0, 'CREATE INDEX `idx_messages_cust_id_desc` ON `messages` (`customer_id`, `id`)', 'SELECT "idx_messages_cust_id_desc already exists"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. Fast SSE / delta receipt lookup (account_id + direction + timestamp_epoch)
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'messages' AND index_name = 'idx_messages_acc_dir_epoch');
SET @sql := IF(@idx = 0, 'CREATE INDEX `idx_messages_acc_dir_epoch` ON `messages` (`account_id`, `direction`, `timestamp_epoch`)', 'SELECT "idx_messages_acc_dir_epoch already exists"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. Fast Staff Report & inbox assignment filtering
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'queries' AND index_name = 'idx_queries_owner_status_upd');
SET @sql := IF(@idx = 0, 'CREATE INDEX `idx_queries_owner_status_upd` ON `queries` (`assigned_to`, `status`, `updated_at`)', 'SELECT "idx_queries_owner_status_upd already exists"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 4. Fast exact-match whatsapp_msg_id lookup for instant blue ticks
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'messages' AND index_name = 'idx_messages_wa_msg_id');
SET @sql := IF(@idx = 0, 'CREATE INDEX `idx_messages_wa_msg_id` ON `messages` (`whatsapp_msg_id`)', 'SELECT "idx_messages_wa_msg_id already exists"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 5. Fast phone10 generated column + index on customers (eliminates full-table LIKE '%phone10%' scans)
SET @col := (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'customers' AND column_name = 'phone10');
SET @sql := IF(@col = 0,
    'ALTER TABLE `customers` ADD COLUMN `phone10` VARCHAR(10) GENERATED ALWAYS AS (RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''''), '' '', ''''), ''+'', ''''), ''-'', ''''), ''('', ''''), '')'', ''''), 10)) STORED, ADD INDEX `idx_customers_phone10` (`phone10`)',
    'SELECT "customers.phone10 already exists"');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 6. Verify indexes
SHOW INDEX FROM `messages` WHERE Key_name IN ('idx_messages_cust_id_desc', 'idx_messages_acc_dir_epoch', 'idx_messages_wa_msg_id');
SHOW INDEX FROM `queries` WHERE Key_name = 'idx_queries_owner_status_upd';
SHOW INDEX FROM `customers` WHERE Key_name = 'idx_customers_phone10';
