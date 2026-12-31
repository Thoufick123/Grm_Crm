<?php
/**
 * GRM WHATSAPP CRM — DATABASE CONNECTION & AUTO-MIGRATION ENGINE
 * Connects to XAMPP MySQL (localhost, root, empty password)
 * Automatically creates database `grm_crm_db` and all necessary tables & seed records on first run.
 */

// Load .env configuration file if present, with container/system environment variables taking highest priority
function loadEnvConfig() {
    $envFile = dirname(__DIR__) . '/.env';
    $env = [
        'DB_HOST' => '127.0.0.1',
        'DB_USER' => 'root',
        'DB_PASS' => '',
        'DB_NAME' => 'grm_crm_db',
        'DB_PORT' => '3306',
        'BRIDGE_URL' => '',
        'APP_URL' => ''
    ];

    // 1. Read .env file if it exists
    if (file_exists($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || str_starts_with($line, '#')) continue;
            if (strpos($line, '=') !== false) {
                list($key, $val) = explode('=', $line, 2);
                $key = trim($key);
                $val = trim($val);
                // Remove surrounding quotes if any
                $val = trim($val, "\"'");
                $env[$key] = $val;
            }
        }
    }

    // 2. Container / System Environment Variables take highest priority (e.g. from Docker Compose)
    foreach ($env as $key => $defaultVal) {
        $serverVal = getenv($key);
        if ($serverVal !== false && $serverVal !== '') {
            $env[$key] = $serverVal;
        } elseif (!empty($_SERVER[$key])) {
            $env[$key] = $_SERVER[$key];
        } elseif (!empty($_ENV[$key])) {
            $env[$key] = $_ENV[$key];
        }
    }

    return $env;
}

$envConfig = loadEnvConfig();
define('DB_HOST', $envConfig['DB_HOST']);
define('DB_USER', $envConfig['DB_USER']);
define('DB_PASS', $envConfig['DB_PASS']);
define('DB_NAME', $envConfig['DB_NAME']);
define('DB_PORT', (int)$envConfig['DB_PORT']);
// Helper: normalize a single base URL (takes first entry if comma-separated)
$normalizeBaseUrl = function($raw, $default = '') {
    $raw = trim((string)$raw);
    if ($raw === '') return $default;
    if (strpos($raw, ',') !== false) {
        $parts = array_filter(array_map('trim', explode(',', $raw)));
        $raw = reset($parts) ?: $default;
    }
    if ($raw !== '' && !str_starts_with($raw, 'http://') && !str_starts_with($raw, 'https://')) {
        $raw = 'https://' . $raw;
    }
    return rtrim($raw, '/');
};

// Optional fallback: bridge_url from whatsapp_account_config.json (used ONLY if .env has no BRIDGE_URL)
$dynamicBridgeUrl = null;
$cfgFileForBridge = dirname(__DIR__) . '/whatsapp_account_config.json';
if (file_exists($cfgFileForBridge)) {
    $cfgDataForBridge = json_decode(file_get_contents($cfgFileForBridge), true);
    if (!empty($cfgDataForBridge['bridge_url'])) {
        $dynamicBridgeUrl = $normalizeBaseUrl($cfgDataForBridge['bridge_url']);
    }
}

// Validate bridge URL: prevent self-referencing loop on the exact same host:port
$isWebHostUrl = function($url) {
    if (empty($url)) return true;
    $parsed = parse_url($url);
    $host = strtolower($parsed['host'] ?? '');
    if ($host === '') return true;
    $scheme = strtolower($parsed['scheme'] ?? 'http');
    $port = isset($parsed['port']) ? (int)$parsed['port'] : ($scheme === 'https' ? 443 : 80);

    if (!empty($_SERVER['HTTP_HOST'])) {
        $reqHostRaw = $_SERVER['HTTP_HOST'];
        $reqParts = explode(':', $reqHostRaw);
        $reqHost = strtolower($reqParts[0]);
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $reqPort = isset($reqParts[1]) ? (int)$reqParts[1] : ($isHttps ? 443 : 80);
        if ($host === $reqHost && $port === $reqPort) return true;
    }
    return false;
};

// Helper: reject expired/ephemeral Cloudflare Quick Tunnel URLs
$isEphemeralTunnel = function($url) {
    return !empty($url) && stripos($url, 'trycloudflare.com') !== false;
};

// Detect local vs remote runtime (only used as fallback when .env doesn't specify a URL)
$isLocalServer = empty($_SERVER['HTTP_HOST']) || in_array(strtolower(explode(':', $_SERVER['HTTP_HOST'])[0]), ['localhost', '127.0.0.1', '::1']);
$defaultBridgeUrl = ''; // Single source of truth: set BRIDGE_URL in .env
$defaultAppUrl = $isLocalServer ? 'http://localhost:8000' : 'https://maroon-partridge-532881.hostingersite.com';

// Priority: .env BRIDGE_URL (#1 single source of truth) -> whatsapp_account_config.json -> environment-aware default
$envBridgeUrl = !empty($envConfig['BRIDGE_URL']) ? $normalizeBaseUrl($envConfig['BRIDGE_URL']) : '';
if ($isEphemeralTunnel($envBridgeUrl)) {
    $envBridgeUrl = '';
}
if ($isEphemeralTunnel($dynamicBridgeUrl)) {
    $dynamicBridgeUrl = null;
}
if (!$isLocalServer && $envBridgeUrl !== '' && preg_match('#^https?://(localhost|127\.0\.0\.1|::1)(:\d+)?(/|$)#i', $envBridgeUrl)) {
    $envBridgeUrl = '';
}
if (!$isLocalServer && $dynamicBridgeUrl && preg_match('#^https?://(localhost|127\.0\.0\.1|::1)(:\d+)?(/|$)#i', $dynamicBridgeUrl)) {
    $dynamicBridgeUrl = null;
}
if ($envBridgeUrl !== '' && !$isWebHostUrl($envBridgeUrl)) {
    $activeBridge = $envBridgeUrl;
} elseif ($dynamicBridgeUrl && !$isWebHostUrl($dynamicBridgeUrl)) {
    if ($envBridgeUrl !== '') {
        error_log("config/db.php warning: BRIDGE_URL ({$envBridgeUrl}) matches current web host; falling back to dynamic bridge URL.");
    }
    $activeBridge = $dynamicBridgeUrl;
} else {
    if ($envBridgeUrl !== '') {
        error_log("config/db.php warning: BRIDGE_URL ({$envBridgeUrl}) matches current web host; refusing self-referencing loop.");
    }
    $activeBridge = $defaultBridgeUrl;
}

define('BRIDGE_URL', $activeBridge);

// Sanitize APP_URL & PHP_API_BASE (single URL, first entry if comma-separated)
$appUrl = $normalizeBaseUrl($envConfig['APP_URL'] ?? '', $defaultAppUrl);
if (!$isLocalServer && preg_match('#^https?://(localhost|127\.0\.0\.1|::1)(:\d+)?(/|$)#i', $appUrl)) {
    $appUrl = $defaultAppUrl;
}
define('APP_URL', $appUrl);
$phpApiBase = $normalizeBaseUrl($envConfig['PHP_API_BASE'] ?? '', $appUrl);
if (!$isLocalServer && preg_match('#^https?://(localhost|127\.0\.0\.1|::1)(:\d+)?(/|$)#i', $phpApiBase)) {
    $phpApiBase = $appUrl;
}
define('PHP_API_BASE', $phpApiBase);

