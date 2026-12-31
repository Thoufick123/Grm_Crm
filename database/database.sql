-- =========================================================================
-- GRM WHATSAPP CRM — COMPREHENSIVE PRODUCTION DATABASE SCHEMA
-- Single Authoritative Database Schema File
-- Target Database: `u405685755_GRM_CRM` (or active phpMyAdmin database)
-- Compatible with: Hostinger, cPanel, Plesk, Local XAMPP & Docker
--
-- STRICT ROOT-LEVEL ISOLATION:
--  - NO `CREATE DATABASE` statement (prevents MySQL Error #1044 on shared hosting)
--  - NO `USE` statement (imports seamlessly into whatever database is active)
--  - 100% utf8mb4_unicode_ci charset for emoji & Tamil/multilingual support
--  - Compound performance indexes for O(1) query matching & queue balancing
--  - All 24 production tables unified in logical sequence
-- =========================================================================

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+05:30";

-- =========================================================================
-- 1. USERS & STAFF TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `users` (
    `id` VARCHAR(50) PRIMARY KEY,
    `username` VARCHAR(50) UNIQUE NOT NULL,
    `password` VARCHAR(255) NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `role` VARCHAR(100) NOT NULL,
    `email` VARCHAR(100) NULL,
    `phone` VARCHAR(30) NULL,
    `specialization` VARCHAR(100) NULL,
    `avatar` VARCHAR(10) NULL,
    `status` VARCHAR(50) DEFAULT 'ACTIVE',
    `preferred_language` VARCHAR(20) DEFAULT 'ta',
    `active_queries` INT DEFAULT 0,
    `converted` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`status`),
    INDEX(`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 2. WHATSAPP ACCOUNTS CONFIGURATION
-- =========================================================================
CREATE TABLE IF NOT EXISTS `whatsapp_accounts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `account_slot` VARCHAR(50) UNIQUE NOT NULL,
    `business_name` VARCHAR(100) NOT NULL,
    `display_name` VARCHAR(100) NOT NULL,
    `brand_name` VARCHAR(100) DEFAULT 'Blue Berry 💙',
    `phone_number` VARCHAR(30) NOT NULL,
    `phone_number_id` VARCHAR(100) NULL,
    `waba_id` VARCHAR(100) NULL,
    `provider` VARCHAR(50) DEFAULT 'META_CLOUD_API',
    `status` VARCHAR(50) DEFAULT 'CONNECTED',
    `qr_code` MEDIUMTEXT NULL,
    `webhook_url` VARCHAR(255) NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(`account_slot`),
    INDEX(`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 3. CUSTOMERS DIRECTORY (CUSTOMER 360)
-- =========================================================================
CREATE TABLE IF NOT EXISTS `customers` (
    `id` VARCHAR(50) PRIMARY KEY,
    `code` VARCHAR(50) UNIQUE NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(30) NOT NULL,
    `whatsapp` VARCHAR(30) NOT NULL,
    `alt_phone` VARCHAR(30) NULL,
    `email` VARCHAR(100) NULL,
    `gender` VARCHAR(20) NULL,
    `age` VARCHAR(20) NULL,
    `address` TEXT NULL,
    `alt_address` TEXT NULL,
    `city` VARCHAR(50) NULL,
    `customer_type` VARCHAR(50) DEFAULT 'New WhatsApp Customer',
    `tags` TEXT NULL,
    `tags_json` TEXT NULL,
    `total_orders` INT DEFAULT 0,
    `total_spend` DECIMAL(10,2) DEFAULT 0.00,
    `avatar` VARCHAR(10) NULL,
    `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED',
    `account_id` VARCHAR(50) DEFAULT 'account_1',
    `is_dnd` TINYINT(1) DEFAULT 0,
    `dnd_reason` TEXT NULL,
    `dnd_notes` TEXT NULL,
    `dnd_marked_by` VARCHAR(100) NULL,
    `dnd_timestamp` VARCHAR(50) NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(`phone`),
    INDEX(`whatsapp`),
    INDEX(`assigned_to`),
    INDEX(`account_id`),
    INDEX(`is_dnd`),
    INDEX(`updated_at`),
    INDEX(`phone`, `account_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 4. CUSTOMER ENQUIRIES & LEAD PIPELINE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `queries` (
    `id` VARCHAR(50) PRIMARY KEY,
    `customer_id` VARCHAR(50) NOT NULL,
    `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED',
    `status` VARCHAR(50) DEFAULT 'NEW',
    `priority` VARCHAR(20) DEFAULT 'NORMAL',
    `query_text` TEXT NULL,
    `product_sku` VARCHAR(50) NULL,
    `unread_count` INT DEFAULT 0,
    `last_message` TEXT NULL,
    `status_notes` TEXT NULL,
    `is_payment_pending` TINYINT(1) NOT NULL DEFAULT 0,
    `payment_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `shipping_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `payment_mode` VARCHAR(50) NULL DEFAULT 'UPI',
    `advance_payment` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `payment_due_date` VARCHAR(50) NULL,
    `payment_notes` TEXT NULL,
    `quoted_items` TEXT NULL,
    `callback_date` VARCHAR(50) NULL,
    `callback_time` VARCHAR(50) NULL DEFAULT '11:00 AM',
    `status_history` JSON NULL,
    `account_id` VARCHAR(50) DEFAULT 'account_1',
    `account_slot` VARCHAR(50) DEFAULT 'account_1',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(`customer_id`),
    INDEX(`assigned_to`),
    INDEX(`status`),
    INDEX(`account_id`),
    INDEX(`created_at`),
    INDEX(`updated_at`),
    INDEX(`customer_id`, `assigned_to`, `status`),
    INDEX(`account_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 5. WHATSAPP CHAT MESSAGES & AUDIO NOTES
-- =========================================================================
CREATE TABLE IF NOT EXISTS `messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `message_uid` VARCHAR(100) UNIQUE NULL,
    `whatsapp_msg_id` VARCHAR(150) NULL,
    `remote_jid` VARCHAR(150) NULL,
    `customer_id` VARCHAR(50) NOT NULL,
    `sender` VARCHAR(50) NOT NULL DEFAULT 'customer',
    `sender_name` VARCHAR(150) NULL,
    `sender_phone` VARCHAR(50) NULL,
    `sender_jid` VARCHAR(150) NULL,
    `direction` ENUM('inbound', 'outbound') NOT NULL DEFAULT 'inbound',
    `text` TEXT NULL,
    `message_text` TEXT NULL,
    `media_type` VARCHAR(50) NULL,
    `media_url` MEDIUMTEXT NULL,
    `audio_duration` VARCHAR(20) NULL,
    `account_id` VARCHAR(50) NULL DEFAULT 'account_1',
    `received_on_number` VARCHAR(50) NULL,
    `is_bot` TINYINT(1) NOT NULL DEFAULT 0,
    `rule_name` VARCHAR(150) NULL,
    `rule_id` VARCHAR(50) NULL,
    `source` VARCHAR(50) NULL DEFAULT 'REAL_WHATSAPP_LIVE',
    `time_str` VARCHAR(30) NULL,
    `timestamp_epoch` BIGINT NULL,
    `status` VARCHAR(30) DEFAULT 'DELIVERED',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(`customer_id`),
    INDEX(`account_id`),
    INDEX(`timestamp_epoch`),
    INDEX(`created_at`),
    INDEX(`updated_at`),
    INDEX(`whatsapp_msg_id`, `account_id`, `direction`),
    INDEX(`customer_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 5b. MULTI-STAFF USER-SPECIFIC CHAT READ STATUS
-- Maintains independent WhatsApp-style unread badge counts for each admin & staff member.
-- Opening a conversation by one user never clears another user's unread counter.
-- =========================================================================
CREATE TABLE IF NOT EXISTS `chat_read_status` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` VARCHAR(50) NOT NULL,
    `customer_id` VARCHAR(50) NOT NULL,
    `unread_count` INT NOT NULL DEFAULT 0,
    `last_read_message_uid` VARCHAR(100) NULL,
    `last_read_at` DATETIME NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_user_customer` (`user_id`, `customer_id`),
    INDEX `idx_crs_user` (`user_id`),
    INDEX `idx_crs_customer` (`customer_id`),
    INDEX `idx_crs_unread` (`user_id`, `unread_count`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 6. PRODUCTS CATALOG & LIVE STOCK
-- =========================================================================
CREATE TABLE IF NOT EXISTS `products` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sku` VARCHAR(50) UNIQUE NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `category` VARCHAR(50) NOT NULL,
    `subcategory` VARCHAR(100) NULL,
    `size` VARCHAR(50) NOT NULL,
    `color` VARCHAR(50) NOT NULL,
    `fabric` VARCHAR(100) NULL,
    `specifications` TEXT NULL,
    `price` DECIMAL(10,2) NOT NULL,
    `mrp` DECIMAL(10,2) NULL,
    `physical_stock` INT DEFAULT 0,
    `reserved_stock` INT DEFAULT 0,
    `image` TEXT NULL,
    `description` TEXT NULL,
    `custom_caption` TEXT NULL,
    `delivery_note` TEXT NULL,
    `account_id` VARCHAR(50) DEFAULT 'account_1',
    `account_slot` VARCHAR(50) DEFAULT 'account_1',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`category`),
    INDEX(`sku`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 7. CATEGORIES TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) UNIQUE NOT NULL,
    `icon` VARCHAR(50) DEFAULT 'checkroom',
    `description` TEXT NULL,
    `display_order` INT DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 8. SUBCATEGORIES TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `subcategories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `category_id` INT NULL,
    `category_name` VARCHAR(100) NOT NULL,
    `name` VARCHAR(100) NOT NULL,
    `slug` VARCHAR(100) NOT NULL,
    `sku_prefix` VARCHAR(20) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`category_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 9. ATTRIBUTES TABLE (SIZES, COLORS, FABRICS, ROLES)
-- =========================================================================
CREATE TABLE IF NOT EXISTS `attributes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `type` VARCHAR(50) NOT NULL,
    `value` VARCHAR(150) NOT NULL,
    `extra` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 10. ORDERS TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `orders` (
    `id` VARCHAR(50) PRIMARY KEY,
    `query_id` VARCHAR(50) NULL,
    `customer_id` VARCHAR(50) NOT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `customer_phone` VARCHAR(30) NULL,
    `shipping_address` TEXT NULL,
    `items_json` JSON NOT NULL,
    `grand_total` DECIMAL(10,2) NOT NULL,
    `shipping_amount` DECIMAL(10,2) DEFAULT 0.00,
    `advance_payment` DECIMAL(10,2) DEFAULT 0.00,
    `balance_amount` DECIMAL(10,2) DEFAULT 0.00,
    `cod_advance` DECIMAL(10,2) DEFAULT 0.00,
    `cod_balance_due` DECIMAL(10,2) DEFAULT 0.00,
    `payment_method` VARCHAR(50) DEFAULT 'COD',
    `payment_status` VARCHAR(50) DEFAULT 'PENDING',
    `upi_transaction_id` VARCHAR(100) NULL,
    `payment_screenshot` LONGTEXT NULL,
    `order_status` VARCHAR(50) DEFAULT 'PLACED',
    `staff_id` VARCHAR(50) NULL,
    `staff_name` VARCHAR(100) NULL,
    `created_by` VARCHAR(100) NULL,
    `notes` TEXT NULL,
    `tracking_number` VARCHAR(100) NULL,
    `courier_name` VARCHAR(100) NULL,
    `shipping_url` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`customer_id`),
    INDEX(`order_status`),
    INDEX(`staff_id`),
    INDEX(`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 11. CUSTOMER FOLLOW-UP REMINDERS
-- =========================================================================
CREATE TABLE IF NOT EXISTS `followups` (
    `id` VARCHAR(50) PRIMARY KEY,
    `query_id` VARCHAR(50) NULL,
    `rescheduled_from_id` VARCHAR(50) NULL,
    `customer_id` VARCHAR(50) NOT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `assigned_to` VARCHAR(50) NOT NULL,
    `date_str` VARCHAR(50) NOT NULL,
    `time_str` VARCHAR(50) NOT NULL,
    `reason` TEXT NOT NULL,
    `status` VARCHAR(30) DEFAULT 'PENDING',
    `outcome` VARCHAR(30) DEFAULT 'PENDING',
    `priority` VARCHAR(20) DEFAULT 'NORMAL',
    `contact_channel` VARCHAR(30) DEFAULT 'WHATSAPP',
    `outcome_notes` TEXT NULL,
    `completed_at` DATETIME NULL,
    `is_payment_pending` TINYINT(1) NOT NULL DEFAULT 0,
    `payment_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `shipping_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `payment_mode` VARCHAR(50) NULL DEFAULT 'UPI',
    `advance_payment` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `payment_due_date` VARCHAR(50) NULL,
    `payment_notes` TEXT NULL,
    `quoted_items` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`customer_id`),
    INDEX(`assigned_to`),
    INDEX(`status`),
    INDEX(`date_str`),
    INDEX(`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 12. AUDIT TRAIL
-- =========================================================================
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user` VARCHAR(100) NULL,
    `actor` VARCHAR(100) NULL,
    `action` VARCHAR(100) NULL,
    `action_type` VARCHAR(100) NULL,
    `module` VARCHAR(100) NULL,
    `category` VARCHAR(100) NULL,
    `details` TEXT NULL,
    `description` TEXT NULL,
    `timestamp_str` VARCHAR(50) NULL,
    `ip_address` VARCHAR(50) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`user`),
    INDEX(`action`),
    INDEX(`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 13. DND SUPPRESSION LIST
-- =========================================================================
CREATE TABLE IF NOT EXISTS `dnd_records` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `customer_id` VARCHAR(50) NOT NULL,
    `customer_name` VARCHAR(100) NULL,
    `phone` VARCHAR(30) NULL,
    `whatsapp` VARCHAR(30) NULL,
    `query_id` VARCHAR(50) NULL,
    `reason` TEXT NULL,
    `notes` TEXT NULL,
    `marked_by` VARCHAR(100) DEFAULT 'Super Admin',
    `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED',
    `status` ENUM('ACTIVE', 'REVOKED') DEFAULT 'ACTIVE',
    `dnd_timestamp` VARCHAR(50) NULL,
    `revoked_at` DATETIME NULL,
    `revoked_by` VARCHAR(100) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(`customer_id`),
    INDEX(`status`),
    INDEX(`assigned_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 14. AUTO-REPLY RULES
-- =========================================================================
CREATE TABLE IF NOT EXISTS `auto_reply_rules` (
    `id` VARCHAR(50) PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `keywords` TEXT NOT NULL,
    `action_type` VARCHAR(50) DEFAULT 'custom_text',
    `category_id` VARCHAR(50) NULL,
    `reply_text` TEXT NOT NULL,
    `enabled` TINYINT(1) DEFAULT 1,
    `auto_send` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 15. BROADCAST TEMPLATES
-- =========================================================================
CREATE TABLE IF NOT EXISTS `broadcast_templates` (
    `id` VARCHAR(50) PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `category` VARCHAR(50) DEFAULT 'MARKETING',
    `body_text` TEXT NOT NULL,
    `variables_json` JSON NULL,
    `image_url` TEXT NULL,
    `button_type` VARCHAR(50) NULL,
    `button_text` VARCHAR(100) NULL,
    `button_url` TEXT NULL,
    `status` VARCHAR(30) DEFAULT 'ACTIVE',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 16. STAFF KPI TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `staff_kpis` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `staff_id` VARCHAR(50) NOT NULL,
    `report_date` DATE NOT NULL,
    `chats_handled` INT DEFAULT 0,
    `orders_booked` INT DEFAULT 0,
    `total_sales_value` DECIMAL(10,2) DEFAULT 0.00,
    `followups_completed` INT DEFAULT 0,
    `avg_response_time_minutes` DECIMAL(5,2) DEFAULT 0.00,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`staff_id`),
    INDEX(`report_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 17. TELEPHONY MASKING SETTINGS
-- =========================================================================
CREATE TABLE IF NOT EXISTS `masking_settings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `call_masking_enabled` TINYINT(1) DEFAULT 1,
    `chat_masking_enabled` TINYINT(1) DEFAULT 1,
    `call_timeout_seconds` INT DEFAULT 30,
    `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
    `virtual_company_number` VARCHAR(30) DEFAULT '+91 8000 123 456',
    `eligible_staff_ids` TEXT DEFAULT NULL,
    `recording_enabled` TINYINT(1) DEFAULT 1,
    `simultaneous_ring_limit` INT DEFAULT 5,
    `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 18. CALL SESSIONS
-- =========================================================================
CREATE TABLE IF NOT EXISTS `call_sessions` (
    `id` VARCHAR(50) PRIMARY KEY,
    `provider_call_id` VARCHAR(100) DEFAULT NULL,
    `customer_id` VARCHAR(50) DEFAULT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `customer_phone` VARCHAR(30) NOT NULL,
    `masked_phone` VARCHAR(30) NOT NULL,
    `virtual_number` VARCHAR(30) DEFAULT NULL,
    `assigned_staff_id` VARCHAR(50) DEFAULT NULL,
    `assigned_staff_name` VARCHAR(100) DEFAULT NULL,
    `status` ENUM('RINGING','CLAIMED','ASSIGNED','CONNECTED','COMPLETED','MISSED','REJECTED','TIMEOUT') DEFAULT 'RINGING',
    `started_at` DATETIME DEFAULT NULL,
    `answered_at` DATETIME DEFAULT NULL,
    `ended_at` DATETIME DEFAULT NULL,
    `duration_seconds` INT DEFAULT 0,
    `outcome` VARCHAR(50) DEFAULT 'PENDING',
    `outcome_notes` TEXT DEFAULT NULL,
    `recording_url` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX(`status`),
    INDEX(`assigned_staff_id`),
    INDEX(`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 19. CALL ASSIGNMENTS
-- =========================================================================
CREATE TABLE IF NOT EXISTS `call_assignments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `call_session_id` VARCHAR(50) NOT NULL,
    `staff_id` VARCHAR(50) NOT NULL,
    `staff_name` VARCHAR(100) DEFAULT NULL,
    `assigned_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `released_at` DATETIME DEFAULT NULL,
    `assignment_status` ENUM('OFFERED','ACCEPTED','TIMEOUT','REJECTED','RELEASED') DEFAULT 'OFFERED',
    INDEX(`call_session_id`),
    INDEX(`staff_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 20. CALL ACTIVITY LOGS
-- =========================================================================
CREATE TABLE IF NOT EXISTS `call_activity_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `call_session_id` VARCHAR(50) NOT NULL,
    `actor_id` VARCHAR(50) NOT NULL,
    `actor_name` VARCHAR(100) DEFAULT NULL,
    `action` VARCHAR(100) NOT NULL,
    `notes` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX(`call_session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 21. MULTILINGUAL VOICE MESSAGES
-- =========================================================================
CREATE TABLE IF NOT EXISTS `voice_messages` (
    `id` VARCHAR(50) PRIMARY KEY,
    `conversation_id` VARCHAR(50) NULL,
    `customer_id` VARCHAR(50) NULL,
    `staff_id` VARCHAR(50) NULL,
    `direction` ENUM('INBOUND', 'OUTBOUND') DEFAULT 'OUTBOUND',
    `original_audio_path` TEXT NULL,
    `source_language` VARCHAR(20) DEFAULT 'ta',
    `target_language` VARCHAR(20) DEFAULT 'en',
    `audio_duration` VARCHAR(20) DEFAULT '0',
    `processing_status` VARCHAR(50) DEFAULT 'downloaded',
    `whatsapp_message_id` VARCHAR(100) NULL,
    `delivery_status` VARCHAR(50) DEFAULT 'PENDING',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX(`customer_id`),
    INDEX(`processing_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 22. VOICE TRANSLATIONS
-- =========================================================================
CREATE TABLE IF NOT EXISTS `voice_translations` (
    `id` VARCHAR(50) PRIMARY KEY,
    `voice_message_id` VARCHAR(50) NOT NULL,
    `translated_audio_path` TEXT NOT NULL,
    `audio_format` VARCHAR(20) DEFAULT 'ogg',
    `audio_duration` VARCHAR(20) DEFAULT '0',
    `translation_status` VARCHAR(50) DEFAULT 'COMPLETED',
    `intermediate_source_text` TEXT NULL,
    `intermediate_translated_text` TEXT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`voice_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 23. BULK PRICE REQUESTS TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `bulk_price_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `request_code` VARCHAR(50) NOT NULL UNIQUE,
    `customer_name` VARCHAR(150) NOT NULL,
    `customer_phone` VARCHAR(50) NOT NULL,
    `product_name` VARCHAR(255) NOT NULL,
    `size` VARCHAR(50) NOT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `selling_price` DECIMAL(10, 2) NOT NULL,
    `requested_price` DECIMAL(10, 2) NOT NULL,
    `total_requested_amount` DECIMAL(10, 2) NOT NULL,
    `staff_id` VARCHAR(50) NULL,
    `staff_name` VARCHAR(150) NOT NULL,
    `admin_phone` VARCHAR(50) NULL,
    `status` ENUM('PENDING', 'APPROVED', 'REJECTED') DEFAULT 'PENDING',
    `rejection_reason` TEXT NULL,
    `admin_notes` TEXT NULL,
    `approved_by` VARCHAR(150) NULL,
    `approved_at` DATETIME NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (`customer_phone`),
    INDEX (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 24. BULK WHATSAPP INQUIRY ASSIGNMENTS TABLE
-- =========================================================================
CREATE TABLE IF NOT EXISTS `bulk_assignments` (
    `id` VARCHAR(50) PRIMARY KEY,
    `batch_code` VARCHAR(50) UNIQUE NOT NULL,
    `account_id` VARCHAR(50) NOT NULL,
    `account_name` VARCHAR(100) NULL,
    `account_number` VARCHAR(30) NULL,
    `staff_id` VARCHAR(50) NOT NULL,
    `staff_name` VARCHAR(100) NOT NULL,
    `staff_phone` VARCHAR(30) NOT NULL,
    `assigned_count` INT NOT NULL DEFAULT 0,
    `sort_order` ENUM('ASC', 'DESC') NOT NULL DEFAULT 'ASC',
    `customer_ids` JSON NOT NULL,
    `query_ids` JSON NOT NULL,
    `status` VARCHAR(30) DEFAULT 'COMPLETED',
    `created_by` VARCHAR(100) DEFAULT 'Super Admin',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(`account_id`),
    INDEX(`staff_id`),
    INDEX(`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- 25. REALTIME EVENTS OUTBOX (DB-ONLY MONOTONIC CURSOR FOR SSE & MULTI-DEVICE SYNC)
-- Replaces flat live_*.json queues with O(1) indexed auto-increment event IDs.
-- =========================================================================
CREATE TABLE IF NOT EXISTS `crm_realtime_events` (
    `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
    `event_type` VARCHAR(50) NOT NULL,
    `payload_json` MEDIUMTEXT NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_rte_type_id` (`event_type`, `id`),
    INDEX `idx_rte_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =========================================================================
-- INITIAL SEED: SUPER ADMIN USER
-- =========================================================================
INSERT INTO `users` (`id`, `username`, `password`, `name`, `role`, `email`, `phone`, `specialization`, `avatar`, `status`, `preferred_language`, `active_queries`, `converted`)
VALUES ('admin', 'admin', '$2y$10$wT/0DqQ4pL8C3eU9ZzQ7fe7vQhK.T9K6hL4nQ8v.L7R0hU1N9p7Uq', 'Super Admin', 'Admin Manager (Full Control)', 'admin@grmgarments.com', '+91 97896 60115', 'Full Control', 'SA', 'ACTIVE', 'ta', 0, 0)
ON DUPLICATE KEY UPDATE `name`=VALUES(`name`);

SET FOREIGN_KEY_CHECKS = 1;

-- =========================================================================
-- OPTIONAL HELPER: QUICK DATA RESET / WIPE COMMANDS FOR TESTING
-- (Uncomment and execute in phpMyAdmin if you need a clean slate wipe)
-- =========================================================================
/*
SET FOREIGN_KEY_CHECKS = 0;
TRUNCATE TABLE `bulk_assignments`;
TRUNCATE TABLE `bulk_price_requests`;
TRUNCATE TABLE `voice_translations`;
TRUNCATE TABLE `voice_messages`;
TRUNCATE TABLE `call_activity_logs`;
TRUNCATE TABLE `call_assignments`;
TRUNCATE TABLE `call_sessions`;
TRUNCATE TABLE `masking_settings`;
TRUNCATE TABLE `staff_kpis`;
TRUNCATE TABLE `broadcast_templates`;
TRUNCATE TABLE `auto_reply_rules`;
TRUNCATE TABLE `dnd_records`;
TRUNCATE TABLE `audit_logs`;
TRUNCATE TABLE `followups`;
TRUNCATE TABLE `orders`;
TRUNCATE TABLE `attributes`;
TRUNCATE TABLE `subcategories`;
TRUNCATE TABLE `categories`;
TRUNCATE TABLE `products`;
TRUNCATE TABLE `messages`;
TRUNCATE TABLE `queries`;
TRUNCATE TABLE `customers`;
TRUNCATE TABLE `whatsapp_accounts`;
DELETE FROM `users` WHERE `id` != 'admin';
SET FOREIGN_KEY_CHECKS = 1;
*/


-- =========================================================================
-- ADDITIONAL RUNTIME TABLES (Synced from config/db.php, api.php, auth.php)
-- =========================================================================

CREATE TABLE IF NOT EXISTS `assignment_history` (
                `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                `customer_id` VARCHAR(100) NOT NULL,
                `query_id` VARCHAR(100) NULL,
                `account_id` VARCHAR(50) NULL,
                `previous_staff` VARCHAR(50) NULL,
                `new_staff` VARCHAR(50) NOT NULL,
                `assignment_type` VARCHAR(30) NOT NULL DEFAULT 'MANUAL',
                `reason` VARCHAR(255) NULL,
                `initiated_by` VARCHAR(100) NULL,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX `idx_ah_cust` (`customer_id`),
                INDEX `idx_ah_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_assign_settings` (
                `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                `enabled` TINYINT(1) NOT NULL DEFAULT 0,
                `low_threshold` INT NOT NULL DEFAULT 0,
                `updated_by` VARCHAR(100) NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `backup_download_requests` (
                                `id` INT AUTO_INCREMENT PRIMARY KEY,
                                `request_code` VARCHAR(50) NOT NULL UNIQUE,
                                `requester_id` VARCHAR(50) NOT NULL,
                                `requester_name` VARCHAR(150) NOT NULL,
                                `requester_role` VARCHAR(100) NOT NULL,
                                `requester_ip` VARCHAR(60) NULL,
                                `admin_email` VARCHAR(150) NOT NULL,
                                `token_approve` VARCHAR(64) NOT NULL UNIQUE,
                                `token_reject` VARCHAR(64) NOT NULL UNIQUE,
                                `download_token` VARCHAR(64) NULL,
                                `status` ENUM('PENDING', 'APPROVED', 'REJECTED', 'EXPIRED') DEFAULT 'PENDING',
                                `action_at` DATETIME NULL,
                                `action_by` VARCHAR(150) NULL,
                                `downloaded_at` DATETIME NULL,
                                `download_count` INT NOT NULL DEFAULT 0,
                                `expires_at` DATETIME NOT NULL,
                                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                                INDEX (`request_code`),
                                INDEX (`token_approve`),
                                INDEX (`token_reject`),
                                INDEX (`download_token`),
                                INDEX (`status`)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `call_recording_access_logs` (
                                `id` INT AUTO_INCREMENT PRIMARY KEY,
                                `recording_id` VARCHAR(60) DEFAULT NULL,
                                `call_id` VARCHAR(50) NOT NULL,
                                `actor_id` VARCHAR(50) NOT NULL,
                                `actor_name` VARCHAR(100) DEFAULT NULL,
                                `action_type` ENUM('STREAM_PLAY', 'DOWNLOAD', 'DELETE', 'EXPORT') NOT NULL,
                                `ip_address` VARCHAR(50) DEFAULT NULL,
                                `user_agent` TEXT DEFAULT NULL,
                                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                                INDEX(`recording_id`),
                                INDEX(`call_id`),
                                INDEX(`actor_id`),
                                INDEX(`action_type`)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `call_recordings` (
                                `recording_id` VARCHAR(60) PRIMARY KEY,
                                `call_id` VARCHAR(50) NOT NULL,
                                `recording_reference` TEXT NOT NULL,
                                `recording_status` ENUM('Processing', 'Completed', 'Failed', 'Unavailable') DEFAULT 'Unavailable',
                                `file_size_bytes` BIGINT DEFAULT 0,
                                `duration_seconds` INT DEFAULT 0,
                                `audio_format` VARCHAR(20) DEFAULT 'mp3',
                                `storage_disk` VARCHAR(50) DEFAULT 'local',
                                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                                INDEX(`call_id`),
                                INDEX(`recording_status`),
                                INDEX(`created_at`)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `call_staff_notes` (
                                `note_id` VARCHAR(60) PRIMARY KEY,
                                `call_id` VARCHAR(50) NOT NULL,
                                `staff_id` VARCHAR(50) NOT NULL,
                                `staff_name` VARCHAR(100) DEFAULT NULL,
                                `target_staff_id` VARCHAR(50) DEFAULT NULL,
                                `target_staff_name` VARCHAR(100) DEFAULT NULL,
                                `note_summary` TEXT NOT NULL,
                                `handover_status` ENUM('NONE', 'ASSIGNED', 'ACKNOWLEDGED', 'RESOLVED') DEFAULT 'NONE',
                                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                                INDEX(`call_id`),
                                INDEX(`staff_id`),
                                INDEX(`target_staff_id`),
                                INDEX(`created_at`)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_requirements` (
                                `id` INT AUTO_INCREMENT PRIMARY KEY,
                                `customer_name` VARCHAR(150) NOT NULL,
                                `phone` VARCHAR(50) NOT NULL,
                                `email` VARCHAR(150) NULL,
                                `dress` VARCHAR(150) NOT NULL,
                                `dress_requirement` TEXT NOT NULL,
                                `status` ENUM('PENDING', 'SOURCING', 'QUOTED', 'FULFILLED', 'CANCELLED') DEFAULT 'PENDING',
                                `created_by` VARCHAR(100) DEFAULT 'Super Admin',
                                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                                INDEX (`phone`),
                                INDEX (`status`)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_deletion_history` (`id` INT AUTO_INCREMENT PRIMARY KEY, `message_id` INT NOT NULL, `message_uid` VARCHAR(100) NULL, `original_text` TEXT NULL, `deleted_by` VARCHAR(50) NULL, `operation_uid` VARCHAR(100) NULL, `deleted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(`message_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_edit_history` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `message_id` INT NOT NULL,
            `message_uid` VARCHAR(100) NULL,
            `old_text` TEXT NULL,
            `new_text` TEXT NOT NULL,
            `edited_by` VARCHAR(50) NULL,
            `edited_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX(`message_id`),
            INDEX(`message_uid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_operations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `operation_uid` VARCHAR(100) NOT NULL UNIQUE,
            `message_id` INT NOT NULL,
            `message_uid` VARCHAR(100) NULL,
            `operation_type` ENUM('edit', 'delete') NOT NULL,
            `status` ENUM('pending', 'confirmed', 'failed') NOT NULL DEFAULT 'pending',
            `account_id` VARCHAR(50) NULL,
            `remote_jid` VARCHAR(150) NULL,
            `error_message` TEXT NULL,
            `requested_by` VARCHAR(50) NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX(`message_id`),
            INDEX(`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `remember_tokens` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` VARCHAR(100) NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `last_used_at` DATETIME NULL DEFAULT NULL,
        `revoked_at` DATETIME NULL DEFAULT NULL,
        INDEX `idx_remember_token_hash` (`token_hash`),
        INDEX `idx_remember_user_id` (`user_id`),
        INDEX `idx_remember_expires_at` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `whatsapp_account_locks` (
        `account_slot` VARCHAR(50) PRIMARY KEY,
        `owner_id` VARCHAR(120) NOT NULL,
        `acquired_at` DATETIME NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `updated_at` DATETIME NOT NULL,
        INDEX `idx_wa_lock_expires` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `whatsapp_auth_sessions` (
            `account_slot` VARCHAR(50) NOT NULL,
            `file_id` VARCHAR(150) NOT NULL,
            `data` LONGTEXT NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`account_slot`, `file_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

