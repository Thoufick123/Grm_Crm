<?php
/**
 * Idempotent Migration: Message Edit History, Soft Delete & Operation Tracking
 */
require_once dirname(__DIR__) . '/config/db.php';

if (!isset($pdo)) {
    fwrite(STDERR, "Database connection (\$pdo) not available.\n");
    exit(1);
}

$columnsToAdd = [
    'whatsapp_msg_id' => "VARCHAR(100) NULL AFTER `message_uid`",
    'is_edited'       => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
    'edited_at'       => "DATETIME NULL AFTER `is_edited`",
    'edited_by'       => "VARCHAR(50) NULL AFTER `edited_at`",
    'is_deleted'      => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
    'deleted_at'      => "DATETIME NULL AFTER `is_deleted`",
    'deleted_by'      => "VARCHAR(50) NULL AFTER `deleted_at`"
];

foreach ($columnsToAdd as $col => $def) {
    $chk = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
    $chk->execute([$col]);
    if (!$chk->fetch()) {
        $pdo->exec("ALTER TABLE `messages` ADD COLUMN `$col` $def");
    }
}

$pdo->exec("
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
");

$pdo->exec("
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
");

echo "Migration completed successfully.\n";