function getDBConnection() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $hosts = [DB_HOST];
    if (DB_HOST === 'crm-db') {
        $hosts[] = 'grm_crm_mariadb';
    } elseif (DB_HOST === '127.0.0.1' || DB_HOST === 'localhost') {
        $hosts[] = '127.0.0.1';
        $hosts[] = 'localhost';
    } else {
        $hosts[] = '127.0.0.1';
    }

    foreach (array_unique($hosts) as $host) {
        try {
            // 1. Try connecting directly to the target database first
            try {
                $pdo = new PDO(
                    "mysql:host=" . $host . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                    DB_USER,
                    DB_PASS,
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                        PDO::ATTR_PERSISTENT => false,
                        PDO::ATTR_TIMEOUT => 2,
                    ]
                );
            } catch (PDOException $dbNotFound) {
                // 2. If database doesn't exist yet, connect to server and create it
                $initPdo = new PDO(
                    "mysql:host=" . $host . ";port=" . DB_PORT . ";charset=utf8mb4",
                    DB_USER,
                    DB_PASS,
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                        PDO::ATTR_TIMEOUT => 2,
                    ]
                );

                $initPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");

                $pdo = new PDO(
                    "mysql:host=" . $host . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                    DB_USER,
                    DB_PASS,
                    [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                        PDO::ATTR_PERSISTENT => false,
                        PDO::ATTR_TIMEOUT => 2,
                    ]
                );
            }

            // Sync MySQL session timezone with Indian Standard Time (+05:30)
            try {
                $pdo->exec("SET time_zone = '+05:30';");
            } catch (Exception $tzEx) {}

            // 3. Ensure tables and default seeds exist ONLY IF NOT ALREADY INITIALIZED
            // Persistent file flag prevents running 8-47 DDL queries on every stateless PHP HTTP request
            $migratedFlagFile = __DIR__ . '/.db_migrated';
            $forceMigration = isset($_GET['init_schema']) || isset($_GET['migrate']);
            static $schemaChecked = false;

            if (!$schemaChecked && ($forceMigration || !file_exists($migratedFlagFile))) {
                $needSchemaInit = false;
                if ($forceMigration) {
                    $needSchemaInit = true;
                } else {
                    try {
                        $checkUsers = $pdo->query("SHOW TABLES LIKE 'users'")->fetch();
                        if (!$checkUsers) {
                            $needSchemaInit = true;
                        }
                    } catch (Exception $e) {
                        $needSchemaInit = true;
                    }
                }


                // Ensure bulk_price_requests table exists
                try {
                    $checkBpr = $pdo->query("SHOW TABLES LIKE 'bulk_price_requests'")->fetch();
                    if (!$checkBpr) {
                        $pdo->exec("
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
                                `staff_phone` VARCHAR(50) NULL,
                                `admin_phone` VARCHAR(50) NULL,
                                `link_token` VARCHAR(64) NULL,
                                `send_count` INT NOT NULL DEFAULT 1,
                                `link_click_count` INT NOT NULL DEFAULT 0,
                                `max_sends` INT NOT NULL DEFAULT 3,
                                `status` ENUM('PENDING', 'APPROVED', 'REJECTED') DEFAULT 'PENDING',
                                `rejection_reason` TEXT NULL,
                                `admin_notes` TEXT NULL,
                                `approved_by` VARCHAR(150) NULL,
                                `approved_at` DATETIME NULL,
                                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                                `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                                INDEX (`customer_phone`),
                                INDEX (`status`),
                                INDEX (`link_token`)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
                        ");
                    } else {
                        // Ensure migration columns exist
                        try {
                            $cols = $pdo->query("SHOW COLUMNS FROM `bulk_price_requests` LIKE 'link_token'")->fetch();
                            if (!$cols) {
                                $pdo->exec("ALTER TABLE `bulk_price_requests` 
                                    ADD COLUMN `link_token` VARCHAR(64) NULL AFTER `admin_phone`,
                                    ADD COLUMN `send_count` INT NOT NULL DEFAULT 1 AFTER `link_token`,
                                    ADD COLUMN `link_click_count` INT NOT NULL DEFAULT 0 AFTER `send_count`,
                                    ADD COLUMN `max_sends` INT NOT NULL DEFAULT 3 AFTER `link_click_count`,
                                    ADD INDEX `idx_link_token` (`link_token`);
                                ");
                            }
                            $spCol = $pdo->query("SHOW COLUMNS FROM `bulk_price_requests` LIKE 'staff_phone'")->fetch();
                            if (!$spCol) {
                                $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `staff_phone` VARCHAR(50) NULL AFTER `staff_name`");
                            }
                        } catch (Exception $colEx) {}
                    }
                } catch (Exception $e) {}

                // Ensure customer_requirements table exists
                try {
                    $checkReq = $pdo->query("SHOW TABLES LIKE 'customer_requirements'")->fetch();
                    if (!$checkReq) {
                        $pdo->exec("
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
                        ");
                    }
                } catch (Exception $e) {}

                // Ensure call_staff_notes, call_recordings & call_recording_access_logs tables exist
                try {
                    $checkNotes = $pdo->query("SHOW TABLES LIKE 'call_staff_notes'")->fetch();
                    if (!$checkNotes) {
                        $pdo->exec("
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
                        ");
                    }
                } catch (Exception $e) {}

                try {
                    $checkRec = $pdo->query("SHOW TABLES LIKE 'call_recordings'")->fetch();
                    if (!$checkRec) {
                        $pdo->exec("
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
                        ");
                    }
                } catch (Exception $e) {}

                try {
                    $checkAccess = $pdo->query("SHOW TABLES LIKE 'call_recording_access_logs'")->fetch();
                    if (!$checkAccess) {
                        $pdo->exec("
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
                        ");
                    }
                } catch (Exception $e) {}

                // Ensure backup_download_requests table exists for Admin Email Approval
                try {
                    $checkBdr = $pdo->query("SHOW TABLES LIKE 'backup_download_requests'")->fetch();
                    if (!$checkBdr) {
                        $pdo->exec("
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
                        ");
                    }
                } catch (Exception $e) {}

                if ($needSchemaInit) {
                    initializeDatabaseSchema($pdo);
                }
                $schemaChecked = true;
                @touch($migratedFlagFile);
            }

            // Auto-heal / self-migration: Ensure chat_read_status table exists on Hostinger without requiring manual phpMyAdmin import
            static $chatReadStatusChecked = false;
            if (!$chatReadStatusChecked) {
                try {
                    $checkCrs = $pdo->query("SHOW TABLES LIKE 'chat_read_status'")->fetch();
                    if (!$checkCrs) {
                        $pdo->exec("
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
                        ");
                    }
                } catch (Exception $e) {}
                $chatReadStatusChecked = true;
            }

            return $pdo;
        } catch (PDOException $e) {
            error_log("Database Connection Error on $host: " . $e->getMessage());
        }
    }

    return null;
}

function initializeDatabaseSchema($pdo) {
    if (!$pdo) return;

    // 1. Users & Staff Table
    $pdo->exec("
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
            `status` ENUM('ACTIVE', 'ON_LEAVE', 'INACTIVE') DEFAULT 'ACTIVE',
            `active_queries` INT DEFAULT 0,
            `converted` INT DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 2. WhatsApp Accounts Table
    $pdo->exec("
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
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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
    try {
        $hasQrCol = $pdo->query("SHOW COLUMNS FROM `whatsapp_accounts` LIKE 'qr_code'")->fetch();
        if (!$hasQrCol) {
            $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `qr_code` MEDIUMTEXT NULL AFTER `status`");
        }
    } catch (Exception $e) {}

    // 3b. Customer Requirements Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 3. Customers Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `customers` (
            `id` VARCHAR(50) PRIMARY KEY,
            `code` VARCHAR(50) UNIQUE NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `phone` VARCHAR(30) NOT NULL,
            `whatsapp` VARCHAR(30) NOT NULL,
            `address` TEXT NULL,
            `city` VARCHAR(50) NULL,
            `customer_type` VARCHAR(50) DEFAULT 'New WhatsApp Customer',
            `tags` TEXT NULL,
            `total_orders` INT DEFAULT 0,
            `total_spend` DECIMAL(10,2) DEFAULT 0.00,
            `avatar` VARCHAR(10) NULL,
            `is_dnd` TINYINT(1) DEFAULT 0,
            `dnd_reason` TEXT NULL,
            `dnd_notes` TEXT NULL,
            `dnd_marked_by` VARCHAR(100) NULL,
            `dnd_timestamp` VARCHAR(50) NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 4. Inquiries / Leads Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `queries` (
            `id` VARCHAR(50) PRIMARY KEY,
            `customer_id` VARCHAR(50) NOT NULL,
            `customer_name` VARCHAR(150) NULL,
            `customer_phone` VARCHAR(50) NULL,
            `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED',
            `status` VARCHAR(50) DEFAULT 'NEW',
            `priority` ENUM('LOW', 'NORMAL', 'HIGH', 'URGENT') DEFAULT 'NORMAL',
            `query_text` TEXT NULL,
            `product_sku` VARCHAR(50) NULL,
            `unread_count` INT DEFAULT 0,
            `last_message` TEXT NULL,
            `status_notes` TEXT NULL,
            `account_id` VARCHAR(50) DEFAULT 'account_1',
            `account_slot` VARCHAR(50) DEFAULT 'account_1',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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
    try {
        $hasUpdatedCol = $pdo->query("SHOW COLUMNS FROM `queries` LIKE 'updated_at'")->fetch();
        if (!$hasUpdatedCol) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ADD INDEX `idx_queries_updated_at` (`updated_at`)");
        }
        // Targeted Compound Indexing for Queries
        $existingQIndexes = $pdo->query("SHOW INDEX FROM `queries`")->fetchAll(PDO::FETCH_ASSOC);
        $qIdxNames = array_column($existingQIndexes, 'Key_name');
        if (!in_array('idx_queries_status_assigned', $qIdxNames)) {
            $pdo->exec("ALTER TABLE `queries` ADD INDEX `idx_queries_status_assigned` (`status`, `assigned_to`)");
        }
        if (!in_array('idx_queries_assigned_updated', $qIdxNames)) {
            $pdo->exec("ALTER TABLE `queries` ADD INDEX `idx_queries_assigned_updated` (`assigned_to`, `updated_at`)");
        }
    } catch (Exception $e) {}
    try {
        $hasCustUpdatedCol = $pdo->query("SHOW COLUMNS FROM `customers` LIKE 'updated_at'")->fetch();
        if (!$hasCustUpdatedCol) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ADD INDEX `idx_customers_updated_at` (`updated_at`)");
        }
    } catch (Exception $e) {}
    try {
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `media_url` MEDIUMTEXT NULL");
    } catch (Exception $e) {}
    try {
        $hasMsgUpdatedCol = $pdo->query("SHOW COLUMNS FROM `messages` LIKE 'updated_at'")->fetch();
        if (!$hasMsgUpdatedCol) {
            $pdo->exec("ALTER TABLE `messages` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, ADD INDEX `idx_messages_updated_at` (`updated_at`)");
        }
        // Targeted Compound Indexing for Messages
        $existingMIndexes = $pdo->query("SHOW INDEX FROM `messages`")->fetchAll(PDO::FETCH_ASSOC);
        $mIdxNames = array_column($existingMIndexes, 'Key_name');
        if (!in_array('idx_messages_cust_id', $mIdxNames)) {
            $pdo->exec("ALTER TABLE `messages` ADD INDEX `idx_messages_cust_id` (`customer_id`, `id` DESC)");
        }
    } catch (Exception $e) {}

    // 5. Chat Conversations & Messages Table (All WhatsApp Values Stored)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `messages` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `message_uid` VARCHAR(100) UNIQUE NULL,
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
            INDEX(`customer_id`),
            INDEX(`account_id`),
            INDEX(`timestamp_epoch`),
            INDEX(`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 5b. Multi-Staff User-Specific Chat Read Status Table (WhatsApp-Style Unread Tracking & Strict Staff Isolation)
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 6. Products Catalog Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `products` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `sku` VARCHAR(50) UNIQUE NOT NULL,
            `parent_sku` VARCHAR(50) NULL,
            `parent_name` VARCHAR(150) NULL,
            `name` VARCHAR(150) NOT NULL,
            `category` VARCHAR(50) NOT NULL,
            `subcategory` VARCHAR(100) NULL,
            `size` VARCHAR(50) NOT NULL,
            `color` VARCHAR(50) NOT NULL,
            `fabric` VARCHAR(100) NULL,
            `specifications` TEXT NULL,
            `custom_attributes` TEXT NULL,
            `price` DECIMAL(10,2) NOT NULL,
            `mrp` DECIMAL(10,2) NULL,
            `physical_stock` INT DEFAULT 0,
            `reserved_stock` INT DEFAULT 0,
            `image` TEXT NULL,
            `description` TEXT NULL,
            `custom_caption` TEXT NULL,
            `account_id` VARCHAR(50) DEFAULT 'account_1',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // Dynamic Alter table to ensure new columns exist if table was already created
    try {
        $existingCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
        $colDefs = [
            'subcategory'    => "ALTER TABLE `products` ADD COLUMN `subcategory` VARCHAR(100) NULL AFTER `category`",
            'fabric'         => "ALTER TABLE `products` ADD COLUMN `fabric` VARCHAR(100) NULL AFTER `color`",
            'mrp'            => "ALTER TABLE `products` ADD COLUMN `mrp` DECIMAL(10,2) NULL AFTER `price`",
            'description'    => "ALTER TABLE `products` ADD COLUMN `description` TEXT NULL AFTER `image`",
            'specifications' => "ALTER TABLE `products` ADD COLUMN `specifications` TEXT NULL AFTER `fabric`",
            'custom_caption' => "ALTER TABLE `products` ADD COLUMN `custom_caption` TEXT NULL AFTER `description`",
            'delivery_note'     => "ALTER TABLE `products` ADD COLUMN `delivery_note` TEXT NULL AFTER `custom_caption`",
            'account_id'        => "ALTER TABLE `products` ADD COLUMN `account_id` VARCHAR(50) DEFAULT 'account_1' AFTER `delivery_note`",
            'parent_sku'        => "ALTER TABLE `products` ADD COLUMN `parent_sku` VARCHAR(50) NULL AFTER `sku`",
            'parent_name'       => "ALTER TABLE `products` ADD COLUMN `parent_name` VARCHAR(150) NULL AFTER `parent_sku`",
            'custom_attributes' => "ALTER TABLE `products` ADD COLUMN `custom_attributes` TEXT NULL AFTER `specifications`"
        ];
        foreach ($colDefs as $cName => $sql) {
            if (!in_array($cName, $existingCols)) {
                $pdo->exec($sql);
            }
        }
    } catch (Exception $e) {
        error_log("Product migration note: " . $e->getMessage());
    }

    // 6.1 Categories Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `categories` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) UNIQUE NOT NULL,
            `icon` VARCHAR(50) DEFAULT 'checkroom',
            `description` TEXT NULL,
            `display_order` INT DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 6.2 Subcategories Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `subcategories` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `category_id` INT NULL,
            `category_name` VARCHAR(100) NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `sku_prefix` VARCHAR(20) NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // Auto-heal subcategories with missing category_id by linking with categories table
    try {
        $pdo->exec("UPDATE `subcategories` s JOIN `categories` c ON s.category_name = c.name SET s.category_id = c.id WHERE s.category_id IS NULL");
    } catch (Exception $e) {}

    // 6.3 Attributes Table (Sizes, Colors, Fabrics, Specifications)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `attributes` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `type` VARCHAR(50) NOT NULL,
            `value` VARCHAR(150) NOT NULL,
            `extra` TEXT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX(`type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 7. Orders Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `orders` (
            `id` VARCHAR(50) PRIMARY KEY,
            `query_id` VARCHAR(50) NULL,
            `customer_id` VARCHAR(50) NOT NULL,
            `customer_name` VARCHAR(100) NOT NULL,
            `items_json` JSON NOT NULL,
            `grand_total` DECIMAL(10,2) NOT NULL,
            `shipping_amount` DECIMAL(10,2) DEFAULT 0.00,
            `advance_payment` DECIMAL(10,2) DEFAULT 0.00,
            `balance_amount` DECIMAL(10,2) DEFAULT 0.00,
            `payment_method` VARCHAR(50) DEFAULT 'COD',
            `payment_status` VARCHAR(30) DEFAULT 'PENDING',
            `order_status` VARCHAR(30) DEFAULT 'PROCESSING',
            `created_by` VARCHAR(100) NULL,
            `notes` TEXT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // Dynamic Alter for Orders Table
    try {
        $existingOrderCols = $pdo->query("SHOW COLUMNS FROM `orders`")->fetchAll(PDO::FETCH_COLUMN);
        $orderColDefs = [
            'shipping_amount' => "ALTER TABLE `orders` ADD COLUMN `shipping_amount` DECIMAL(10,2) DEFAULT 0.00 AFTER `grand_total`",
            'advance_payment' => "ALTER TABLE `orders` ADD COLUMN `advance_payment` DECIMAL(10,2) DEFAULT 0.00 AFTER `shipping_amount`",
            'balance_amount' => "ALTER TABLE `orders` ADD COLUMN `balance_amount` DECIMAL(10,2) DEFAULT 0.00 AFTER `advance_payment`",
            'notes'          => "ALTER TABLE `orders` ADD COLUMN `notes` TEXT NULL AFTER `created_by`"
        ];
        foreach ($orderColDefs as $cName => $sql) {
            if (!in_array($cName, $existingOrderCols)) {
                $pdo->exec($sql);
            }
        }
    } catch (Exception $e) {
        error_log("Orders migration note: " . $e->getMessage());
    }

    // Dynamic Alter for Customers Table
    try {
        $existingCustCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN);
        $custColDefs = [
            'is_dnd'      => "ALTER TABLE `customers` ADD COLUMN `is_dnd` TINYINT(1) DEFAULT 0 AFTER `avatar`",
            'notes'       => "ALTER TABLE `customers` ADD COLUMN `notes` TEXT NULL AFTER `is_dnd`",
            'alt_phone'   => "ALTER TABLE `customers` ADD COLUMN `alt_phone` VARCHAR(30) NULL AFTER `whatsapp`",
            'alt_address' => "ALTER TABLE `customers` ADD COLUMN `alt_address` TEXT NULL AFTER `address`"
        ];
        foreach ($custColDefs as $cName => $sql) {
            if (!in_array($cName, $existingCustCols)) {
                $pdo->exec($sql);
            }
        }
    } catch (Exception $e) {
        error_log("Customers migration note: " . $e->getMessage());
    }

    // 8. Follow-ups Table (Full Lifecycle Tracking & Outcomes)
    $pdo->exec("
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
            `status` ENUM('PENDING', 'COMPLETED', 'CANCELLED') DEFAULT 'PENDING',
            `outcome` ENUM('PENDING', 'INTERESTED', 'NO_RESPONSE', 'FOLLOWUP_AGAIN', 'ORDER_PLACED', 'LOST') DEFAULT 'PENDING',
            `priority` ENUM('LOW', 'NORMAL', 'HIGH', 'URGENT') DEFAULT 'NORMAL',
            `contact_channel` ENUM('WHATSAPP', 'CALL', 'STORE_VISIT') DEFAULT 'WHATSAPP',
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
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // Dynamic Alter for Follow-ups & Queries Schema Migration
    try {
        $existingFuCols = $pdo->query("SHOW COLUMNS FROM `followups`")->fetchAll(PDO::FETCH_COLUMN);
        $fuColDefs = [
            'rescheduled_from_id' => "ALTER TABLE `followups` ADD COLUMN `rescheduled_from_id` VARCHAR(50) NULL AFTER `query_id`",
            'outcome'             => "ALTER TABLE `followups` ADD COLUMN `outcome` ENUM('PENDING', 'INTERESTED', 'NO_RESPONSE', 'FOLLOWUP_AGAIN', 'ORDER_PLACED', 'LOST') DEFAULT 'PENDING' AFTER `status`",
            'priority'            => "ALTER TABLE `followups` ADD COLUMN `priority` ENUM('LOW', 'NORMAL', 'HIGH', 'URGENT') DEFAULT 'NORMAL' AFTER `outcome`",
            'contact_channel'     => "ALTER TABLE `followups` ADD COLUMN `contact_channel` ENUM('WHATSAPP', 'CALL', 'STORE_VISIT') DEFAULT 'WHATSAPP' AFTER `priority`",
            'outcome_notes'       => "ALTER TABLE `followups` ADD COLUMN `outcome_notes` TEXT NULL AFTER `reason`",
            'completed_at'        => "ALTER TABLE `followups` ADD COLUMN `completed_at` DATETIME NULL AFTER `outcome_notes`",
            'is_payment_pending'  => "ALTER TABLE `followups` ADD COLUMN `is_payment_pending` TINYINT(1) NOT NULL DEFAULT 0",
            'payment_amount'      => "ALTER TABLE `followups` ADD COLUMN `payment_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00",
            'shipping_amount'     => "ALTER TABLE `followups` ADD COLUMN `shipping_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `payment_amount`",
            'payment_mode'        => "ALTER TABLE `followups` ADD COLUMN `payment_mode` VARCHAR(50) NULL DEFAULT 'UPI'",
            'advance_payment'     => "ALTER TABLE `followups` ADD COLUMN `advance_payment` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `payment_mode`",
            'payment_due_date'    => "ALTER TABLE `followups` ADD COLUMN `payment_due_date` VARCHAR(50) NULL",
            'payment_notes'       => "ALTER TABLE `followups` ADD COLUMN `payment_notes` TEXT NULL",
            'quoted_items'        => "ALTER TABLE `followups` ADD COLUMN `quoted_items` TEXT NULL"
        ];
        foreach ($fuColDefs as $cName => $sql) {
            if (!in_array($cName, $existingFuCols)) {
                $pdo->exec($sql);
            }
        }

        // Ensure queries table status supports FOLLOW_UP, CONVERTED, LOST, DND and has all payment/callback fields
        $pdo->exec("ALTER TABLE `queries` MODIFY COLUMN `status` VARCHAR(50) DEFAULT 'NEW'");
        $existingQueryCols = $pdo->query("SHOW COLUMNS FROM `queries`")->fetchAll(PDO::FETCH_COLUMN);
        $queryColDefs = [
            'status_notes'        => "ALTER TABLE `queries` ADD COLUMN `status_notes` TEXT NULL AFTER `last_message`",
            'is_payment_pending'  => "ALTER TABLE `queries` ADD COLUMN `is_payment_pending` TINYINT(1) NOT NULL DEFAULT 0",
            'payment_amount'      => "ALTER TABLE `queries` ADD COLUMN `payment_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00",
            'shipping_amount'     => "ALTER TABLE `queries` ADD COLUMN `shipping_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00",
            'payment_mode'        => "ALTER TABLE `queries` ADD COLUMN `payment_mode` VARCHAR(50) NULL DEFAULT 'UPI'",
            'advance_payment'     => "ALTER TABLE `queries` ADD COLUMN `advance_payment` DECIMAL(10,2) NOT NULL DEFAULT 0.00",
            'payment_due_date'    => "ALTER TABLE `queries` ADD COLUMN `payment_due_date` VARCHAR(50) NULL",
            'payment_notes'       => "ALTER TABLE `queries` ADD COLUMN `payment_notes` TEXT NULL",
            'quoted_items'        => "ALTER TABLE `queries` ADD COLUMN `quoted_items` TEXT NULL",
            'callback_date'       => "ALTER TABLE `queries` ADD COLUMN `callback_date` VARCHAR(50) NULL",
            'callback_time'       => "ALTER TABLE `queries` ADD COLUMN `callback_time` VARCHAR(50) NULL DEFAULT '11:00 AM'",
            'status_history'      => "ALTER TABLE `queries` ADD COLUMN `status_history` JSON NULL",
            'customer_name'       => "ALTER TABLE `queries` ADD COLUMN `customer_name` VARCHAR(150) NULL AFTER `customer_id`",
            'customer_phone'      => "ALTER TABLE `queries` ADD COLUMN `customer_phone` VARCHAR(50) NULL AFTER `customer_name`",
            'account_id'          => "ALTER TABLE `queries` ADD COLUMN `account_id` VARCHAR(50) DEFAULT 'account_1'",
            'account_slot'        => "ALTER TABLE `queries` ADD COLUMN `account_slot` VARCHAR(50) DEFAULT 'account_1'"
        ];
        foreach ($queryColDefs as $cName => $sql) {
            if (!in_array($cName, $existingQueryCols)) {
                $pdo->exec($sql);
            }
        }

        // Ensure customers table has DND tracking columns
        $existingCustCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN);
        $custColDefs = [
            'is_dnd'        => "ALTER TABLE `customers` ADD COLUMN `is_dnd` TINYINT(1) DEFAULT 0",
            'dnd_reason'    => "ALTER TABLE `customers` ADD COLUMN `dnd_reason` TEXT NULL",
            'dnd_notes'     => "ALTER TABLE `customers` ADD COLUMN `dnd_notes` TEXT NULL",
            'dnd_marked_by' => "ALTER TABLE `customers` ADD COLUMN `dnd_marked_by` VARCHAR(100) NULL",
            'dnd_timestamp' => "ALTER TABLE `customers` ADD COLUMN `dnd_timestamp` VARCHAR(50) NULL",
            'assigned_to'   => "ALTER TABLE `customers` ADD COLUMN `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED'",
            'account_id'    => "ALTER TABLE `customers` ADD COLUMN `account_id` VARCHAR(50) DEFAULT 'account_1'",
            'account_slot'  => "ALTER TABLE `customers` ADD COLUMN `account_slot` VARCHAR(50) DEFAULT 'account_1'"
        ];
        foreach ($custColDefs as $cName => $sql) {
            if (!in_array($cName, $existingCustCols)) {
                $pdo->exec($sql);
            }
        }

        // Ensure orders table has rich ecommerce and staff assignment columns
        $existingOrderCols = $pdo->query("SHOW COLUMNS FROM `orders`")->fetchAll(PDO::FETCH_COLUMN);
        $orderColDefs = [
            'customer_phone'     => "ALTER TABLE `orders` ADD COLUMN `customer_phone` VARCHAR(30) NULL AFTER `customer_name`",
            'shipping_address'   => "ALTER TABLE `orders` ADD COLUMN `shipping_address` TEXT NULL AFTER `customer_phone`",
            'staff_id'           => "ALTER TABLE `orders` ADD COLUMN `staff_id` VARCHAR(50) NULL AFTER `created_by`",
            'staff_name'         => "ALTER TABLE `orders` ADD COLUMN `staff_name` VARCHAR(100) NULL AFTER `staff_id`",
            'upi_transaction_id' => "ALTER TABLE `orders` ADD COLUMN `upi_transaction_id` VARCHAR(100) NULL AFTER `payment_status`",
            'payment_screenshot' => "ALTER TABLE `orders` ADD COLUMN `payment_screenshot` LONGTEXT NULL AFTER `upi_transaction_id`",
            'cod_advance'        => "ALTER TABLE `orders` ADD COLUMN `cod_advance` DECIMAL(10,2) DEFAULT 0.00 AFTER `grand_total`",
            'cod_balance_due'    => "ALTER TABLE `orders` ADD COLUMN `cod_balance_due` DECIMAL(10,2) DEFAULT 0.00 AFTER `cod_advance`",
            'tracking_number'    => "ALTER TABLE `orders` ADD COLUMN `tracking_number` VARCHAR(100) NULL AFTER `order_status`",
            'courier_name'       => "ALTER TABLE `orders` ADD COLUMN `courier_name` VARCHAR(100) NULL AFTER `tracking_number`",
            'shipping_url'       => "ALTER TABLE `orders` ADD COLUMN `shipping_url` TEXT NULL AFTER `courier_name`"
        ];
        foreach ($orderColDefs as $cName => $sql) {
            if (!in_array($cName, $existingOrderCols)) {
                $pdo->exec($sql);
            }
        }
        $pdo->exec("ALTER TABLE `orders` MODIFY COLUMN `order_status` VARCHAR(50) DEFAULT 'PLACED'");
    } catch (Exception $e) {
        error_log("Schema migration note: " . $e->getMessage());
    }

    // 9. Audit Logs Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `audit_logs` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user` VARCHAR(100) NOT NULL,
            `action` VARCHAR(100) NOT NULL,
            `module` VARCHAR(100) NOT NULL,
            `details` TEXT NOT NULL,
            `timestamp_str` VARCHAR(50) NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 10. Dedicated DND Management & Suppression List Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 11. Auto-Reply Rules Table (For Auto-Reply Hub in WhatsApp Inbox)
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 12. Broadcast Templates Table (For Broadcast Templates in WhatsApp Inbox)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `broadcast_templates` (
            `id` VARCHAR(50) PRIMARY KEY,
            `name` VARCHAR(150) NOT NULL,
            `category` VARCHAR(50) DEFAULT 'MARKETING',
            `body_text` TEXT NOT NULL,
            `image_url` TEXT NULL,
            `button_type` VARCHAR(50) NULL,
            `button_text` VARCHAR(100) NULL,
            `button_url` TEXT NULL,
            `status` VARCHAR(30) DEFAULT 'ACTIVE',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 13. Staff KPI Reports Table (For Staff KPI & Reports)
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 14. Call Masking Settings Table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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
    try {
        $colCheck = $pdo->query("SHOW COLUMNS FROM `masking_settings` LIKE 'call_module_enabled'")->fetch();
        if (!$colCheck) {
            $pdo->exec("ALTER TABLE `masking_settings` ADD COLUMN `call_module_enabled` TINYINT(1) DEFAULT 1 AFTER `id`");
        }
    } catch (Exception $e) {}

    // 15. Call Sessions Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 16. Call Assignments Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 17. Call Activity Logs Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 18. WhatsApp Multilingual Voice Messages Table
    $pdo->exec("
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
            INDEX(`conversation_id`),
            INDEX(`processing_status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 19. WhatsApp Voice Translations Table (STT -> Translate -> TTS Audio Pipeline)
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 20. Call Recordings Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 21. Call Staff Notes Table
    $pdo->exec("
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
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // 22. Call Recording Access Logs Table
    $pdo->exec("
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
            INDEX(`action_type`),
            INDEX(`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 5a-extra. Auto-migrate Edit & Delete tracking columns + audit tables
    $editDeleteCols = [
        'is_edited'  => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `status`",
        'edited_at'  => "DATETIME NULL AFTER `is_edited`",
        'edited_by'  => "VARCHAR(50) NULL AFTER `edited_at`",
        'is_deleted' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `edited_by`",
        'deleted_at' => "DATETIME NULL AFTER `is_deleted`",
        'deleted_by' => "VARCHAR(50) NULL AFTER `deleted_at`"
    ];
    foreach ($editDeleteCols as $col => $def) {
        $chkCol = $pdo->prepare("SHOW COLUMNS FROM `messages` LIKE ?");
        $chkCol->execute([$col]);
        if (!$chkCol->fetch()) {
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

    // Dynamic Alter for Call Sessions (target_staff_id, target_staff_name, WebRTC voice columns)
    try {
        $callSessionCols = $pdo->query("SHOW COLUMNS FROM `call_sessions`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('target_staff_id', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `target_staff_id` VARCHAR(50) DEFAULT NULL AFTER `assigned_staff_name`");
        }
        if (!in_array('target_staff_name', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `target_staff_name` VARCHAR(100) DEFAULT NULL AFTER `target_staff_id`");
        }
        if (!in_array('voice_room_token', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `voice_room_token` VARCHAR(64) DEFAULT NULL AFTER `provider_call_id`");
            $pdo->exec("ALTER TABLE `call_sessions` ADD INDEX `idx_voice_room_token` (`voice_room_token`)");
        }
        if (!in_array('voice_connection_status', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `voice_connection_status` ENUM('PENDING', 'RINGING', 'CONNECTING', 'CONNECTED', 'DISCONNECTED', 'FAILED') DEFAULT 'PENDING' AFTER `status`");
        }
        if (!in_array('recording_status', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `recording_status` ENUM('NOT_STARTED', 'RECORDING', 'PROCESSING', 'COMPLETED', 'FAILED') DEFAULT 'NOT_STARTED' AFTER `duration_seconds`");
        }
        if (!in_array('recording_chunks_count', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `recording_chunks_count` INT DEFAULT 0 AFTER `recording_status`");
        }
        if (!in_array('recording_consent_at', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `recording_consent_at` DATETIME DEFAULT NULL AFTER `recording_chunks_count`");
        }
        if (!in_array('client_user_agent', $callSessionCols)) {
            $pdo->exec("ALTER TABLE `call_sessions` ADD COLUMN `client_user_agent` VARCHAR(255) DEFAULT NULL AFTER `recording_consent_at`");
        }
    } catch (Exception $e) {}

    // Dynamic Alter for Users (preferred_language and status)
    try {
        $existingUserCols = $pdo->query("SHOW COLUMNS FROM `users`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('preferred_language', $existingUserCols)) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `preferred_language` VARCHAR(20) DEFAULT 'ta' AFTER `status`");
        }
        $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `status` VARCHAR(50) DEFAULT 'ACTIVE'");
    } catch (Exception $e) {
        error_log("Users migration note: " . $e->getMessage());
    }

    // Dynamic Alter for Customers (Email, Gender, Age, tags_json)
    try {
        $existingCustCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN);
        $custExtraCols = [
            'email'     => "ALTER TABLE `customers` ADD COLUMN `email` VARCHAR(100) NULL AFTER `whatsapp`",
            'gender'    => "ALTER TABLE `customers` ADD COLUMN `gender` VARCHAR(20) NULL AFTER `email`",
            'age'       => "ALTER TABLE `customers` ADD COLUMN `age` VARCHAR(20) NULL AFTER `gender`",
            'tags_json' => "ALTER TABLE `customers` ADD COLUMN `tags_json` TEXT NULL AFTER `tags`"
        ];
        foreach ($custExtraCols as $cName => $sql) {
            if (!in_array($cName, $existingCustCols)) {
                $pdo->exec($sql);
            }
        }
    } catch (Exception $e) {
        error_log("Customer extra columns migration note: " . $e->getMessage());
    }

    // Dynamic Alter for Broadcast Templates (variables_json)
    try {
        $existingBtCols = $pdo->query("SHOW COLUMNS FROM `broadcast_templates`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('variables_json', $existingBtCols)) {
            $pdo->exec("ALTER TABLE `broadcast_templates` ADD COLUMN `variables_json` JSON NULL AFTER `body_text`");
        }
    } catch (Exception $e) {
        error_log("Broadcast templates migration note: " . $e->getMessage());
    }

    // Dynamic Alter for Audit Logs (Dual Schema: actor, action_type, category, description, ip_address)
    try {
        $existingAuditCols = $pdo->query("SHOW COLUMNS FROM `audit_logs`")->fetchAll(PDO::FETCH_COLUMN);
        $auditColDefs = [
            'actor'        => "ALTER TABLE `audit_logs` ADD COLUMN `actor` VARCHAR(100) NULL AFTER `user`",
            'action_type'  => "ALTER TABLE `audit_logs` ADD COLUMN `action_type` VARCHAR(100) NULL AFTER `action`",
            'category'     => "ALTER TABLE `audit_logs` ADD COLUMN `category` VARCHAR(100) NULL AFTER `module`",
            'description'  => "ALTER TABLE `audit_logs` ADD COLUMN `description` TEXT NULL AFTER `details`",
            'ip_address'   => "ALTER TABLE `audit_logs` ADD COLUMN `ip_address` VARCHAR(50) NULL AFTER `timestamp_str`"
        ];
        foreach ($auditColDefs as $cName => $sql) {
            if (!in_array($cName, $existingAuditCols)) {
                $pdo->exec($sql);
            }
        }
        $pdo->exec("ALTER TABLE `audit_logs` MODIFY COLUMN `user` VARCHAR(100) NULL");
        $pdo->exec("ALTER TABLE `audit_logs` MODIFY COLUMN `action` VARCHAR(100) NULL");
        $pdo->exec("ALTER TABLE `audit_logs` MODIFY COLUMN `module` VARCHAR(100) NULL");
        $pdo->exec("ALTER TABLE `audit_logs` MODIFY COLUMN `details` TEXT NULL");
    } catch (Exception $e) {
        error_log("Audit logs migration note: " . $e->getMessage());
    }

    // Dynamic Alter for Messages & Customers (Comprehensive WhatsApp Storage)
    try {
        $existingMsgCols = $pdo->query("SHOW COLUMNS FROM `messages`")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `sender` VARCHAR(50) NOT NULL DEFAULT 'customer'");
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `direction` ENUM('inbound', 'outbound') NOT NULL DEFAULT 'inbound'");
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `status` VARCHAR(30) DEFAULT 'DELIVERED'");
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `media_type` VARCHAR(50) NULL");
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `media_url` MEDIUMTEXT NULL");
        $pdo->exec("ALTER TABLE `messages` MODIFY COLUMN `text` TEXT NULL");

        if (!in_array('sender_name', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `sender_name` VARCHAR(150) NULL AFTER `sender`");
        if (!in_array('sender_phone', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `sender_phone` VARCHAR(50) NULL AFTER `sender_name`");
        if (!in_array('sender_jid', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `sender_jid` VARCHAR(150) NULL AFTER `sender_phone`");
        if (!in_array('direction', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `direction` ENUM('inbound', 'outbound') DEFAULT 'inbound' AFTER `sender_jid`");
        if (!in_array('message_text', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `message_text` TEXT NULL AFTER `text`");
        if (!in_array('account_id', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `account_id` VARCHAR(50) NULL DEFAULT 'account_1' AFTER `audio_duration`");
        if (!in_array('received_on_number', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `received_on_number` VARCHAR(50) NULL AFTER `account_id`");
        if (!in_array('is_bot', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `is_bot` TINYINT(1) NOT NULL DEFAULT 0 AFTER `received_on_number`");
        if (!in_array('rule_name', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `rule_name` VARCHAR(150) NULL AFTER `is_bot`");
        if (!in_array('rule_id', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `rule_id` VARCHAR(50) NULL AFTER `rule_name`");
        if (!in_array('source', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `source` VARCHAR(50) NULL DEFAULT 'REAL_WHATSAPP_LIVE' AFTER `rule_id`");
        if (!in_array('timestamp_epoch', $existingMsgCols)) $pdo->exec("ALTER TABLE `messages` ADD COLUMN `timestamp_epoch` BIGINT NULL AFTER `source`");

        $existingCustCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if (!in_array('account_id', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `account_id` VARCHAR(50) NULL DEFAULT 'account_1'");
        if (!in_array('account_slot', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `account_slot` VARCHAR(50) NULL DEFAULT 'account_1'");
        if (!in_array('assigned_to', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED'");
        if (!in_array('notes', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `notes` TEXT NULL");
        if (!in_array('last_message', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `last_message` TEXT NULL");
        if (!in_array('last_message_at', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `last_message_at` DATETIME NULL");
        if (!in_array('unread_count', $existingCustCols)) $pdo->exec("ALTER TABLE `customers` ADD COLUMN `unread_count` INT NOT NULL DEFAULT 0");
    } catch (Exception $e) {
        error_log("Messages migration note: " . $e->getMessage());
    }

    // Auto-sync existing DND entries into dnd_records if empty
    try {
        $pdo->exec("
            INSERT INTO `dnd_records` (`customer_id`, `customer_name`, `phone`, `whatsapp`, `query_id`, `reason`, `notes`, `marked_by`, `assigned_to`, `status`, `dnd_timestamp`)
            SELECT 
                c.`id` AS `customer_id`,
                c.`name` AS `customer_name`,
                c.`phone` AS `phone`,
                c.`whatsapp` AS `whatsapp`,
                q.`id` AS `query_id`,
                COALESCE(c.`dnd_reason`, q.`status_notes`, 'Customer not interested in products (Requested DND)') AS `reason`,
                COALESCE(c.`dnd_notes`, q.`status_notes`, '') AS `notes`,
                COALESCE(c.`dnd_marked_by`, 'Super Admin') AS `marked_by`,
                COALESCE(q.`assigned_to`, 'UNASSIGNED') AS `assigned_to`,
                'ACTIVE' AS `status`,
                COALESCE(c.`dnd_timestamp`, DATE_FORMAT(NOW(), '%d %b %Y at %h:%i %p')) AS `dnd_timestamp`
            FROM `customers` c
            LEFT JOIN `queries` q ON q.`customer_id` = c.`id`
            WHERE (c.`is_dnd` = 1 OR q.`status` = 'DND')
              AND NOT EXISTS (SELECT 1 FROM `dnd_records` d WHERE d.`customer_id` = c.`id` AND d.`status` = 'ACTIVE')
        ");
    } catch (Exception $e) {
        error_log("DND records initial sync note: " . $e->getMessage());
    }

    // 14. Populate Default Seeds If Empty
    seedDefaultDataIfEmpty($pdo);
}

function seedDefaultDataIfEmpty($pdo) {
    if (!$pdo) return;

    // 1. Ensure Super Admin user exists so login is never locked out
    $adminCount = $pdo->query("SELECT COUNT(*) FROM `users` WHERE `id` = 'admin' OR `username` = 'admin'")->fetchColumn();
    if ($adminCount == 0) {
        $stmt = $pdo->prepare("
            INSERT INTO `users` (`id`, `username`, `password`, `name`, `role`, `email`, `phone`, `specialization`, `avatar`, `status`, `preferred_language`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $defaultAdminPass = getenv('DEFAULT_ADMIN_PASSWORD') ?: 'admin123';
        $stmt->execute([
            'admin',
            'admin',
            password_hash($defaultAdminPass, PASSWORD_BCRYPT),
            'Super Admin',
            'Admin Manager (Full Control)',
            'admin@grmgarments.com',
            '+91 97896 60115',
            'Full Control',
            'SA',
            'ACTIVE',
            'ta'
        ]);
    }

    // 2. Primary WhatsApp Account Slot (clean configuration)
    $waCount = $pdo->query("SELECT COUNT(*) FROM `whatsapp_accounts`")->fetchColumn();
    if ($waCount == 0) {
        $stmt = $pdo->prepare("
            INSERT INTO `whatsapp_accounts` (`account_slot`, `business_name`, `display_name`, `brand_name`, `phone_number`, `phone_number_id`, `waba_id`, `provider`, `status`, `webhook_url`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            'account_1', 'GRM Garments Business Hub', 'GRM Garments Official', 'Line 1: GRM Business Central', 'Awaiting Link', '109823471928374', '982374619283745', 'QR_CODE_BRIDGE', 'DISCONNECTED', 'http://localhost:8080/webhook.php'
        ]);
    }

    // 3. Primary Call Masking Setting Default
    $maskCount = $pdo->query("SELECT COUNT(*) FROM `masking_settings`")->fetchColumn();
    if ($maskCount == 0) {
        $pdo->exec("
            INSERT INTO `masking_settings` (`id`, `call_module_enabled`, `call_masking_enabled`, `chat_masking_enabled`, `call_timeout_seconds`, `fallback_strategy`, `virtual_company_number`, `eligible_staff_ids`, `recording_enabled`, `updated_by`)
            VALUES (1, 1, 1, 1, 30, 'RETURN_TO_POOL', '+91 97896 60115', 'admin', 1, 'Super Admin');
        ");
    }

    // 4. Default Products & Categories Catalog Seeding
    try {
        $prodCount = (int)$pdo->query("SELECT COUNT(*) FROM `products`")->fetchColumn();
        if ($prodCount === 0) {
            $defaultCategories = [
                ['name' => 'Baby Collection (0–3 Years)', 'slug' => 'baby-collection', 'icon' => 'child_care'],
                ['name' => 'Maternity & Feeding Wear', 'slug' => 'maternity-feeding', 'icon' => 'pregnant_woman'],
                ['name' => 'Newborn Gift Sets (0–6 Months)', 'slug' => 'newborn-gift-sets', 'icon' => 'featured_seasonal_and_gifts'],
                ['name' => 'Kids Everyday Wear (4–5 Years)', 'slug' => 'kids-wear', 'icon' => 'checkroom'],
                ['name' => 'Wholesale & Bulk Bundles', 'slug' => 'wholesale-bulk', 'icon' => 'inventory_2'],
                ['name' => 'Festive & VIP Silk Collection', 'slug' => 'festive-silk', 'icon' => 'loyalty']
            ];
            $catStmt = $pdo->prepare("INSERT IGNORE INTO `categories` (`name`, `slug`, `icon`) VALUES (?, ?, ?)");
            foreach ($defaultCategories as $c) {
                $catStmt->execute([$c['name'], $c['slug'], $c['icon']]);
            }

            $defaultProducts = [
                ['sku' => 'BF-001-PK', 'name' => 'Embroidered Cotton Baby Frock (Pink)', 'category' => 'Baby Collection (0–3 Years)', 'subcategory' => 'Baby Frocks (Embroidered Cotton)', 'size' => '2–3 Years', 'color' => 'Pink', 'fabric' => 'Pure Cotton', 'price' => 599.00, 'mrp' => 699.00, 'stock' => 45, 'img' => 'https://images.unsplash.com/photo-1518831959646-742c3a14ebf7?w=800&auto=format&fit=crop&q=80', 'desc' => 'Bio-washed organic cotton baby frock with delicate hand embroidery and soft lining.'],
                ['sku' => 'BF-001-YL', 'name' => 'Embroidered Cotton Baby Frock (Sunshine Yellow)', 'category' => 'Baby Collection (0–3 Years)', 'subcategory' => 'Baby Frocks (Embroidered Cotton)', 'size' => '1–2 Years', 'color' => 'Sunshine Yellow', 'fabric' => 'Pure Cotton', 'price' => 599.00, 'mrp' => 699.00, 'stock' => 30, 'img' => 'https://images.unsplash.com/photo-1522771930-78848d9293e8?w=800&auto=format&fit=crop&q=80', 'desc' => 'Breathable sunny yellow frock with ruffled sleeves and easy-button back.'],
                ['sku' => 'MD-102-BL', 'name' => 'Pure Cotton Tiered Feeding Gown', 'category' => 'Maternity & Feeding Wear', 'subcategory' => 'Maternity Maxi Feeding Gowns', 'size' => 'L / XL', 'color' => 'Sky Blue', 'fabric' => 'Cotton Rayon', 'price' => 1299.00, 'mrp' => 1499.00, 'stock' => 25, 'img' => 'https://images.unsplash.com/photo-1583846783977-d2b0993d4265?w=800&auto=format&fit=crop&q=80', 'desc' => 'Concealed dual-side feeding zips with flared breathable cotton.'],
                ['sku' => 'MD-103-PK', 'name' => 'Maternity Tiered Cotton Floral Dress', 'category' => 'Maternity & Feeding Wear', 'subcategory' => 'Maternity Maxi Feeding Gowns', 'size' => 'M / L', 'color' => 'Blush Pink', 'fabric' => 'Pure Cotton', 'price' => 1450.00, 'mrp' => 1699.00, 'stock' => 20, 'img' => 'https://images.unsplash.com/photo-1515886657613-9f3515b0c78f?w=800&auto=format&fit=crop&q=80', 'desc' => 'Flowing ankle-length maternity dress with comfort-stretch waist.'],
                ['sku' => 'BB-301-WH', 'name' => 'Newborn 5-Piece Organic Romper Gift Set', 'category' => 'Newborn Gift Sets (0–6 Months)', 'subcategory' => 'Organic Romper Gift Sets', 'size' => '0–6 Months', 'color' => 'Pure White', 'fabric' => '100% Organic Muslin', 'price' => 799.00, 'mrp' => 999.00, 'stock' => 50, 'img' => 'https://images.unsplash.com/photo-1555252333-9f8e92e65df9?w=800&auto=format&fit=crop&q=80', 'desc' => 'Includes 2 rompers, 1 swaddle, cap and mittens in premium gift box.'],
                ['sku' => 'BB-302-SW', 'name' => 'Newborn Organic Muslin Swaddle & Cap Set', 'category' => 'Newborn Gift Sets (0–6 Months)', 'subcategory' => 'Organic Romper Gift Sets', 'size' => '0–6 Months', 'color' => 'Multi Pastel', 'fabric' => 'Muslin Cotton', 'price' => 499.00, 'mrp' => 650.00, 'stock' => 35, 'img' => 'https://images.unsplash.com/photo-1522771739844-6a9f6d5f14af?w=800&auto=format&fit=crop&q=80', 'desc' => 'Gentle pre-washed muslin wrap with knot beanie for newborn comfort.'],
                ['sku' => 'KD-204-YL', 'name' => 'Kids Organic Cotton T-Shirt Set (Pack of 3)', 'category' => 'Kids Everyday Wear (4–5 Years)', 'subcategory' => 'Cotton T-Shirt Packs', 'size' => '4–5 Years', 'color' => 'Multi Color', 'fabric' => 'Combed Cotton', 'price' => 450.00, 'mrp' => 599.00, 'stock' => 60, 'img' => 'https://images.unsplash.com/photo-1519238263530-99bdd11df2ea?w=800&auto=format&fit=crop&q=80', 'desc' => 'Bio-washed organic cotton crew neck t-shirts for daily active wear.'],
                ['sku' => 'KD-205-BL', 'name' => 'Kids Denim Shorts & Cotton Tee Combo', 'category' => 'Kids Everyday Wear (4–5 Years)', 'subcategory' => 'Cotton T-Shirt Packs', 'size' => '4–5 Years', 'color' => 'Navy Blue', 'fabric' => 'Cotton & Stretch Denim', 'price' => 599.00, 'mrp' => 799.00, 'stock' => 40, 'img' => 'https://images.unsplash.com/photo-1519457431-44ccd64a579b?w=800&auto=format&fit=crop&q=80', 'desc' => 'Enzyme washed soft stretch denim shorts paired with printed cotton tee.'],
                ['sku' => 'WS-701-BX', 'name' => 'Wholesale Baby Rompers Bulk Box (50 Pcs Assorted)', 'category' => 'Wholesale & Bulk Bundles', 'subcategory' => 'Wholesale Assorted Cartons', 'size' => '0–24 Months', 'color' => 'Assorted Lot', 'fabric' => 'Cotton Hosiery', 'price' => 8500.00, 'mrp' => 12500.00, 'stock' => 15, 'img' => 'https://images.unsplash.com/photo-1489987707025-afc232f7ea0f?w=800&auto=format&fit=crop&q=80', 'desc' => '50 assorted baby rompers with barcodes and individual polybags.'],
                ['sku' => 'WS-702-BX', 'name' => 'Wholesale Pure Cotton Frocks Bundle (25 Pcs)', 'category' => 'Wholesale & Bulk Bundles', 'subcategory' => 'Wholesale Assorted Cartons', 'size' => '2–5 Years', 'color' => 'Assorted Lot', 'fabric' => 'Pure Cotton', 'price' => 7200.00, 'mrp' => 9999.00, 'stock' => 20, 'img' => 'https://images.unsplash.com/photo-1471286174890-9c112ffca56a?w=800&auto=format&fit=crop&q=80', 'desc' => '25 pieces mixed floral and embroidered cotton frocks for retail resale.'],
                ['sku' => 'GL-505-RD', 'name' => 'Girls Festive Silk Lehenga Choli', 'category' => 'Festive & VIP Silk Collection', 'subcategory' => 'Festive Silk Lehengas & Pattu', 'size' => '6–7 Years', 'color' => 'Ruby Red & Gold', 'fabric' => 'Art Silk & Net', 'price' => 899.00, 'mrp' => 1299.00, 'stock' => 25, 'img' => 'https://images.unsplash.com/photo-1617627143750-d86bc21e42bb?w=800&auto=format&fit=crop&q=80', 'desc' => 'Traditional handcrafted silk lehenga with gold zari border.'],
                ['sku' => 'VIP-901-GL', 'name' => 'Handcrafted Kanjivaram Silk Pattu Pavadai Set', 'category' => 'Festive & VIP Silk Collection', 'subcategory' => 'Festive Silk Lehengas & Pattu', 'size' => '3–4 Years', 'color' => 'Emerald Green & Gold', 'fabric' => 'Kanjivaram Silk', 'price' => 2499.00, 'mrp' => 3299.00, 'stock' => 18, 'img' => 'https://images.unsplash.com/photo-1596755094514-f87e34085b2c?w=800&auto=format&fit=crop&q=80', 'desc' => 'Authentic pure silk woven pattu pavadai with traditional temple motifs.']
            ];

            $pIns = $pdo->prepare("
                INSERT INTO `products` 
                (`sku`, `name`, `category`, `subcategory`, `size`, `color`, `fabric`, `price`, `mrp`, `physical_stock`, `reserved_stock`, `image`, `description`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)
                ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `price`=VALUES(`price`), `physical_stock`=VALUES(`physical_stock`)
            ");
            foreach ($defaultProducts as $dp) {
                $pIns->execute([$dp['sku'], $dp['name'], $dp['category'], $dp['subcategory'], $dp['size'], $dp['color'], $dp['fabric'], $dp['price'], $dp['mrp'], $dp['stock'], $dp['img'], $dp['desc']]);
            }
        }
    } catch (Exception $eProdSeed) {}
}

/**
 * Publish a real-time event to the MySQL `crm_realtime_events` monotonic outbox table.
 * Replaces flat live_*.json files with a single authoritative DB-only event cursor
 * that stays consistent across local, live, Docker, and multi-device clients.
 */
function publishRealtimeEvent($pdo, string $eventType, array $payload): int {
    if (!$pdo) return 0;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($json === false) return 0;
    try {
        $stmt = $pdo->prepare("INSERT INTO `crm_realtime_events` (`event_type`, `payload_json`) VALUES (?, ?)");
        $stmt->execute([$eventType, $json]);
        $eventId = (int)$pdo->lastInsertId();
    } catch (\Throwable $e) {
        // Lazily create table only if it doesn't exist yet (never runs DDL on normal traffic)
        $msg = $e->getMessage();
        if (stripos($msg, 'crm_realtime_events') !== false || stripos($msg, "doesn't exist") !== false || stripos($msg, '42S02') !== false) {
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS `crm_realtime_events` (
                        `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
                        `event_type` VARCHAR(50) NOT NULL,
                        `payload_json` MEDIUMTEXT NOT NULL,
                        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX `idx_rte_type_id` (`event_type`, `id`),
                        INDEX `idx_rte_created` (`created_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
                $stmt = $pdo->prepare("INSERT INTO `crm_realtime_events` (`event_type`, `payload_json`) VALUES (?, ?)");
                $stmt->execute([$eventType, $json]);
                $eventId = (int)$pdo->lastInsertId();
            } catch (\Throwable $eCreate) {
                return 0;
            }
        } else {
            return 0;
        }
    }
    // Lightweight probabilistic cleanup (1% of writes) to keep table compact & indexed
    if ($eventId > 0 && mt_rand(1, 100) === 1) {
        try {
            $pdo->exec("DELETE FROM `crm_realtime_events` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 500");
        } catch (\Throwable $ePrune) {}
    }
    return $eventId;
}



