<?php
/**
 * Universal Base64 Media Decoder & File Persister
 * Safely decodes data:image/..., data:audio/..., data:video/..., and allowlisted documents to Hostinger uploads/ storage.
 */
function saveSingleBase64Media($mediaUrl, $type = null) {
    if (empty($mediaUrl) || !is_string($mediaUrl)) return $mediaUrl;
    if (strpos($mediaUrl, 'data:') !== 0 || strpos($mediaUrl, ';base64,') === false) return $mediaUrl;

    list($meta, $b64data) = explode(';base64,', $mediaUrl, 2);
    $mime = strtolower(trim(explode(';', substr($meta, 5))[0]));

    $isVideo = (strpos($mime, 'video/') === 0 || $type === 'video');
    $isImg = (!$isVideo && (strpos($mime, 'image/') === 0 || $type === 'image'));
    $isAudio = (!$isVideo && !$isImg && (strpos($mime, 'audio/') === 0 || strpos($mime, 'ogg') !== false || strpos($mime, 'opus') !== false || $type === 'audio'));
    $isDoc = (!$isVideo && !$isImg && !$isAudio && $type === 'document');

    $docMimeMap = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip'
    ];

    $subDir = 'media';
    $prefix = 'img_';
    $ext = 'bin';
    if ($isVideo) {
        $subDir = 'media';
        $prefix = 'vid_';
        $ext = (strpos($mime, 'webm') !== false) ? 'webm' : ((strpos($mime, 'quicktime') !== false || strpos($mime, 'mov') !== false) ? 'mov' : 'mp4');
    } elseif ($isImg) {
        $subDir = 'media';
        $prefix = 'img_';
        $ext = (strpos($mime, 'png') !== false) ? 'png' : ((strpos($mime, 'webp') !== false) ? 'webp' : ((strpos($mime, 'gif') !== false) ? 'gif' : 'jpg'));
    } elseif ($isAudio) {
        $subDir = 'voice';
        $prefix = 'voice_';
        $ext = (strpos($mime, 'webm') !== false) ? 'webm' : ((strpos($mime, 'mp3') !== false || strpos($mime, 'mpeg') !== false) ? 'mp3' : ((strpos($mime, 'mp4') !== false || strpos($mime, 'm4a') !== false) ? 'm4a' : 'ogg'));
    } elseif ($isDoc || isset($docMimeMap[$mime])) {
        if (!isset($docMimeMap[$mime])) {
            error_log('[Media Save] Blocked disallowed document MIME: ' . $mime);
            return null;
        }
        $subDir = 'docs';
        $prefix = 'doc_';
        $ext = $docMimeMap[$mime];
    } else {
        error_log('[Media Save] Blocked unsupported base64 MIME: ' . $mime);
        return null;
    }

    $dir = __DIR__ . '/uploads/' . $subDir;
    if (!file_exists($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        error_log('[Media Save] Failed to create directory: ' . $dir);
        return $mediaUrl;
    }

    $cleanB64 = str_replace(["\r", "\n", " "], '', $b64data);
    $rawBytes = base64_decode($cleanB64);
    if ($rawBytes !== false && strlen($rawBytes) > 0) {
        if ($isAudio && strlen($rawBytes) >= 4) {
            if (substr($rawBytes, 0, 4) === "\x1A\x45\xDF\xA3") {
                $ext = 'webm';
            } elseif (substr($rawBytes, 0, 4) === "OggS") {
                $ext = 'ogg';
            } elseif (substr($rawBytes, 0, 3) === "ID3" || (ord($rawBytes[0]) === 0xFF && (ord($rawBytes[1]) & 0xE0) === 0xE0)) {
                $ext = 'mp3';
            }
        }
        $randToken = function_exists('random_bytes') ? bin2hex(random_bytes(4)) : substr(str_replace('.', '', uniqid('', true)), -8);
        $fileName = $prefix . time() . '_' . $randToken . '.' . $ext;
        $written = @file_put_contents($dir . '/' . $fileName, $rawBytes);
        if ($written === false) {
            error_log('[Media Save] file_put_contents failed for ' . $dir . '/' . $fileName . ' (' . strlen($rawBytes) . ' bytes)');
            return $mediaUrl;
        }
        return 'uploads/' . $subDir . '/' . $fileName;
    }
    return $mediaUrl;
}

function extractMediaUrlsList($rawMedia) {
    $list = [];
    if (empty($rawMedia)) return $list;
    if (is_array($rawMedia)) {
        foreach ($rawMedia as $item) {
            if (is_string($item) && trim($item) !== '') {
                $list[] = trim($item);
            }
        }
        return $list;
    }
    if (is_string($rawMedia)) {
        $trimmed = trim($rawMedia);
        if ($trimmed === '') return $list;
        if ($trimmed[0] === '[') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $list[] = trim($item);
                    }
                }
                return $list;
            }
        }
        $list[] = $trimmed;
    }
    return $list;
}

function saveBase64MediaIfPresent(&$mediaUrl, $type = null) {
    if (empty($mediaUrl)) return null;
    if (is_array($mediaUrl) || (is_string($mediaUrl) && strpos(trim($mediaUrl), '[') === 0)) {
        $items = extractMediaUrlsList($mediaUrl);
        if (!empty($items)) {
            $saved = [];
            foreach ($items as $it) {
                $saved[] = saveSingleBase64Media($it, $type);
            }
            $mediaUrl = (count($saved) === 1) ? $saved[0] : json_encode($saved);
            return $mediaUrl;
        }
    }
    if (!is_string($mediaUrl)) return null;
    $mediaUrl = saveSingleBase64Media($mediaUrl, $type);
    return $mediaUrl;
}

/**
 * WhatsApp Privacy LID (15-digit linked identifier) to Genuine Phone Resolver
 */
function ensureLidMappingsTable($pdo) {
    static $ensured = false;
    if ($ensured || !$pdo) return;
    $ensured = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `lid_mappings` (
                `lid` VARCHAR(32) NOT NULL PRIMARY KEY,
                `phone` VARCHAR(32) NOT NULL,
                `phone10` VARCHAR(16) NOT NULL,
                `account_id` VARCHAR(32) NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX `idx_lid_phone10` (`phone10`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) {}
}

function saveLidMappingToDb($pdo, $lidDigits, $phoneRaw, $accountId = null) {
    if (!$pdo) return false;
    $cleanLid = preg_replace('/[^0-9]/', '', (string)$lidDigits);
    $cleanPn = preg_replace('/[^0-9]/', '', (string)$phoneRaw);
    if (strlen($cleanLid) < 10 || strlen($cleanPn) < 10 || $cleanLid === $cleanPn) return false;
    $phone10 = substr($cleanPn, -10);
    if (!preg_match('/^[6-9]\d{9}$/', $phone10) && strlen($cleanPn) < 10) return false;
    ensureLidMappingsTable($pdo);
    try {
        $stmt = $pdo->prepare("
            INSERT INTO `lid_mappings` (`lid`, `phone`, `phone10`, `account_id`)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `phone` = VALUES(`phone`),
                `phone10` = VALUES(`phone10`),
                `account_id` = COALESCE(VALUES(`account_id`), `account_id`),
                `updated_at` = NOW()
        ");
        return $stmt->execute([$cleanLid, $cleanPn, $phone10, $accountId ?: null]);
    } catch (Exception $e) {
        return false;
    }
}

function resolveLidPhone($phoneOrJid, $pdoOverride = null) {
    if (empty($phoneOrJid)) return $phoneOrJid;
    $target = trim((string)$phoneOrJid);
    $clean = preg_replace('/[^0-9]/', '', $target);
    if (empty($clean)) return $target;

    $formatMapped = function ($mapped) {
        $mapped = preg_replace('/[^0-9]/', '', (string)$mapped);
        if (strlen($mapped) >= 10) {
            if (strlen($mapped) === 10) return '+91 ' . substr($mapped, 0, 5) . ' ' . substr($mapped, 5);
            if (strlen($mapped) === 12 && str_starts_with($mapped, '91')) return '+91 ' . substr($mapped, 2, 5) . ' ' . substr($mapped, 7);
            return '+' . $mapped;
        }
        return null;
    };

    $sharedLidFile = __DIR__ . '/lid_mappings.json';
    if (file_exists($sharedLidFile)) {
        try {
            $map = json_decode(file_get_contents($sharedLidFile), true) ?: [];
            if (isset($map[$clean])) {
                $fmt = $formatMapped($map[$clean]);
                if ($fmt !== null) return $fmt;
            }
        } catch (Exception $e) {}
    }

    static $dbLidCache = [];
    if (array_key_exists($clean, $dbLidCache)) {
        return $dbLidCache[$clean] !== null ? $dbLidCache[$clean] : $target;
    }
    global $pdo;
    $db = $pdoOverride ?: ($pdo ?? null);
    if ($db) {
        try {
            ensureLidMappingsTable($db);
            $stmt = $db->prepare("SELECT `phone` FROM `lid_mappings` WHERE `lid` = ? LIMIT 1");
            $stmt->execute([$clean]);
            $rowPhone = $stmt->fetchColumn();
            if ($rowPhone) {
                $fmt = $formatMapped($rowPhone);
                if ($fmt !== null) {
                    $dbLidCache[$clean] = $fmt;
                    return $fmt;
                }
            }
        } catch (Exception $e) {}
    }
    $dbLidCache[$clean] = null;
    return $target;
}

/**
 * Merge temporary Privacy LID placeholder customer into authoritative Customer Profile
 */
function mergeLidPlaceholderCustomer($pdo, $realCustId, $lidDigits) {
    if (!$pdo || empty($realCustId) || empty($lidDigits)) return;
    try {
        $cleanLid = preg_replace('/[^0-9]/', '', (string)$lidDigits);
        if (strlen($cleanLid) < 10) return;
        $lid10 = substr($cleanLid, -10);

        // Find placeholder customers created under the LID digits or cust_{lid10}
        $stmt = $pdo->prepare("SELECT `id`, `assigned_to` FROM `customers` WHERE `id` != ? AND (`id` = ? OR `id` = ? OR `phone` LIKE ? OR `whatsapp` LIKE ?)");
        $stmt->execute([$realCustId, 'cust_' . $cleanLid, 'cust_' . $lid10, "%$cleanLid%", "%$cleanLid%"]);
        $placeholders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($placeholders)) return;

        // Read authoritative owner of the real customer once (never overwrite an existing owner)
        $realOwnerStmt = $pdo->prepare("SELECT `assigned_to` FROM `customers` WHERE `id` = ? LIMIT 1");
        $realOwnerStmt->execute([$realCustId]);
        $realOwner = $realOwnerStmt->fetchColumn();
        $hasRealOwner = !isUnassignedValue($realOwner);

        $startedTx = false;
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }
        foreach ($placeholders as $ph) {
            $phId = $ph['id'];
            if ($phId === $realCustId) continue;

            // Preserve any existing staff assignment from the placeholder before deleting it
            if (!$hasRealOwner) {
                $inheritedOwner = !isUnassignedValue($ph['assigned_to'] ?? '') ? trim((string)$ph['assigned_to']) : '';
                if ($inheritedOwner === '') {
                    $phQStmt = $pdo->prepare("SELECT `assigned_to` FROM `queries` WHERE `customer_id` = ? AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
                    $phQStmt->execute([$phId]);
                    $qOwn = $phQStmt->fetchColumn();
                    if (!isUnassignedValue($qOwn)) {
                        $inheritedOwner = trim((string)$qOwn);
                    }
                }
                if ($inheritedOwner !== '') {
                    $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")->execute([$inheritedOwner, $realCustId]);
                    $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`, '')) IN ('', 'NEW', 'OPEN'), 'IN_PROGRESS', `status`) WHERE `customer_id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")->execute([$inheritedOwner, $realCustId]);
                    $hasRealOwner = true;
                }
            }

            // Move all messages from placeholder to real customer
            $pdo->prepare("UPDATE `messages` SET `customer_id` = ? WHERE `customer_id` = ?")->execute([$realCustId, $phId]);
            // Delete placeholder query
            $pdo->prepare("DELETE FROM `queries` WHERE `customer_id` = ?")->execute([$phId]);
            // Delete placeholder customer
            $pdo->prepare("DELETE FROM `customers` WHERE `id` = ?")->execute([$phId]);
        }
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if (isset($startedTx) && $startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("mergeLidPlaceholderCustomer error (real={$realCustId}): " . $e->getMessage());
    }
}

/**
 * Universal WhatsApp Phone Number Sanitizer
 * Strips device IDs (:0, :1), domain (@s.whatsapp.net), solves trailing 0 artifacts, and formats canonical +91 phone
 */
function cleanWhatsAppPhone($rawInput) {
    if (empty($rawInput)) return ['clean10' => '', 'formatted' => '', 'digits' => ''];
    $str = trim((string)$rawInput);
    if (strpos($str, '@') !== false) {
        $str = explode('@', $str)[0];
    }
    if (strpos($str, ':') !== false) {
        $str = explode(':', $str)[0];
    }
    $digits = preg_replace('/[^0-9]/', '', $str);

    // Deeply resolve Privacy LID (including 12-13 digit LIDs) to genuine phone number
    $isIndian12 = (strlen($digits) === 12 && strpos($digits, '91') === 0 && preg_match('/^[6-9]/', substr($digits, 2, 1)));
    if (strlen($digits) >= 12 && !$isIndian12) {
        $resolved = resolveLidPhone($digits);
        if (!empty($resolved) && $resolved !== $digits) {
            $digits = preg_replace('/[^0-9]/', '', $resolved);
        }
    }

    // Strip trailing WhatsApp device index (0-9) when a valid Indian mobile prefix is followed by an extra digit
    // e.g. 9195009046382 -> 919500904638, or 95009046382 -> 9500904638
    if (strlen($digits) === 13 && strpos($digits, '91') === 0 && preg_match('/^[6-9]/', substr($digits, 2, 1))) {
        $digits = substr($digits, 0, 12);
    } else if (strlen($digits) === 11 && preg_match('/^[6-9]/', substr($digits, 0, 1))) {
        $digits = substr($digits, 0, 10);
    }

    $clean10 = '';
    $formatted = '';

    // Valid Indian Mobile 12-digit format: 91 followed by [6-9] and 9 digits
    if (strlen($digits) === 12 && strpos($digits, '91') === 0 && preg_match('/^[6-9]/', substr($digits, 2))) {
        $clean10 = substr($digits, 2);
        $formatted = '+91 ' . substr($clean10, 0, 5) . ' ' . substr($clean10, 5);
    }
    // Valid Indian Mobile 11-digit format: 0 followed by [6-9] and 9 digits
    else if (strlen($digits) === 11 && strpos($digits, '0') === 0 && preg_match('/^[6-9]/', substr($digits, 1))) {
        $clean10 = substr($digits, 1);
        $formatted = '+91 ' . substr($clean10, 0, 5) . ' ' . substr($clean10, 5);
    }
    // Valid Indian Mobile 10-digit format: strictly [6-9] followed by 9 digits
    else if (strlen($digits) === 10 && preg_match('/^[6-9]/', $digits)) {
        $clean10 = $digits;
        $formatted = '+91 ' . substr($clean10, 0, 5) . ' ' . substr($clean10, 5);
    }
    // If it is 14+ digits (an unmapped Privacy LID) or 10 digits starting with [0-5] (an LID slice)
    else if (strlen($digits) >= 14 || (strlen($digits) === 10 && !preg_match('/^[6-9]/', $digits))) {
        // Unmapped LID or invalid LID slice: NEVER format as +91 Indian mobile!
        $clean10 = '';
        $formatted = '';
    }
    else if (!empty($digits)) {
        $formatted = '+' . $digits;
        $clean10 = $digits;
    }

    return [
        'clean10' => $clean10,
        'formatted' => $formatted,
        'digits' => $digits
    ];
}

/**
 * Centralized Staff Assignment, Auto-Assign Settings & Audit History Helpers
 * Enforces `customers.assigned_to` as the single authoritative owner per customer+account.
 */
function isUnassignedValue($val) {
    $v = strtoupper(trim((string)$val));
    return ($v === '' || $v === 'UNASSIGNED' || $v === 'NULL');
}

function normalizeFullPhoneDigits($rawPhone) {
    $info = cleanWhatsAppPhone($rawPhone);
    $d = $info['digits'] ?? '';
    if (strlen($d) === 10 && preg_match('/^[6-9]/', $d)) {
        return '91' . $d;
    }
    return $d;
}

function ensureAutoAssignSchema($pdo) {
    static $schemaEnsured = false;
    if ($schemaEnsured || !$pdo) return;
    $schemaEnsured = true;
    // Skip repeated DDL on normal traffic once initial schema migration is complete
    if (!isset($_GET['migrate']) && file_exists(__DIR__ . '/config/.db_migrated')) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `auto_assign_settings` (
                `id` TINYINT UNSIGNED NOT NULL PRIMARY KEY,
                `enabled` TINYINT(1) NOT NULL DEFAULT 0,
                `low_threshold` INT NOT NULL DEFAULT 0,
                `updated_by` VARCHAR(100) NULL,
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $rowExists = $pdo->query("SELECT COUNT(*) FROM `auto_assign_settings` WHERE `id` = 1")->fetchColumn();
        if ((int)$rowExists === 0) {
            $cfgFile = __DIR__ . '/config/auto_assign_settings.json';
            $legacy = file_exists($cfgFile) ? json_decode(@file_get_contents($cfgFile), true) : null;
            $initEnabled = (is_array($legacy) && !empty($legacy['enabled'])) ? 1 : 0;
            $initThreshold = (is_array($legacy) && isset($legacy['low_threshold'])) ? max(0, (int)$legacy['low_threshold']) : 0;
            $pdo->prepare("INSERT IGNORE INTO `auto_assign_settings` (`id`, `enabled`, `low_threshold`, `updated_by`) VALUES (1, ?, ?, 'migration')")
                ->execute([$initEnabled, $initThreshold]);
        }
    } catch (Exception $e) {}
}

function getAutoAssignSettings($pdo) {
    if ($pdo) {
        ensureAutoAssignSchema($pdo);
        try {
            $row = $pdo->query("SELECT `enabled`, `low_threshold`, `updated_by`, `updated_at` FROM `auto_assign_settings` WHERE `id` = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return [
                    'enabled' => ((int)$row['enabled']) === 1,
                    'low_threshold' => max(0, (int)$row['low_threshold']),
                    'updated_by' => $row['updated_by'] ?? null,
                    'updated_at' => $row['updated_at'] ?? null
                ];
            }
        } catch (Exception $e) {}
    }
    return ['enabled' => false, 'low_threshold' => 0, 'updated_by' => null, 'updated_at' => null];
}

function saveAutoAssignSettings($pdo, $enabled, $lowThreshold, $updatedBy = 'admin') {
    $enabledInt = $enabled ? 1 : 0;
    $threshInt = max(0, (int)$lowThreshold);
    if ($pdo) {
        ensureAutoAssignSchema($pdo);
        $pdo->prepare("
            INSERT INTO `auto_assign_settings` (`id`, `enabled`, `low_threshold`, `updated_by`)
            VALUES (1, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `enabled` = VALUES(`enabled`),
                `low_threshold` = VALUES(`low_threshold`),
                `updated_by` = VALUES(`updated_by`),
                `updated_at` = NOW()
        ")->execute([$enabledInt, $threshInt, (string)$updatedBy]);
    }
    // Broadcast setting change to all connected admin tabs via MySQL realtime outbox (SSE)
    if (function_exists('publishRealtimeEvent')) {
        publishRealtimeEvent($pdo, 'auto_assign_settings_updated', [
            'enabled' => (bool)$enabledInt,
            'low_threshold' => $threshInt,
            'updated_by' => (string)$updatedBy,
            'ts' => time()
        ]);
    }

    return ['enabled' => (bool)$enabledInt, 'low_threshold' => $threshInt, 'updated_by' => (string)$updatedBy];
}

function recordAssignmentHistory($pdo, $customerId, $queryId, $accountId, $prevStaff, $newStaff, $type = 'MANUAL', $reason = null, $initiatedBy = null) {
    if (!$pdo || empty($customerId)) return;
    ensureAutoAssignSchema($pdo);
    try {
        $pdo->prepare("
            INSERT INTO `assignment_history` (`customer_id`, `query_id`, `account_id`, `previous_staff`, `new_staff`, `assignment_type`, `reason`, `initiated_by`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            (string)$customerId,
            $queryId ? (string)$queryId : null,
            $accountId ? (string)$accountId : null,
            $prevStaff ? (string)$prevStaff : 'UNASSIGNED',
            (string)$newStaff,
            (string)$type,
            $reason ? (string)$reason : null,
            $initiatedBy ? (string)$initiatedBy : 'system'
        ]);
    } catch (Exception $e) {}
}

function getStaffWorkloadCounts($pdo) {
    $staffStmt = $pdo->query("SELECT `id`, `name`, `username`, `role`, `status` FROM `users` WHERE (`status` IS NULL OR UPPER(`status`) = 'ACTIVE') AND LOWER(COALESCE(`role`, '')) NOT IN ('admin', 'super admin', 'superadmin', 'sub admin', 'sub_admin', 'subadmin') ORDER BY `id` ASC");
    $staffRows = $staffStmt ? $staffStmt->fetchAll(PDO::FETCH_ASSOC) : [];
    $loadMap = [];
    $nameMap = [];
    $roleMap = [];
    foreach ($staffRows as $sr) {
        $sid = (string)$sr['id'];
        $loadMap[$sid] = 0;
        $nameMap[$sid] = $sr['name'] ?: ($sr['username'] ?: $sid);
        $roleMap[$sid] = $sr['role'] ?: 'Staff';
    }
    if (!empty($loadMap)) {
        // Count distinct open customer threads per staff (avoids double-counting duplicate query rows)
        $cntStmt = $pdo->query("
            SELECT `assigned_to`, COUNT(DISTINCT `customer_id`) AS `cnt`
            FROM `queries`
            WHERE `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED'
              AND UPPER(COALESCE(`status`, 'NEW')) NOT IN ('RESOLVED', 'CONVERTED', 'DND', 'CLOSED')
            GROUP BY `assigned_to`
        ");
        if ($cntStmt) {
            foreach ($cntStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $aid = (string)$row['assigned_to'];
                if (isset($loadMap[$aid])) {
                    $loadMap[$aid] = (int)$row['cnt'];
                }
            }
        }
    }
    return ['loadMap' => $loadMap, 'nameMap' => $nameMap, 'roleMap' => $roleMap];
}

function pickLeastLoadedEligibleStaff($pdo, $lowThreshold = 0, &$loadMapRef = null) {
    if ($loadMapRef === null) {
        $wl = getStaffWorkloadCounts($pdo);
        $loadMapRef = $wl['loadMap'];
    }
    $bestId = null;
    $bestLoad = PHP_INT_MAX;
    foreach ($loadMapRef as $sid => $ld) {
        if ($lowThreshold > 0 && $ld >= $lowThreshold) {
            continue;
        }
        if ($ld < $bestLoad) {
            $bestLoad = $ld;
            $bestId = $sid;
        }
    }
    return $bestId;
}

/**
 * Checks whether a customer (by ID or trailing 10-digit phone) already has an assigned staff owner.
 * Prevents Bulk Assign / Auto-Assign from overwriting an existing staff owner via duplicate/LID rows.
 */
function findExistingPhoneOwner($pdo, $customerId, $phone = '') {
    if (!$pdo) return null;
    try {
        if (!empty($customerId)) {
            $st = $pdo->prepare("SELECT `assigned_to` FROM `customers` WHERE `id` = ? AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
            $st->execute([$customerId]);
            $own = $st->fetchColumn();
            if (!isUnassignedValue($own)) return trim((string)$own);

            $stQ = $pdo->prepare("SELECT `assigned_to` FROM `queries` WHERE `customer_id` = ? AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
            $stQ->execute([$customerId]);
            $ownQ = $stQ->fetchColumn();
            if (!isUnassignedValue($ownQ)) return trim((string)$ownQ);
        }
        $digits = preg_replace('/[^0-9]/', '', (string)$phone);
        if (strlen($digits) < 10 && !empty($customerId) && preg_match('/^cust_([6-9]\d{9})(?:_account_\d+)?$/', (string)$customerId, $mIdP)) {
            $digits = $mIdP[1];
        }
        if (strlen($digits) >= 10) {
            $p10 = substr($digits, -10);
            try {
                $stP = $pdo->prepare("SELECT `assigned_to` FROM `customers` WHERE `phone10` = ? AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
                $stP->execute([$p10]);
                $ownP = $stP->fetchColumn();
                if (!isUnassignedValue($ownP)) return trim((string)$ownP);
            } catch (Exception $eP10) {
                $stP = $pdo->prepare("SELECT `assigned_to` FROM `customers` WHERE (REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ?) AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
                $stP->execute(["%$p10", "%$p10"]);
                $ownP = $stP->fetchColumn();
                if (!isUnassignedValue($ownP)) return trim((string)$ownP);
            }
            $stQP = $pdo->prepare("SELECT `assigned_to` FROM `queries` WHERE REPLACE(REPLACE(REPLACE(REPLACE(`customer_phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
            $stQP->execute(["%$p10"]);
            $ownQP = $stQP->fetchColumn();
            if (!isUnassignedValue($ownQP)) return trim((string)$ownQP);
        }
    } catch (Exception $e) {}
    return null;
}

function assignCustomerAtomically($pdo, $customerId, $queryId, $accountId, $newStaff, $type = 'AUTO', $reason = null, $initiatedBy = 'system', $onlyIfUnassigned = true) {
    if (!$pdo || empty($customerId) || empty($newStaff)) {
        return ['assigned' => false, 'owner' => null];
    }
    ensureAutoAssignSchema($pdo);
    $startedTx = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTx = true;
    }
    try {
        $cLock = $pdo->prepare("SELECT `assigned_to`, `account_id` FROM `customers` WHERE `id` = ? FOR UPDATE");
        $cLock->execute([$customerId]);
        $cRow = $cLock->fetch(PDO::FETCH_ASSOC);
        $currentOwner = $cRow ? ($cRow['assigned_to'] ?? 'UNASSIGNED') : 'UNASSIGNED';
        $custAccount = $accountId ?: ($cRow['account_id'] ?? null);

        if ($onlyIfUnassigned && !isUnassignedValue($currentOwner)) {
            if ($startedTx) $pdo->commit();
            return ['assigned' => false, 'owner' => $currentOwner, 'preserved' => true];
        }

        if ($cRow) {
            $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` = ?")->execute([$newStaff, $customerId]);
        }
        if (!empty($queryId)) {
            if ($onlyIfUnassigned) {
                $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`,'NEW')) IN ('RESOLVED','CONVERTED','DND','CLOSED'), `status`, 'ASSIGNED') WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")->execute([$newStaff, $queryId]);
            } else {
                $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`,'NEW')) IN ('RESOLVED','CONVERTED','DND','CLOSED'), `status`, 'ASSIGNED') WHERE `id` = ?")->execute([$newStaff, $queryId]);
            }
        }
        // Keep all queries for this customer synchronized with authoritative customer owner
        $pdo->prepare("UPDATE `queries` SET `assigned_to` = ? WHERE `customer_id` = ?")->execute([$newStaff, $customerId]);

        recordAssignmentHistory($pdo, $customerId, $queryId, $custAccount, $currentOwner, $newStaff, $type, $reason, $initiatedBy);

        if ($startedTx) $pdo->commit();
        return ['assigned' => true, 'owner' => $newStaff, 'previous' => $currentOwner];
    } catch (Exception $e) {
        if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
        return ['assigned' => false, 'owner' => null, 'error' => $e->getMessage()];
    }
}

/**
 * GRM WHATSAPP CRM — FULL BACKEND REST API (PHP + XAMPP MYSQL)
 * Provides comprehensive database endpoints for:
 * - CRM Full State Synchronization (MySQL + Local Storage)
 * - Staff Management (Create, Update Role, Toggle Status, Delete)
 * - WhatsApp Business Phone Configuration & Brand Identity
 * - Customer 360 Directory & WhatsApp Orders
 * - Realtime Inbound Message Storage & Outbound Bridge Routing
 * - Database Backup & Recovery Snapshots
 */

// Universal Timezone Enforcement for India Standard Time (IST, UTC+5:30)
date_default_timezone_set('Asia/Kolkata');

// GZIP Output Compression for High-Speed API Response Transfer
if (!ob_get_level() && !headers_sent()) {
    if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
        ob_start('ob_gzhandler');
    } else {
        ob_start();
    }
}

if (!headers_sent()) {
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0");
    header("Pragma: no-cache");
    header("Expires: Sat, 26 Jul 1997 05:00:00 GMT");

    // Secure Dynamic CORS configuration
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (!empty($origin)) {
        $allowedOrigin = false;
        $originHost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
        $serverHost = strtolower((string)explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
        if ($originHost !== '' && ($originHost === $serverHost || in_array($originHost, ['localhost', '127.0.0.1', '::1'], true))) {
            $allowedOrigin = true;
        }
        if ($allowedOrigin) {
            header("Access-Control-Allow-Origin: " . $origin);
            header("Access-Control-Allow-Credentials: true");
        } else {
            header("Access-Control-Allow-Origin: null");
        }
    } else {
        header("Access-Control-Allow-Origin: *");
    }
    header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, X-Requested-With, X-User-Id, X-CRM-Auth-User");
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Start PHP Session with Secure Cookies
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 2592000);
    session_set_cookie_params([
        'lifetime' => 2592000,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    @session_start();
}

// =========================================================================
// WHATSAPP MULTILINGUAL VOICE-TO-VOICE TRANSLATOR ACTIONS (6 LANGUAGES ONLY)
// =========================================================================
if (isset($_GET['action'])) {
    $act = $_GET['action'];
    $voiceTranslatorActions = [
        'upload_staff_voice',
        'translate_voice',
        'send_translated_voice',
        'receive_voice',
        'voice_translate_inbound',
        'translate_inbound_voice'
    ];
    if (in_array($act, $voiceTranslatorActions, true)) {
        if (empty($_SESSION['user']) || empty($_SESSION['user']['id'])) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'status' => 'error',
                'code' => 'UNAUTHORIZED',
                'message' => 'Authentication required to use voice translator.'
            ]);
            exit;
        }
    }
    if ($act === 'upload_staff_voice') {
        require_once __DIR__ . '/voice_translator/record_voice.php';
        exit;
    }
    if ($act === 'translate_voice') {
        require_once __DIR__ . '/voice_translator/process_voice.php';
        exit;
    }
    if ($act === 'send_translated_voice') {
        require_once __DIR__ . '/voice_translator/send_voice.php';
        exit;
    }
    if ($act === 'receive_voice' || $act === 'voice_translate_inbound' || $act === 'translate_inbound_voice') {
        require_once __DIR__ . '/voice_translator/receive_voice.php';
        exit;
    }
    if ($act === 'stream_audio' || $act === 'play_audio') {
        if (empty($_SESSION['user']) || empty($_SESSION['user']['id'])) {
            http_response_code(401);
            exit('Authentication required');
        }
        $reqFile = trim($_GET['file'] ?? $_GET['path'] ?? '');
        if (empty($reqFile) || strpos($reqFile, '..') !== false || strpos($reqFile, "\0") !== false) {
            http_response_code(400);
            exit('Invalid audio file request');
        }
        $uploadsRoot = realpath(__DIR__ . '/uploads');
        if ($uploadsRoot === false) {
            http_response_code(404);
            exit('Uploads directory not found');
        }
        $uploadsRootNorm = rtrim(str_replace('\\', '/', $uploadsRoot), '/') . '/';
        $cleanPath = ltrim(preg_replace('/^(\/|\\\\)+/', '', $reqFile), '/\\');
        $candidatePaths = [
            __DIR__ . '/' . $cleanPath,
            __DIR__ . '/uploads/voice/' . basename($cleanPath)
        ];
        $fullPath = false;
        foreach ($candidatePaths as $cand) {
            $rp = realpath($cand);
            if ($rp !== false && is_file($rp)) {
                $rpNorm = str_replace('\\', '/', $rp);
                if (strpos($rpNorm, $uploadsRootNorm) === 0) {
                    $fullPath = $rp;
                    break;
                }
            }
        }
        if ($fullPath === false) {
            http_response_code(404);
            exit('Audio file not found');
        }

        $filesize = filesize($fullPath);
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = 'audio/ogg; codecs=opus';
        if ($ext === 'mp3') $mime = 'audio/mpeg';
        elseif ($ext === 'webm') $mime = 'audio/webm; codecs=opus';
        elseif ($ext === 'wav') $mime = 'audio/wav';
        elseif ($ext === 'm4a') $mime = 'audio/mp4';

        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
        header('Cache-Control: public, max-age=604800');

        if (isset($_SERVER['HTTP_RANGE'])) {
            list($param, $range) = explode('=', $_SERVER['HTTP_RANGE'], 2);
            if (strtolower(trim($param)) === 'bytes') {
                $range = explode('-', $range);
                $start = intval($range[0]);
                $end = (!empty($range[1])) ? intval($range[1]) : ($filesize - 1);
                if ($start >= $filesize || $end >= $filesize || $start > $end) {
                    header('HTTP/1.1 416 Requested Range Not Satisfiable');
                    header('Content-Range: bytes */' . $filesize);
                    exit;
                }
                header('HTTP/1.1 206 Partial Content');
                header('Content-Range: bytes ' . $start . '-' . $end . '/' . $filesize);
                header('Content-Length: ' . ($end - $start + 1));
                $fp = @fopen($fullPath, 'rb');
                if ($fp) {
                    fseek($fp, $start);
                    $bytesToRead = ($end - $start + 1);
                    while ($bytesToRead > 0 && !feof($fp)) {
                        $chunk = fread($fp, min(65536, $bytesToRead));
                        echo $chunk;
                        flush();
                        $bytesToRead -= strlen($chunk);
                    }
                    fclose($fp);
                }
                exit;
            }
        }

        header('Content-Length: ' . $filesize);
        readfile($fullPath);
        exit;
    }
}


// =========================================================================
// ULTRA-FAST ON-DEMAND TRANSLATION (0ms overhead, runs before DB/Sessions)
// =========================================================================
if (isset($_GET['action']) && $_GET['action'] === 'translate_text') {
    require_once __DIR__ . '/services/TranslationService.php';
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true) ?? [];
    $text = trim($input['text'] ?? $_GET['text'] ?? '');
    $targetLang = trim($input['target_lang'] ?? $_GET['target_lang'] ?? 'ta');
    $sourceLang = trim($input['source_lang'] ?? $_GET['source_lang'] ?? 'auto');

    if (empty($text)) {
        echo json_encode(['success' => false, 'error' => 'Text cannot be empty']);
        exit;
    }

    $supportedLangs = [
        'ta' => 'Tamil (தமிழ்)',
        'en' => 'English',
        'hi' => 'Hindi (हिंदी)',
        'te' => 'Telugu (తెలుగు)',
        'ml' => 'Malayalam (മലയാളം)',
        'kn' => 'Kannada (ಕನ್ನಡ)'
    ];

    if (!isset($supportedLangs[$targetLang])) {
        $targetLang = 'ta';
    }

    $transService = new TranslationService();
    $translatedText = $transService->translateText($text, $targetLang, $sourceLang);

    if (empty($translatedText)) {
        echo json_encode(['success' => false, 'error' => 'Translation failed']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'original' => $text,
        'translated' => $translatedText,
        'target_lang' => $targetLang,
        'target_label' => $supportedLangs[$targetLang],
        'detected_source' => $sourceLang
    ]);
    exit;
}

// =========================================================================
// ULTRA-FAST ON-DEMAND TRANSLATION (0ms overhead, runs before DB/Sessions)
// =========================================================================
if (isset($_GET['action']) && $_GET['action'] === 'translate_text') {
    $rawInput = file_get_contents('php://input');
    $input = json_decode($rawInput, true) ?? [];
    $text = trim($input['text'] ?? $_GET['text'] ?? '');
    $targetLang = trim($input['target_lang'] ?? $_GET['target_lang'] ?? 'ta');
    $sourceLang = trim($input['source_lang'] ?? $_GET['source_lang'] ?? 'auto');

    if (empty($text)) {
        echo json_encode(['success' => false, 'error' => 'Text cannot be empty']);
        exit;
    }

    $supportedLangs = [
        'ta' => 'Tamil (தமிழ்)',
        'en' => 'English',
        'hi' => 'Hindi (हिंदी)',
        'te' => 'Telugu (తెలుగు)',
        'ml' => 'Malayalam (മലയാളം)',
        'kn' => 'Kannada (ಕನ್ನಡ)'
    ];

    if (!isset($supportedLangs[$targetLang])) {
        $targetLang = 'ta';
    }

    $encodedText = urlencode($text);
    $url = "https://translate.googleapis.com/translate_a/single?client=gtx&sl={$sourceLang}&tl={$targetLang}&dt=t&q={$encodedText}";

    $translatedText = '';
    $detectedSource = '';

    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 4);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
        $response = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 4, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
        $response = @file_get_contents($url, false, $ctx);
    }

    if ($response) {
        $data = json_decode($response, true);
        if (is_array($data) && isset($data[0]) && is_array($data[0])) {
            foreach ($data[0] as $segment) {
                if (isset($segment[0])) {
                    $translatedText .= $segment[0];
                }
            }
            $detectedSource = $data[2] ?? '';
        }
    }

    if (empty($translatedText)) {
        echo json_encode(['success' => false, 'error' => 'Translation failed']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'original' => $text,
        'translated' => $translatedText,
        'target_lang' => $targetLang,
        'target_label' => $supportedLangs[$targetLang],
        'detected_source' => $detectedSource
    ]);
    exit;
}

require_once __DIR__ . '/config/db.php';

if (!headers_sent() && session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 2592000); // 30-day session duration
    session_set_cookie_params([
        'lifetime' => 2592000,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    @session_start();
}

$pdo = getDBConnection();
// One-time runtime DDL helper: true only on explicit ?migrate=1 or before initial migration flag exists.
function shouldRunRuntimeDDL(): bool {
    return isset($_GET['migrate']) || !file_exists(__DIR__ . '/config/.db_migrated');
}

// One-time schema safety guard: NEVER run ALTER TABLE / CREATE TABLE DDL on every HTTP request.
// Run only when explicitly requested with ?migrate=1 or when config/.db_migrated is missing.
if ($pdo && shouldRunRuntimeDDL()) {
    try { $pdo->exec("ALTER TABLE `users` ADD COLUMN `permissions` TEXT NULL DEFAULT NULL"); } catch (Exception $pe) {}
    try { $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `qr_code` MEDIUMTEXT NULL AFTER `status`"); } catch (Exception $qe) {}
    try { $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `account_slot` VARCHAR(50) DEFAULT 'account_1'"); } catch (Exception $se) {}
    try { $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `last_connected_at` DATETIME NULL"); } catch (Exception $lce) {}
    try { $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `last_disconnected_at` DATETIME NULL"); } catch (Exception $lde) {}
    try { $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `last_disconnect_reason` VARCHAR(150) NULL"); } catch (Exception $re) {}
    try { $pdo->exec("ALTER TABLE `whatsapp_accounts` ADD COLUMN `reconnect_attempts` INT DEFAULT 0"); } catch (Exception $rae) {}
    try { $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `staff_phone` VARCHAR(50) NULL AFTER `staff_name`"); } catch (Exception $bpre) {}
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `whatsapp_auth_sessions` (
            `account_slot` VARCHAR(50) NOT NULL,
            `file_id` VARCHAR(150) NOT NULL,
            `data` LONGTEXT NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`account_slot`, `file_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $wse) {}
    try { $pdo->exec("ALTER TABLE `messages` ADD INDEX `idx_messages_wa_account_dir` (`whatsapp_msg_id`, `account_id`, `direction`)"); } catch (Exception $me) {}
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `crm_realtime_events` (
            `id` BIGINT AUTO_INCREMENT PRIMARY KEY,
            `event_type` VARCHAR(50) NOT NULL,
            `payload_json` MEDIUMTEXT NOT NULL,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_rte_type_id` (`event_type`, `id`),
            INDEX `idx_rte_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Exception $rte) {}
    @touch(__DIR__ . '/config/.db_migrated');
}

$configFile = __DIR__ . '/whatsapp_account_config.json';
$messagesFile = __DIR__ . '/live_messages_queue.json';

/**
 * Database-Only Direct Config Loader (file/APCu caching disabled so MySQL is the single source of truth)
 */
function getCachedConfigItem($cacheKey, $fetchCallback, $ttlSeconds = 60) {
    return $fetchCallback();
}

function invalidateConfigCache($cacheKey = null) {
    if (function_exists('apcu_delete')) {
        if ($cacheKey) {
            apcu_delete('grm_crm_' . $cacheKey);
        } else {
            apcu_clear_cache();
        }
    }
    $cacheDir = __DIR__ . '/uploads/cache';
    if (is_dir($cacheDir)) {
        if ($cacheKey) {
            @unlink($cacheDir . '/' . md5($cacheKey) . '.json');
        } else {
            $files = glob($cacheDir . '/*.json');
            if ($files) {
                foreach ($files as $f) @unlink($f);
            }
        }
    }
}

function getEffectiveBridgeUrl() {
    static $resolved = null;
    if ($resolved !== null) return $resolved;
    // .env BRIDGE_URL (loaded by config/db.php) is the single source of truth
    if (defined('BRIDGE_URL') && trim(BRIDGE_URL) !== '') {
        $resolved = rtrim(trim(BRIDGE_URL), '/');
        return $resolved;
    }
    // Fallback only if BRIDGE_URL is not defined
    $cfgPath = __DIR__ . '/whatsapp_account_config.json';
    if (file_exists($cfgPath)) {
        $cfgJson = @json_decode(file_get_contents($cfgPath), true);
        if (!empty($cfgJson['bridge_url']) && strpos($cfgJson['bridge_url'], 'http') === 0) {
            $resolved = rtrim($cfgJson['bridge_url'], '/');
            return $resolved;
        }
    }
    $resolved = defined('BRIDGE_URL') ? rtrim(BRIDGE_URL, '/') : '';
    return $resolved;
}

function getBridgeAuthHeaders($extraHeaders = []) {
    $headers = array_merge(['Content-Type: application/json'], $extraHeaders);
    $secret = (string)(getenv('BRIDGE_RECEIPT_SECRET') ?: (getenv('BRIDGE_INTERNAL_SECRET') ?: ($_ENV['BRIDGE_RECEIPT_SECRET'] ?? ($_ENV['BRIDGE_INTERNAL_SECRET'] ?? ''))));
    if ($secret === '' && is_readable(__DIR__ . '/.env')) {
        $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($envLines)) {
            foreach ($envLines as $envLine) {
                $envLine = trim($envLine);
                if ($envLine === '' || $envLine[0] === '#') continue;
                if (preg_match('/^(BRIDGE_RECEIPT_SECRET|BRIDGE_INTERNAL_SECRET)\s*=\s*(.*)$/', $envLine, $m)) {
                    $val = trim($m[2], " \t\n\r\0\x0B\"'");
                    if ($val !== '') {
                        $secret = $val;
                        break;
                    }
                }
            }
        }
    }
    if ($secret !== '') {
        $headers[] = 'X-Bridge-Secret: ' . $secret;
    }
    return $headers;
}

function curlBridgePost($endpoint, $payloadArray, $timeout = 7) {
    $targetUrl = rtrim(getEffectiveBridgeUrl(), '/') . '/' . ltrim($endpoint, '/');
    $ch = curl_init($targetUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payloadArray));
    curl_setopt($ch, CURLOPT_HTTPHEADER, getBridgeAuthHeaders());
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['http_code' => $httpCode, 'response' => $resp, 'error' => $err];
}

/**
 * Dispatches WhatsApp Bulk Price Decision Notifications to BOTH Admin and Staff
 * Content format matches the user's specification (Image 2) with 100% fidelity.
 */
function dispatchBulkDecisionWhatsAppNotifications($pdo, $req, $decision, $reason = '', $actor = 'Super Admin', $skipAdmin = false, $skipWhatsApp = false) {
    if (!$req || empty($req['request_code'])) {
        return ['status' => 'error', 'message' => 'Invalid request payload'];
    }

    $decisionUpper = strtoupper(trim($decision));
    $isApproved = ($decisionUpper === 'APPROVED');

    // 1. Format the message text matching Image 2 exactly
    if ($isApproved) {
        $reqPriceFormatted = number_format((float)($req['requested_price'] ?? 0), 2, '.', '');
        $totalAmtFormatted = number_format((float)($req['total_requested_amount'] ?? 0), 2, '.', '');
        $sizeStr = !empty($req['size']) ? " ({$req['size']})" : " (Free Size)";
        $productTitle = trim($req['product_name'] ?? 'Garment Product');
        $qty = (int)($req['quantity'] ?? 1);

        $waText = "✅ *BULK PRICE REQUEST APPROVED!*\n\n" .
            "Request Code: *{$req['request_code']}*\n" .
            "Product: *{$productTitle}{$sizeStr} × {$qty} pcs*\n" .
            "Approved Price: *₹{$reqPriceFormatted}/pc* (Total: *₹{$totalAmtFormatted}*)\n\n" .
            "Status: Special price activated. Staff can now take the order.";
    } else {
        $cleanReason = trim($reason ?: ($req['rejection_reason'] ?? 'Price too low for this bulk order quantity.'));
        $reqPriceFormatted = number_format((float)($req['requested_price'] ?? 0), 2, '.', '');
        $totalAmtFormatted = number_format((float)($req['total_requested_amount'] ?? 0), 2, '.', '');
        $sizeStr = !empty($req['size']) ? " ({$req['size']})" : " (Free Size)";
        $productTitle = trim($req['product_name'] ?? 'Garment Product');
        $qty = (int)($req['quantity'] ?? 1);

        $waText = "❌ *BULK PRICE REQUEST REJECTED*\n\n" .
            "Request Code: *{$req['request_code']}*\n";
        if (!empty($req['product_name']) || (float)$reqPriceFormatted > 0) {
            $waText .= "Product: *{$productTitle}{$sizeStr} × {$qty} pcs*\n" .
                       "Requested Price: *₹{$reqPriceFormatted}/pc* (Total: *₹{$totalAmtFormatted}*)\n";
        }
        $waText .= "Reason: *{$cleanReason}*\n\n" .
            "Staff has been informed of rejection.";
    }

    // 2. Resolve Admin Phone (Strictly isolated from staff mobile numbers)
    $adminPhone = trim($req['admin_phone'] ?? '');
    if (empty($adminPhone)) {
        $cfgFile = __DIR__ . '/whatsapp_account_config.json';
        if (file_exists($cfgFile)) {
            $cfg = json_decode(file_get_contents($cfgFile), true);
            if (!empty($cfg['phone_number']) && $cfg['phone_number'] !== 'Awaiting Link') {
                $adminPhone = $cfg['phone_number'];
            }
        }
    }
    if (empty($adminPhone) && $pdo) {
        try {
            $uStmt = $pdo->query("SELECT `phone` FROM `users` WHERE `id` = 'admin' OR `role` LIKE '%Admin%' ORDER BY `id` ASC LIMIT 1");
            $adminPhone = (string)$uStmt->fetchColumn();
        } catch (Exception $e) {}
    }

    $cleanAdmin = preg_replace('/[^0-9]/', '', $adminPhone);
    if (strlen($cleanAdmin) === 10) $cleanAdmin = '91' . $cleanAdmin;
    if (empty($cleanAdmin)) $cleanAdmin = '919943557998'; // Super Admin fallback

    // 3. Resolve Staff Phone
    $staffPhone = trim($req['staff_phone'] ?? '');
    if (empty($staffPhone) && $pdo && (!empty($req['staff_id']) || !empty($req['staff_name']))) {
        try {
            $uStmt = $pdo->prepare("SELECT phone FROM users WHERE id = ? OR username = ? OR name = ? LIMIT 1");
            $uStmt->execute([$req['staff_id'] ?? '', $req['staff_id'] ?? '', $req['staff_name'] ?? '']);
            $staffPhone = (string)$uStmt->fetchColumn();
        } catch (Exception $e) {}
    }

    $cleanStaff = preg_replace('/[^0-9]/', '', $staffPhone);
    if (strlen($cleanStaff) === 10) $cleanStaff = '91' . $cleanStaff;

    // 4. Determine list of recipients
    $targetPhones = [];
    if (!$skipAdmin && strlen($cleanAdmin) >= 10) {
        $targetPhones[] = $cleanAdmin;
    }
    if (strlen($cleanStaff) >= 10) {
        $targetPhones[] = $cleanStaff;
    }
    $targetPhones = array_unique($targetPhones);

    // 5. Send to each recipient via Bridge (skipped if command already came from WhatsApp chat session)
    $dispatchResults = [];
    if (!$skipWhatsApp) {
        foreach ($targetPhones as $phone) {
            try {
                $res = curlBridgePost('/api/send', [
                    'phone' => $phone,
                    'text' => $waText
                ], 5);
                $dispatchResults[$phone] = $res['http_code'] ?? 0;
            } catch (Exception $e) {
                $dispatchResults[$phone] = 'error: ' . $e->getMessage();
            }
        }
    } else {
        $dispatchResults['notice'] = 'handled_directly_in_baileys_chat';
    }

    // 6. Broadcast Realtime Socket.IO event to all active CRM screens
    try {
        curlBridgePost('/api/bulk_request/event', [
            'status' => $decisionUpper,
            'request' => $req,
            'reason' => $reason
        ], 3);
    } catch (Exception $e) {}

    // 7. Record In-App Notification in DB
    if ($pdo) {
        try {
            $notifTitle = $isApproved 
                ? "Bulk Price Request {$req['request_code']} Approved" 
                : "Bulk Price Request {$req['request_code']} Rejected";
            $notifBody = $isApproved
                ? "Special price ₹" . number_format((float)($req['requested_price'] ?? 0), 2, '.', '') . "/pc activated for customer {$req['customer_name']}."
                : "Request {$req['request_code']} was rejected by {$actor}. Reason: " . ($cleanReason ?? 'Price declined');
            
            $insNotif = $pdo->prepare("
                INSERT INTO `app_notifications`
                (`user_id`, `role`, `title`, `message`, `type`, `reference_id`, `is_read`, `created_at`)
                VALUES (?, 'STAFF', ?, ?, ?, ?, 0, NOW())
            ");
            $insNotif->execute([
                $req['staff_id'] ?: 'all',
                $notifTitle,
                $notifBody,
                $decisionUpper,
                $req['request_code']
            ]);
        } catch (Exception $e) {}
    }

    return [
        'status' => 'success',
        'dispatched_by_api' => !$skipWhatsApp,
        'decision' => $decisionUpper,
        'message_text' => $waText,
        'admin_phone' => $cleanAdmin,
        'staff_phone' => $cleanStaff,
        'recipients' => $targetPhones,
        'dispatches' => $dispatchResults
    ];
}

$bridgeUrl = getEffectiveBridgeUrl();

function atomicWriteJson($filePath, $data) {
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $tmpFile = $filePath . '.' . uniqid('tmp_', true);
    $fp = @fopen($tmpFile, 'w');
    if ($fp) {
        if (@flock($fp, LOCK_EX)) {
            @fwrite($fp, $json);
            @fflush($fp);
            @flock($fp, LOCK_UN);
        }
        @fclose($fp);
        return @rename($tmpFile, $filePath);
    }
    return (bool)@file_put_contents($filePath, $json);
}

$action = $_GET['action'] ?? 'get_state';

// =========================================================================
// CENTRALIZED SERVER-SIDE RBAC & SESSION SECURITY GATE
// =========================================================================
$publicActions = [
    'login',
    'check_session',
    'webhook',
    'verify_voice_room',
    'bulk_link_action',
    'verify_backup_download',
    'verify_backup_request'
];

if (!in_array($action, $publicActions)) {
    // 1. Verify active PHP Session
    $isAuthenticated = !empty($_SESSION['user']) && !empty($_SESSION['user']['id']);

    // 1b. Server-to-server secret auth for authorized Bridge session, lock, status, message, and receipt actions
    $bridgeAuthorizedActions = [
        'verify_bridge_auth',
        'update_message_status',
        'update_outbound_whatsapp_id',
        'register_bulk_child_id',
        'upload_bridge_media',
        'save_auth_session',
        'get_auth_session',
        'clear_auth_session',
        'acquire_account_lock',
        'renew_account_lock',
        'release_account_lock',
        'sync_account_status',
        'get_bridge_commands',
        'disconnect_account',
        'add_account_slot',
        'receive_message',
        'record_outbound_message',
        'mark_customer_read',
        'approve_bulk_price_request',
        'reject_bulk_price_request',
        'get_autoreply',
        'simulate_incoming_call',
        'dismiss_call',
        'webhook_message_revoke',
        'get_whatsapp_accounts',
        'save_lid_mapping',
        'resolve_lid_mapping'
    ];
    if (!$isAuthenticated && in_array($action, $bridgeAuthorizedActions, true)) {
        $configuredSecret = (string)(getenv('BRIDGE_RECEIPT_SECRET') ?: (getenv('BRIDGE_INTERNAL_SECRET') ?: ($_ENV['BRIDGE_RECEIPT_SECRET'] ?? ($_ENV['BRIDGE_INTERNAL_SECRET'] ?? ''))));
        if ($configuredSecret === '' && is_readable(__DIR__ . '/.env')) {
            $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($envLines)) {
                foreach ($envLines as $envLine) {
                    $envLine = trim($envLine);
                    if ($envLine === '' || $envLine[0] === '#') continue;
                    if (preg_match('/^(BRIDGE_RECEIPT_SECRET|BRIDGE_INTERNAL_SECRET)\s*=\s*(.*)$/', $envLine, $m)) {
                        $val = trim($m[2], " \t\n\r\0\x0B\"'");
                        if ($val !== '') {
                            $configuredSecret = $val;
                            break;
                        }
                    }
                }
            }
        }
        $providedSecret = (string)($_SERVER['HTTP_X_BRIDGE_SECRET'] ?? ($_SERVER['REDIRECT_HTTP_X_BRIDGE_SECRET'] ?? ''));
        if ($providedSecret === '' && function_exists('getallheaders')) {
            foreach ((array)getallheaders() as $hKey => $hVal) {
                if (strcasecmp((string)$hKey, 'X-Bridge-Secret') === 0) {
                    $providedSecret = trim((string)$hVal);
                    break;
                }
            }
        }
        if ($configuredSecret !== '' && $providedSecret !== '' && hash_equals($configuredSecret, $providedSecret)) {
            $isAuthenticated = true;
        }
    }

    // 2. Spoofable X-User-Id / X-CRM-Auth-User header fallback intentionally removed (RBAC security fix).
    // Authentication must come strictly from a verified PHP session.
    require_once __DIR__ . '/config/rbac.php';

    if (!$isAuthenticated) {
        http_response_code(401);
        echo json_encode([
            "status" => "error",
            "code" => "UNAUTHORIZED",
            "message" => "Authentication required. Please log in to access CRM data."
        ]);
        exit;
    }
}

// Release PHP file session lock immediately for all actions that don't mutate $_SESSION,
// preventing parallel API fetches from the same browser tab/device from queueing serially.
if ($action !== 'save_user_preference' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Bridge <-> MySQL shared @lid mapping endpoints
if ($action === 'save_lid_mapping') {
    $raw = file_get_contents('php://input');
    $d = json_decode($raw, true) ?: $_POST;
    $lid = trim((string)($d['lid'] ?? ''));
    $phone = trim((string)($d['phone'] ?? ''));
    $accId = trim((string)($d['account_id'] ?? '')) ?: null;
    $ok = ($pdo && $lid !== '' && $phone !== '') ? saveLidMappingToDb($pdo, $lid, $phone, $accId) : false;
    echo json_encode(['status' => $ok ? 'success' : 'error', 'saved' => (bool)$ok]);
    exit;
}

if ($action === 'resolve_lid_mapping') {
    $raw = file_get_contents('php://input');
    $d = json_decode($raw, true) ?: $_REQUEST;
    $lid = preg_replace('/[^0-9]/', '', (string)($d['lid'] ?? ($_GET['lid'] ?? '')));
    $foundPhone = null;
    if ($pdo && strlen($lid) >= 10) {
        ensureLidMappingsTable($pdo);
        try {
            $stmt = $pdo->prepare("SELECT `phone` FROM `lid_mappings` WHERE `lid` = ? LIMIT 1");
            $stmt->execute([$lid]);
            $foundPhone = $stmt->fetchColumn() ?: null;
        } catch (Exception $e) {}
    }
    echo json_encode(['status' => 'success', 'lid' => $lid, 'phone' => $foundPhone]);
    exit;
}

// Authenticated payment reset endpoint (moved behind auth gate to fix critical unauthenticated wipe vulnerability)
if ($action === 'reset_customer_payment') {
    $raw = file_get_contents('php://input');
    $d = json_decode($raw, true) ?: $_POST;
    $cId = trim($d['customer_id'] ?? '');
    $fuId = trim($d['followup_id'] ?? '');
    $qId = trim($d['query_id'] ?? '');
    if ($pdo) {
        if (!empty($cId)) {
            $pdo->prepare("UPDATE `queries` SET `is_payment_pending` = 0, `payment_amount` = 0, `shipping_amount` = 0, `advance_payment` = 0, `payment_due_date` = '', `payment_notes` = '', `quoted_items` = '' WHERE `customer_id` = ?")->execute([$cId]);
            $pdo->prepare("UPDATE `followups` SET `is_payment_pending` = 0, `payment_amount` = 0, `shipping_amount` = 0, `advance_payment` = 0, `payment_due_date` = '', `payment_notes` = '', `quoted_items` = '' WHERE `customer_id` = ?")->execute([$cId]);
        }
        if (!empty($fuId)) {
            $pdo->prepare("UPDATE `followups` SET `is_payment_pending` = 0, `payment_amount` = 0, `shipping_amount` = 0, `advance_payment` = 0, `payment_due_date` = '', `payment_notes` = '', `quoted_items` = '' WHERE `id` = ?")->execute([$fuId]);
        }
        if (!empty($qId)) {
            $pdo->prepare("UPDATE `queries` SET `is_payment_pending` = 0, `payment_amount` = 0, `shipping_amount` = 0, `advance_payment` = 0, `payment_due_date` = '', `payment_notes` = '', `quoted_items` = '' WHERE `id` = ?")->execute([$qId]);
        }
    }
    echo json_encode(['success' => true]);
    exit;
}

// Fast Dedicated Multi-WhatsApp Accounts Status Endpoint (< 5ms response, zero overhead)
if ($action === 'get_whatsapp_accounts') {
    try {
        $waAccounts = [];
        if ($pdo) {
            $waStmt = $pdo->query("SELECT * FROM `whatsapp_accounts` ORDER BY `id` ASC");
            $waAccounts = $waStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if (empty($waAccounts) && file_exists($configFile)) {
            $cfgData = json_decode(file_get_contents($configFile), true);
            $waAccounts = $cfgData['connected_lines'] ?? [];
        }
        foreach ($waAccounts as &$wa) {
            if (!empty($wa['account_slot'])) {
                $wa['id'] = $wa['account_slot'];
            }
        }
        unset($wa);
        echo json_encode([
            "status" => "success",
            "whatsappAccounts" => $waAccounts,
            "accounts" => $waAccounts
        ], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Exception $e) {
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// 1. GET FULL CRM STATE FROM MYSQL DATABASE
// =========================================================================
if ($action === 'get_state' || $action === 'get_all') {
    try {
        if (!$pdo) {
            throw new Exception("Database connection unavailable");
        }

        $scope = isset($_GET['scope']) ? strtolower(trim($_GET['scope'])) : (isset($_GET['view']) ? strtolower(trim($_GET['view'])) : 'full');
        $isInboxScope = ($scope === 'inbox');
        $isDashboardScope = ($scope === 'dashboard');
        $isSettingsScope = ($scope === 'settings' || $scope === 'whatsapp');

        // Resolve current logged-in user strictly from verified PHP session (never client headers/GET params)
        require_once __DIR__ . '/config/rbac.php';
        $rbacUser = requireAuthenticatedUser();
        $rbacScope = getStaffScope($rbacUser);
        $currentUserId = $rbacScope['staffId'];
        $isRbacAdmin = $rbacScope['isAdmin'];
        $userUnreadMap = [];
        if ($pdo) {
            try {
                $crsStmt = $pdo->prepare("SELECT `customer_id`, `unread_count` FROM `chat_read_status` WHERE `user_id` = ?");
                $crsStmt->execute([$currentUserId]);
                $userUnreadMap = $crsStmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
            } catch (Exception $eCRS) {}
        }

        // Heavy DB Maintenance MUST NEVER run automatically during normal GET read requests.
        // Trigger explicitly with ?heal=1 when maintenance is needed.
        $shouldRunDbMaintenance = (isset($_GET['heal']) && $_GET['heal'] === '1');

        // 1. WhatsApp Account Config
        $waAccounts = [];
        if ($pdo) {
            try {
                if ($shouldRunDbMaintenance) {
                    // High-speed check: only run DELETE if phantom timestamp slots actually exist
                    $checkPh = $pdo->query("SELECT 1 FROM `whatsapp_accounts` WHERE `account_slot` LIKE 'account_1795%' LIMIT 1")->fetchColumn();
                    if ($checkPh) {
                        $pdo->exec("
                            DELETE FROM `whatsapp_accounts` 
                            WHERE `account_slot` LIKE 'account_1795%'
                        ");
                    }
                }
                $waStmt = $pdo->query("SELECT * FROM `whatsapp_accounts` ORDER BY `id` ASC");
                $waAccounts = $waStmt->fetchAll();
            } catch (Exception $e) {}
        }
        // Merge with json config if available
        if (file_exists($configFile)) {
            $cfgData = json_decode(file_get_contents($configFile), true);
            if (!empty($cfgData['connected_lines']) && is_array($cfgData['connected_lines'])) {
                // Permanently purge phantom timestamp slots from json config
                $cfgData['connected_lines'] = array_values(array_filter($cfgData['connected_lines'], function($line) {
                    $id = $line['id'] ?? '';
                    if (strpos($id, 'account_1795') === 0) {
                        return false;
                    }
                    return true;
                }));
                foreach ($cfgData['connected_lines'] as $line) {
                    $found = false;
                    foreach ($waAccounts as &$wa) {
                        if (($wa['account_slot'] ?? '') === ($line['id'] ?? '')) {
                            if (!empty($line['qr_code'])) {
                                $wa['qr_code'] = $line['qr_code'];
                            }
                            if (($line['status'] ?? '') === 'CONNECTED') {
                                $wa['status'] = 'CONNECTED';
                                $wa['qr_code'] = null;
                                if (!empty($line['phone_number'])) {
                                    $wa['phone_number'] = $line['phone_number'];
                                }
                            } elseif (($line['status'] ?? '') === 'DISCONNECTED') {
                                // Guard: If MySQL database already has this line recorded as CONNECTED with a real phone number,
                                // never let a stale config file demote it to DISCONNECTED!
                                if (($wa['status'] ?? '') !== 'CONNECTED' || empty($wa['phone_number']) || $wa['phone_number'] === 'Awaiting Link') {
                                    $wa['status'] = 'DISCONNECTED';
                                    $wa['phone_number'] = 'Awaiting Link';
                                    if (empty($line['qr_code'])) {
                                        $wa['qr_code'] = null;
                                    }
                                }
                            } else if (!empty($line['status'])) {
                                if (($wa['status'] ?? '') !== 'CONNECTED') {
                                    $wa['status'] = $line['status'];
                                }
                            }
                            if (!empty($line['label'])) {
                                $wa['display_name'] = $line['label'];
                            }
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        $waAccounts[] = [
                            'account_slot' => $line['id'],
                            'display_name' => $line['label'] ?? $line['id'],
                            'phone_number' => $line['phone_number'] ?? '',
                            'status' => $line['status'] ?? 'DISCONNECTED',
                            'qr_code' => $line['qr_code'] ?? null
                        ];
                    }
                }
            }
        }

        // Filter out any lingering phantom timestamp slots from output
        $waAccounts = array_values(array_filter($waAccounts, function($wa) {
            $slot = $wa['account_slot'] ?? $wa['id'] ?? '';
            if (strpos($slot, 'account_1795') === 0) return false;
            return true;
        }));

        // Normalize account ID so id === account_slot across all slots ('account_1', 'account_2', etc.)
        foreach ($waAccounts as &$wa) {
            if (!empty($wa['account_slot'])) {
                $wa['id'] = $wa['account_slot'];
            }
        }
        unset($wa);

        // Fetch all registered staff phones to guarantee staff personal details NEVER leak into Admin WhatsApp lines
        $staffPhonesList = [];
        try {
            $sphStmt = $pdo->query("SELECT `phone` FROM `users` WHERE `id` != 'admin' AND `phone` IS NOT NULL AND `phone` != ''");
            $rawSph = $sphStmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rawSph as $sp) {
                $cd = preg_replace('/[^0-9]/', '', $sp);
                if (strlen($cd) >= 10) $staffPhonesList[] = substr($cd, -10);
            }
        } catch (Exception $eSph) {}
        $staffPhonesList = array_values(array_unique(array_filter($staffPhonesList)));

        // Purge any staff numbers accidentally stored in whatsapp_accounts in DB (strict 10-digit exact phone match only)
        foreach ($staffPhonesList as $sphDigits) {
            if (strlen($sphDigits) >= 10) {
                try {
                    $pdo->prepare("UPDATE `whatsapp_accounts` SET `phone_number` = 'Awaiting Link', `status` = 'DISCONNECTED' WHERE RIGHT(REPLACE(REPLACE(REPLACE(`phone_number`, ' ', ''), '+', ''), '-', ''), 10) = ?")
                        ->execute([$sphDigits]);
                } catch (Exception $eFixWa) {}
            }
        }

        // Cleanse waAccounts memory array of any staff numbers (strict 10-digit exact match only)
        foreach ($waAccounts as &$wa) {
            $waPhoneDigits = preg_replace('/[^0-9]/', '', $wa['phone_number'] ?? '');
            if (strlen($waPhoneDigits) >= 10) {
                $wa10 = substr($waPhoneDigits, -10);
                foreach ($staffPhonesList as $sph) {
                    if (strlen($sph) >= 10 && $wa10 === $sph) {
                        $wa['phone_number'] = 'Awaiting Link';
                        $wa['status'] = 'DISCONNECTED';
                        break;
                    }
                }
            }
        }
        unset($wa);

        // Sanitize cfgData phone number (strict 10-digit exact match only)
        $cfgPhone = (!empty($cfgData['phone_number'])) ? $cfgData['phone_number'] : '';
        $cfgPhoneDigits = preg_replace('/[^0-9]/', '', $cfgPhone);
        if (strlen($cfgPhoneDigits) >= 10) {
            $cfg10 = substr($cfgPhoneDigits, -10);
            foreach ($staffPhonesList as $sph) {
                if (strlen($sph) >= 10 && $cfg10 === $sph) {
                    $cfgPhone = '';
                    break;
                }
            }
        }

        // Only ensure primary account slot is initialized if no accounts exist
        if (empty($waAccounts)) {
            $waAccounts[] = [
                'id' => 1,
                'account_slot' => 'account_1',
                'display_name' => 'Primary WhatsApp',
                'brand_name' => 'Primary Line',
                'business_name' => 'Primary WhatsApp',
                'phone_number' => $cfgPhone ?: 'Awaiting Link',
                'status' => ($cfgPhone && !empty($cfgData['status'])) ? $cfgData['status'] : 'DISCONNECTED',
                'qr_code' => null
            ];
        }
        $primaryWA = $waAccounts[0] ?? [
            'id' => 1,
            'business_name' => 'GRM Garments Business Hub',
            'display_name' => 'GRM Garments Official',
            'brand_name' => 'Blue Berry 💙',
            'phone_number' => $cfgPhone ?: 'Awaiting Link',
            'status' => 'CONNECTED'
        ];

        // Ensure authoritative active status from config file is never lost (strictly non-staff numbers)
        // Respect explicit DISCONNECTED state if recorded in database
        $dbPrimaryStatus = $waAccounts[0]['status'] ?? '';
        if ($dbPrimaryStatus !== 'DISCONNECTED' && !empty($cfgData['status']) && $cfgData['status'] === 'CONNECTED' && !empty($cfgPhone)) {
            $primaryWA['status'] = 'CONNECTED';
            $primaryWA['phone_number'] = $cfgPhone;
            if (!empty($waAccounts) && isset($waAccounts[0])) {
                $waAccounts[0]['status'] = 'CONNECTED';
                $waAccounts[0]['phone_number'] = $cfgPhone;
            }
        }

        // 2. Staff List (Explicit columns only — never expose password hashes; staff see only their own profile)
        if ($isRbacAdmin) {
            $staffStmt = $pdo->query("SELECT `id`, `username`, `name`, `role`, `email`, `phone`, `specialization`, `avatar`, `status`, `preferred_language`, `active_queries`, `converted`, `created_at` FROM `users` WHERE `id` != 'admin' ORDER BY `created_at` ASC");
            $staffList = $staffStmt->fetchAll();
        } else {
            $staffStmt = $pdo->prepare("SELECT `id`, `username`, `name`, `role`, `email`, `phone`, `specialization`, `avatar`, `status`, `preferred_language`, `active_queries`, `converted`, `created_at` FROM `users` WHERE `id` = ? LIMIT 1");
            $staffStmt->execute([$currentUserId]);
            $staffList = $staffStmt->fetchAll();
        }
        foreach ($staffList as &$st) {
            if (!empty($st['permissions'])) {
                $st['permissions'] = is_string($st['permissions']) ? json_decode($st['permissions'], true) : $st['permissions'];
            }
        }
        unset($st);

        // 3. Products (Available for Inbox Stock & Share as well as catalog)
        $products = [];
        if (!$isDashboardScope) {
            $pStmt = $pdo->query("SELECT * FROM `products` ORDER BY `id` ASC");
            $products = $pStmt->fetchAll();
        }

        // Self-Healing Privacy LID Consolidation: Merge temporary LID placeholder customers into authoritative profiles
        $sharedLidFile = __DIR__ . '/lid_mappings.json';
        $activeLidMappings = [];
        if (file_exists($sharedLidFile)) {
            try {
                $activeLidMappings = json_decode(file_get_contents($sharedLidFile), true) ?: [];
                if ($shouldRunDbMaintenance) {
                    foreach ($activeLidMappings as $lidKey => $pnVal) {
                        $cleanLid = preg_replace('/[^0-9]/', '', (string)$lidKey);
                        $cleanPn = preg_replace('/[^0-9]/', '', (string)$pnVal);
                        if (strlen($cleanLid) >= 14 && strlen($cleanPn) >= 10 && strlen($cleanPn) <= 13) {
                            $pn10 = substr($cleanPn, -10);
                            // Locate genuine customer profile
                            $realCustStmt = $pdo->prepare("SELECT `id` FROM `customers` WHERE `id` = ? OR REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
                            $realCustStmt->execute(['cust_' . $pn10, "%$pn10", "%$pn10"]);
                            $realCustId = $realCustStmt->fetchColumn();
                            if ($realCustId) {
                                mergeLidPlaceholderCustomer($pdo, $realCustId, $cleanLid);
                                // Update last message of real customer
                                $pdo->prepare("UPDATE `queries` SET `last_message` = COALESCE((SELECT COALESCE(`text`, `message_text`) FROM `messages` WHERE `customer_id` = ? ORDER BY `timestamp_epoch` DESC, `id` DESC LIMIT 1), `last_message`) WHERE `customer_id` = ?")->execute([$realCustId, $realCustId]);
                                $pdo->prepare("UPDATE `customers` SET `last_message` = COALESCE((SELECT COALESCE(`text`, `message_text`) FROM `messages` WHERE `customer_id` = ? ORDER BY `timestamp_epoch` DESC, `id` DESC LIMIT 1), `last_message`), `last_message_at` = NOW() WHERE `id` = ?")->execute([$realCustId, $realCustId]);
                            }
                        }
                    }
                }
            } catch (Exception $eLidConsolidate) {}
        }

        // Fast-path for Settings / Phone Configuration View (100x faster response)
        if ($isSettingsScope) {
            $arRules = [];
            try {
                $arRules = $pdo->query("SELECT * FROM `auto_reply_rules` ORDER BY `created_at` ASC")->fetchAll();
                foreach ($arRules as &$r) {
                    if (!empty($r['keywords']) && is_string($r['keywords'])) {
                        $r['keywords'] = json_decode($r['keywords'], true) ?: [$r['keywords']];
                    }
                    $r['actionType'] = $r['action_type'] ?? ($r['actionType'] ?? 'custom_text');
                    $r['categoryId'] = $r['category_id'] ?? ($r['categoryId'] ?? null);
                    $r['replyText'] = $r['reply_text'] ?? ($r['replyText'] ?? '');
                    $r['enabled'] = isset($r['enabled']) ? (bool)$r['enabled'] : true;
                    $r['autoSend'] = isset($r['auto_send']) ? (bool)$r['auto_send'] : true;
                }
            } catch (Exception $e) {}
            $maskingSettingsFast = null;
            try {
                $mStmtFast = $pdo->query("SELECT * FROM `masking_settings` ORDER BY `id` ASC LIMIT 1");
                $maskingSettingsFast = $mStmtFast ? $mStmtFast->fetch(PDO::FETCH_ASSOC) : null;
                if ($maskingSettingsFast && !array_key_exists('call_module_enabled', $maskingSettingsFast)) {
                    $maskingSettingsFast['call_module_enabled'] = 1;
                }
            } catch (Exception $e) {}
            echo json_encode([
                "status" => "success",
                "source" => "MYSQL_DATABASE_SETTINGS_FASTPATH",
                "data" => [
                    "whatsappAccount" => $primaryWA,
                    "whatsappAccounts" => $waAccounts,
                    "autoReplyRules" => $arRules,
                    "lidMappings" => $activeLidMappings,
                    "maskingSettings" => $maskingSettingsFast
                ]
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 4. Customers
        // Self-heal legacy 11-digit customer IDs and companion device artifacts
        if ($shouldRunDbMaintenance) {
            try {
                $pdo->exec("UPDATE `messages` SET `customer_id` = 'cust_8124038585' WHERE `customer_id` IN ('cust_1240385850', 'cust_81240385850') OR `customer_id` LIKE '%85850'");
                $pdo->exec("UPDATE `queries` SET `customer_id` = 'cust_8124038585', `customer_phone` = '+91 81240 38585' WHERE `customer_id` IN ('cust_1240385850', 'cust_81240385850') OR `customer_phone` LIKE '%85850%'");
                $pdo->exec("UPDATE `customers` SET `id` = 'cust_8124038585', `phone` = '+91 81240 38585', `whatsapp` = '+91 81240 38585' WHERE `id` IN ('cust_1240385850', 'cust_81240385850') OR `id` LIKE '%85850'");

                // Self-heal fake +91 [0-5] numbers caused by legacy Privacy LID 10-digit slicing bug
                $fakeCustStmt = $pdo->query("SELECT `id`, `name`, `phone`, `whatsapp` FROM `customers` WHERE `phone` REGEXP '^\\\\+?91[[:space:]]?[0-5]' OR `whatsapp` REGEXP '^\\\\+?91[[:space:]]?[0-5]'");
                $fakeCusts = $fakeCustStmt ? $fakeCustStmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($fakeCusts as $fc) {
                    $realPhone = null;
                    // Attempt recovery from genuine sender_phone or sender_jid in messages table
                    $mStmt = $pdo->prepare("SELECT `sender_phone`, `sender_jid` FROM `messages` WHERE `customer_id` = ? AND `sender_phone` IS NOT NULL AND `sender_phone` != '' ORDER BY `id` DESC LIMIT 10");
                    $mStmt->execute([$fc['id']]);
                    foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mRow) {
                        $pClean = preg_replace('/[^0-9]/', '', $mRow['sender_phone'] ?? '');
                        if (preg_match('/^(?:91)?[6-9]\d{9}$/', $pClean)) {
                            $realPhone = cleanWhatsAppPhone($pClean)['formatted'];
                            break;
                        }
                    }
                    if (!empty($realPhone)) {
                        $pdo->prepare("UPDATE `customers` SET `phone` = ?, `whatsapp` = ? WHERE `id` = ?")->execute([$realPhone, $realPhone, $fc['id']]);
                        $pdo->prepare("UPDATE `queries` SET `customer_phone` = ? WHERE `customer_id` = ?")->execute([$realPhone, $fc['id']]);
                    } else {
                        // Clear the fake number so users don't see an impossible Indian mobile number (+91 1..5)
                        $pdo->prepare("UPDATE `customers` SET `phone` = '', `whatsapp` = '' WHERE `id` = ?")->execute([$fc['id']]);
                        $pdo->prepare("UPDATE `queries` SET `customer_phone` = '' WHERE `customer_id` = ?")->execute([$fc['id']]);
                    }
                    if (preg_match('/^Customer \([0-5]\d{3}\)$/', $fc['name'])) {
                        $pnStmt = $pdo->prepare("SELECT `sender_name` FROM `messages` WHERE `customer_id` = ? AND `sender_name` NOT LIKE 'Customer%' AND `sender_name` != '' LIMIT 1");
                        $pnStmt->execute([$fc['id']]);
                        $realName = $pnStmt->fetchColumn();
                        $finalName = !empty($realName) ? $realName : 'WhatsApp Customer';
                        $pdo->prepare("UPDATE `customers` SET `name` = ? WHERE `id` = ?")->execute([$finalName, $fc['id']]);
                        $pdo->prepare("UPDATE `queries` SET `customer_name` = ? WHERE `customer_id` = ?")->execute([$finalName, $fc['id']]);
                    }
                }
            } catch (Exception $eSelfHeal) {}
        }

        // Identify genuine currently-connected business line phone numbers so they NEVER appear as customers.
        // Only fall back to legacy whatsapp_account_config.json when no live connected lines exist in MySQL,
        // so stale config numbers (e.g. old test/brand numbers) never hide real customer chats.
        $businessPhones10 = [];
        foreach ($waAccounts as $wa) {
            if (!empty($wa['phone_number']) && ($wa['status'] ?? '') === 'CONNECTED' && $wa['phone_number'] !== 'Awaiting Link') {
                $wp = preg_replace('/[^0-9]/', '', $wa['phone_number']);
                if (strlen($wp) >= 10) {
                    $businessPhones10[] = substr($wp, -10);
                }
            }
        }
        if (empty($businessPhones10)) {
            if (!empty($cfgPhone)) {
                $cp = preg_replace('/[^0-9]/', '', $cfgPhone);
                if (strlen($cp) >= 10) $businessPhones10[] = substr($cp, -10);
            }
            if (!empty($cfgData['connected_lines']) && is_array($cfgData['connected_lines'])) {
                foreach ($cfgData['connected_lines'] as $cl) {
                    if (!empty($cl['phone_number']) && ($cl['status'] ?? '') === 'CONNECTED' && $cl['phone_number'] !== 'Awaiting Link') {
                        $cp = preg_replace('/[^0-9]/', '', $cl['phone_number']);
                        if (strlen($cp) >= 10) $businessPhones10[] = substr($cp, -10);
                    }
                }
            }
        }
        $businessPhones10 = array_values(array_unique($businessPhones10));

        // Purge any accidental business records from customers and queries tables
        if ($shouldRunDbMaintenance) {
            try {
                $delBizStmt = $pdo->prepare("DELETE FROM `customers` WHERE `name` IN ('WhatsApp Business #2', 'Bot (Auto-Reply)', 'GRM Garments')");
                $delBizStmt->execute();
                $delBizQStmt = $pdo->prepare("DELETE FROM `queries` WHERE `customer_name` IN ('WhatsApp Business #2', 'Bot (Auto-Reply)', 'GRM Garments')");
                $delBizQStmt->execute();

                // Read-only guarantee: `get_all` must NEVER overwrite existing customer/query assignments
                // or merge/delete customer records by 10-digit phone suffix.
                // Use `action=audit_assignment_conflicts` to inspect any conflicting assignments or duplicates.
            } catch (Exception $ePurgeBiz) {}
        }

        $limitParam = isset($_GET['limit']) ? trim($_GET['limit']) : '';
        $queryLimit = ($limitParam === 'all' || !empty($_GET['export'])) ? 2000 : 150;
        $accountFilter = isset($_GET['account_id']) ? trim($_GET['account_id']) : 'all';
        $hasAccountFilter = ($accountFilter !== '' && strtolower($accountFilter) !== 'all');

        $staffMatchUsername = trim((string)($rbacScope['username'] ?? ''));
        $staffWhereClause = '';
        $staffWhereParams = [];
        if (!$isRbacAdmin) {
            if ($staffMatchUsername !== '' && strtolower($staffMatchUsername) !== strtolower($currentUserId)) {
                $staffWhereClause = "(LOWER(TRIM(`assigned_to`)) = LOWER(?) OR LOWER(TRIM(`assigned_to`)) = LOWER(?))";
                $staffWhereParams = [$currentUserId, $staffMatchUsername];
            } else {
                $staffWhereClause = "LOWER(TRIM(`assigned_to`)) = LOWER(?)";
                $staffWhereParams = [$currentUserId];
            }
        }

        try {
            $sqlConditions = [];
            $sqlParams = [];
            if ($hasAccountFilter) {
                $sqlConditions[] = "`account_id` = ?";
                $sqlParams[] = $accountFilter;
            }
            if ($staffWhereClause !== '') {
                $sqlConditions[] = $staffWhereClause;
                foreach ($staffWhereParams as $sp) {
                    $sqlParams[] = $sp;
                }
            }
            $whereSql = !empty($sqlConditions) ? (" WHERE " . implode(" AND ", $sqlConditions)) : "";
            $cStmt = $pdo->prepare("SELECT * FROM `customers`{$whereSql} ORDER BY COALESCE(`last_message_at`, `created_at`) DESC, `id` DESC LIMIT ?");
            $pIdx = 1;
            foreach ($sqlParams as $sp) {
                $cStmt->bindValue($pIdx++, $sp, PDO::PARAM_STR);
            }
            $cStmt->bindValue($pIdx, $queryLimit, PDO::PARAM_INT);
            $cStmt->execute();
        } catch (Exception $eOrder) {
            $sqlConditions = [];
            $sqlParams = [];
            if ($hasAccountFilter) {
                $sqlConditions[] = "`account_id` = ?";
                $sqlParams[] = $accountFilter;
            }
            if ($staffWhereClause !== '') {
                $sqlConditions[] = $staffWhereClause;
                foreach ($staffWhereParams as $sp) {
                    $sqlParams[] = $sp;
                }
            }
            $whereSql = !empty($sqlConditions) ? (" WHERE " . implode(" AND ", $sqlConditions)) : "";
            $cStmt = $pdo->prepare("SELECT * FROM `customers`{$whereSql} ORDER BY `created_at` DESC LIMIT ?");
            $pIdx = 1;
            foreach ($sqlParams as $sp) {
                $cStmt->bindValue($pIdx++, $sp, PDO::PARAM_STR);
            }
            $cStmt->bindValue($pIdx, $queryLimit, PDO::PARAM_INT);
            $cStmt->execute();
        }
        $rawCustomers = $cStmt->fetchAll();
        $customers = [];
        $seenPhone10 = [];
        $seenCustIds = [];
        foreach ($rawCustomers as $c) {
            $rawP = !empty($c['phone']) ? $c['phone'] : ($c['whatsapp'] ?? '');
            $cleanDigits = preg_replace('/[^0-9]/', '', $rawP);
            $cName = trim($c['name'] ?? '');

            // STRICT FILTER: The business itself (internal dummy labels) is NOT a customer!
            // Real customer profiles (e.g. Suguna, Karthik) are strictly preserved and NEVER deleted.
            $isBusiness = false;
            if ($cName === 'GRM Garments' || $cName === 'GRM Garments Business Hub' || $cName === 'GRM Garments Official' || $cName === 'WhatsApp Business #2' || $cName === 'Bot (Auto-Reply)') {
                $isBusiness = true;
            }

            if ($isBusiness) {
                continue;
            }

            if (!empty($c['tags']) && is_string($c['tags'])) {
                $c['tags'] = json_decode($c['tags'], true) ?: [];
            }
            $c['accountId'] = $c['account_id'] ?? 'account_1';
            $c['account_id'] = $c['accountId'];
            $c['assignedTo'] = $c['assigned_to'] ?? 'UNASSIGNED';
            $c['assigned_to'] = $c['assignedTo'];
            $c['lastMessage'] = $c['last_message'] ?? '';
            $c['lastMessageAt'] = $c['last_message_at'] ?? '';

            // User-specific WhatsApp unread badge count (Multi-Staff isolation)
            $custUnread = 0;
            if (isset($userUnreadMap[$c['id']])) {
                $custUnread = (int)$userUnreadMap[$c['id']];
            } else {
                $isAssignedToThisUser = (!empty($c['assignedTo']) && (
                    strtolower($c['assignedTo']) === strtolower($currentUserId) ||
                    (isset($_SESSION['user']['username']) && strtolower($c['assignedTo']) === strtolower($_SESSION['user']['username']))
                ));
                if ($currentUserId === 'admin' || $isAssignedToThisUser) {
                    $custUnread = (int)($c['unread_count'] ?? 0);
                }
            }
            $c['unreadCount'] = $custUnread;
            $c['unread_count'] = $custUnread;

            // Self-healing: Sanitize customer phone from trailing device 0 or companion index
            $phone10 = '';
            if (!empty($rawP)) {
                $pInfo = cleanWhatsAppPhone($rawP);
                if (!empty($pInfo['clean10']) && strlen($pInfo['clean10']) === 10) {
                    $c['phone'] = $pInfo['formatted'];
                    $c['whatsapp'] = $pInfo['formatted'];
                    $phone10 = $pInfo['clean10'];
                } else if (preg_match('/^\+?91[[:space:]]?[0-5]/', $rawP)) {
                    // Invalid LID slice formatted as +91: Clear fake phone!
                    $c['phone'] = '';
                    $c['whatsapp'] = '';
                } else if (strlen($cleanDigits) >= 10) {
                    $phone10 = substr($cleanDigits, -10);
                }
            }

            // Auto-recover genuine 10-digit Indian phone from customer_id if phone field was empty (never fabricate +91 from LIDs)
            if (empty($phone10) && preg_match('/^cust_([6-9]\d{9})(?:_account_\d+)?$/', $c['id'] ?? '', $mCid)) {
                $phone10 = $mCid[1];
                $c['phone'] = '+91 ' . substr($phone10, 0, 5) . ' ' . substr($phone10, 5);
                $c['whatsapp'] = $c['phone'];
            } elseif (empty($phone10) && preg_match('/^cust_(\d{11,})(?:_account_\d+)?$/', $c['id'] ?? '', $mLidCid)) {
                // Use trailing 10 digits strictly for deduplication so truncated LID duplicates merge into 1 card
                $phone10 = substr($mLidCid[1], -10);
            }

            // Exclude internal business numbers from customer queue
            if (!empty($phone10) && in_array($phone10, $businessPhones10)) {
                continue;
            }

            // Self-healing: Prevent account slot labels from becoming customer contact names
            if (!empty($c['name']) && (preg_match('/^(WhatsApp Business|Primary Line|Primary WhatsApp|Line \d|account_\d)/i', $c['name']) || preg_match('/^Customer \([0-5]\d{3}\)$/', $c['name']))) {
                if (!empty($phone10) && preg_match('/^[6-9]\d{9}$/', $phone10)) {
                    $c['name'] = "Customer (" . substr($phone10, -4) . ")";
                } else {
                    $c['name'] = "WhatsApp Customer";
                }
                if ($shouldRunDbMaintenance) {
                    try {
                        $pdo->prepare("UPDATE `customers` SET `name` = ?, `phone` = ?, `whatsapp` = ? WHERE `id` = ?")->execute([$c['name'], $c['phone'], $c['whatsapp'], $c['id']]);
                        $pdo->prepare("UPDATE `queries` SET `customer_name` = ?, `customer_phone` = ? WHERE `customer_id` = ?")->execute([$c['name'], $c['phone'], $c['id']]);
                    } catch (Exception $eUpdateCust) {}
                }
            }

            // RBAC Staff Isolation: ordinary staff can only see customers assigned directly to their user ID
            if (!$isRbacAdmin && !canViewRecord($c, $rbacUser, ['assigned_to'])) {
                continue;
            }

            // IN-MEMORY DEDUPLICATION: Exactly 1 record per unique 10-digit phone number or ID!
            $existingIndex = null;
            if (!empty($phone10) && isset($seenPhone10[$phone10])) {
                $existingIndex = $seenPhone10[$phone10];
            } elseif (isset($seenCustIds[$c['id']])) {
                $existingIndex = $seenCustIds[$c['id']];
            }

            if ($existingIndex !== null) {
                $ex = &$customers[$existingIndex];
                if ((empty($ex['name']) || strpos($ex['name'], 'Customer') === 0) && !empty($c['name']) && strpos($c['name'], 'Customer') !== 0) {
                    $ex['name'] = $c['name'];
                    $ex['avatar'] = strtoupper(substr($c['name'], 0, 2));
                }
                if ((empty($ex['assignedTo']) || $ex['assignedTo'] === 'UNASSIGNED') && !empty($c['assignedTo']) && $c['assignedTo'] !== 'UNASSIGNED') {
                    $ex['assignedTo'] = $c['assignedTo'];
                    $ex['assigned_to'] = $c['assignedTo'];
                }
                if (!empty($c['lastMessageAt']) && (empty($ex['lastMessageAt']) || strtotime($c['lastMessageAt']) > strtotime($ex['lastMessageAt']))) {
                    $ex['lastMessage'] = $c['lastMessage'];
                    $ex['lastMessageAt'] = $c['lastMessageAt'];
                }
                foreach (['alt_phone', 'gender', 'email', 'age', 'address', 'alt_address', 'notes'] as $mergeField) {
                    if (empty($ex[$mergeField]) && !empty($c[$mergeField])) {
                        $ex[$mergeField] = $c[$mergeField];
                    }
                }
                $ex['unreadCount'] = max((int)$ex['unreadCount'], (int)$c['unreadCount']);
                continue;
            }

            $idx = count($customers);
            if (!empty($phone10)) $seenPhone10[$phone10] = $idx;
            $seenCustIds[$c['id']] = $idx;
            $customers[] = $c;
        }

        // 5. Queries (SQL-level RBAC staff isolation + optional true pagination via q_limit/q_offset; defaults to all so exact totals never truncate)
        $qLimitParam = isset($_GET['q_limit']) ? max(0, (int)$_GET['q_limit']) : 0;
        $qOffsetParam = isset($_GET['q_offset']) ? max(0, (int)$_GET['q_offset']) : 0;
        $queriesLimitSql = ($qLimitParam > 0 && $limitParam !== 'all' && empty($_GET['export']))
            ? " LIMIT {$qLimitParam} OFFSET {$qOffsetParam}"
            : '';
        if ($hasAccountFilter && $isRbacAdmin) {
            $qStmt = $pdo->prepare("SELECT * FROM `queries` WHERE `account_id` = ? ORDER BY `created_at` DESC{$queriesLimitSql}");
            $qStmt->bindValue(1, $accountFilter, PDO::PARAM_STR);
        } elseif ($hasAccountFilter && !$isRbacAdmin) {
            if ($staffMatchUsername !== '' && strtolower($staffMatchUsername) !== strtolower($currentUserId)) {
                $qStmt = $pdo->prepare("SELECT * FROM `queries` WHERE `account_id` = ? AND (LOWER(TRIM(`assigned_to`)) = LOWER(?) OR LOWER(TRIM(`assigned_to`)) = LOWER(?)) ORDER BY `created_at` DESC{$queriesLimitSql}");
                $qStmt->bindValue(1, $accountFilter, PDO::PARAM_STR);
                $qStmt->bindValue(2, $currentUserId, PDO::PARAM_STR);
                $qStmt->bindValue(3, $staffMatchUsername, PDO::PARAM_STR);
            } else {
                $qStmt = $pdo->prepare("SELECT * FROM `queries` WHERE `account_id` = ? AND LOWER(TRIM(`assigned_to`)) = LOWER(?) ORDER BY `created_at` DESC{$queriesLimitSql}");
                $qStmt->bindValue(1, $accountFilter, PDO::PARAM_STR);
                $qStmt->bindValue(2, $currentUserId, PDO::PARAM_STR);
            }
        } elseif (!$isRbacAdmin) {
            if ($staffMatchUsername !== '' && strtolower($staffMatchUsername) !== strtolower($currentUserId)) {
                $qStmt = $pdo->prepare("SELECT * FROM `queries` WHERE (LOWER(TRIM(`assigned_to`)) = LOWER(?) OR LOWER(TRIM(`assigned_to`)) = LOWER(?)) ORDER BY `created_at` DESC{$queriesLimitSql}");
                $qStmt->bindValue(1, $currentUserId, PDO::PARAM_STR);
                $qStmt->bindValue(2, $staffMatchUsername, PDO::PARAM_STR);
            } else {
                $qStmt = $pdo->prepare("SELECT * FROM `queries` WHERE LOWER(TRIM(`assigned_to`)) = LOWER(?) ORDER BY `created_at` DESC{$queriesLimitSql}");
                $qStmt->bindValue(1, $currentUserId, PDO::PARAM_STR);
            }
        } else {
            $qStmt = $pdo->prepare("SELECT * FROM `queries` ORDER BY `created_at` DESC{$queriesLimitSql}");
        }
        $qStmt->execute();
        $rawQueries = $qStmt->fetchAll();
        $queries = [];
        foreach ($rawQueries as $q) {
            $qPhoneDigits = preg_replace('/[^0-9]/', '', $q['customer_phone'] ?? '');
            $qCidDigits = preg_replace('/[^0-9]/', '', $q['customer_id'] ?? '');
            $isBusinessQuery = false;
            $qCustName = trim($q['customer_name'] ?? '');
            if ($qCustName === 'GRM Garments' || $qCustName === 'GRM Garments Business Hub' || $qCustName === 'Bot (Auto-Reply)' || $qCustName === 'WhatsApp Business #2') {
                $isBusinessQuery = true;
            }
            if ($isBusinessQuery) {
                continue;
            }

            // Sanitize query customer phone from fake LID slice
            if (!empty($q['customer_phone'])) {
                $qPInfo = cleanWhatsAppPhone($q['customer_phone']);
                if (!empty($qPInfo['clean10']) && strlen($qPInfo['clean10']) === 10) {
                    $q['customer_phone'] = $qPInfo['formatted'];
                } else if (preg_match('/^\+?91[[:space:]]?[0-5]/', $q['customer_phone'])) {
                    $q['customer_phone'] = '';
                }
            }

            if (!empty($q['status_history']) && is_string($q['status_history'])) {
                $q['statusHistory'] = json_decode($q['status_history'], true) ?: [];
            } else {
                $q['statusHistory'] = [];
            }
            $q['isPaymentPending'] = (bool)($q['is_payment_pending'] ?? false);
            $q['paymentAmount'] = (float)($q['payment_amount'] ?? 0);
            $q['shippingAmount'] = (float)($q['shipping_amount'] ?? 0);
            $q['paymentMode'] = $q['payment_mode'] ?? 'UPI';
            $q['advancePayment'] = (float)($q['advance_payment'] ?? 0);
            $q['paymentDueDate'] = $q['payment_due_date'] ?? '';
            $q['paymentNotes'] = $q['payment_notes'] ?? '';
            $q['quotedItems'] = $q['quoted_items'] ?? '';
            $q['callbackDate'] = $q['callback_date'] ?? '';
            $q['callbackTime'] = $q['callback_time'] ?? '11:00 AM';
            $q['statusNotes'] = $q['status_notes'] ?? '';
            $q['assignedTo'] = $q['assigned_to'] ?? 'UNASSIGNED';
            $q['assigned_to'] = $q['assignedTo'];
            $q['accountId'] = $q['account_id'] ?? ($q['account_slot'] ?? 'account_1');
            $q['account_id'] = $q['accountId'];

            // User-specific WhatsApp unread badge count (Multi-Staff isolation)
            $qUnread = 0;
            $qCustId = $q['customer_id'] ?? '';
            if (!empty($qCustId) && isset($userUnreadMap[$qCustId])) {
                $qUnread = (int)$userUnreadMap[$qCustId];
            } else {
                $isAssignedToThisUser = (!empty($q['assignedTo']) && (
                    strtolower($q['assignedTo']) === strtolower($currentUserId) ||
                    (isset($_SESSION['user']['username']) && strtolower($q['assignedTo']) === strtolower($_SESSION['user']['username']))
                ));
                if ($currentUserId === 'admin' || $isAssignedToThisUser) {
                    $qUnread = (int)($q['unread_count'] ?? 0);
                }
            }
            $q['unreadCount'] = $qUnread;
            $q['unread_count'] = $qUnread;

            $queries[] = $q;
        }

        // Real server-side counts across ALL queries (unbounded by $queryLimit)
        $queryCounts = [
            'total' => 0,
            'unassigned' => 0,
            'assigned' => 0,
            'active_assigned' => 0,
            'byStaff' => [],
            'byAccount' => []
        ];
        try {
            $cntSql = "SELECT COALESCE(NULLIF(TRIM(`account_id`), ''), 'account_1') AS `acc_key`,
                              COALESCE(NULLIF(TRIM(`assigned_to`), ''), 'UNASSIGNED') AS `assigned_key`,
                              COUNT(*) AS `total_cnt`,
                              SUM(CASE WHEN UPPER(COALESCE(`status`, 'OPEN')) NOT IN ('RESOLVED', 'CLOSED', 'DND') THEN 1 ELSE 0 END) AS `active_cnt`,
                              SUM(CASE WHEN UPPER(COALESCE(`status`, '')) = 'RESOLVED' THEN 1 ELSE 0 END) AS `resolved_cnt`,
                              SUM(CASE WHEN UPPER(COALESCE(`status`, '')) = 'CLOSED' THEN 1 ELSE 0 END) AS `closed_cnt`,
                              SUM(CASE WHEN UPPER(COALESCE(`status`, '')) = 'DND' THEN 1 ELSE 0 END) AS `dnd_cnt`
                       FROM `queries`
                       GROUP BY `acc_key`, `assigned_key`";
            $cntStmt = $pdo->query($cntSql);
            foreach ($cntStmt->fetchAll() as $cRow) {
                $accKey = $cRow['acc_key'];
                $aKey = $cRow['assigned_key'];
                $tot = (int)$cRow['total_cnt'];
                $act = (int)$cRow['active_cnt'];
                $queryCounts['total'] += $tot;
                if (!isset($queryCounts['byAccount'][$accKey])) {
                    $queryCounts['byAccount'][$accKey] = 0;
                }
                $queryCounts['byAccount'][$accKey] += $tot;
                if (strtoupper($aKey) === 'UNASSIGNED') {
                    $queryCounts['unassigned'] += $tot;
                } else {
                    $queryCounts['assigned'] += $tot;
                    $queryCounts['active_assigned'] += $act;
                    if (!isset($queryCounts['byStaff'][$aKey])) {
                        $queryCounts['byStaff'][$aKey] = ['total' => 0, 'active' => 0, 'resolved' => 0, 'closed' => 0, 'dnd' => 0];
                    }
                    $queryCounts['byStaff'][$aKey]['total'] += $tot;
                    $queryCounts['byStaff'][$aKey]['active'] += $act;
                    $queryCounts['byStaff'][$aKey]['resolved'] += (int)$cRow['resolved_cnt'];
                    $queryCounts['byStaff'][$aKey]['closed'] += (int)$cRow['closed_cnt'];
                    $queryCounts['byStaff'][$aKey]['dnd'] += (int)$cRow['dnd_cnt'];
                }
            }
        } catch (Exception $eCnt) {}

        // 6. Conversations map grouped by customer_id (High-Speed Recent Snippets)
        $conversations = [];
        if (!$isDashboardScope) {
            $phoneToCid = [];
            foreach ($customers as $c) {
                $cp = preg_replace('/[^0-9]/', '', ($c['phone'] ?? ($c['whatsapp'] ?? '')));
                if (strlen($cp) >= 7) {
                    $pInfo = cleanWhatsAppPhone($cp);
                    if (!empty($pInfo['clean10'])) {
                        $phoneToCid[$pInfo['clean10']] = $c['id'];
                    }
                }
            }

            $mStmt = $pdo->query("SELECT * FROM (SELECT * FROM `messages` ORDER BY `id` DESC LIMIT 500) sub ORDER BY `id` ASC");
            $allMessages = $mStmt->fetchAll();
            foreach ($allMessages as $msg) {
                $cid = $msg['customer_id'];
                $dir = $msg['direction'] ?? ($msg['sender'] === 'customer' ? 'inbound' : 'outbound');

                // Canonicalize customer ID if 11 digits ending in 0 (e.g. cust_81240385850 -> cust_8124038585)
                if (!empty($cid) && preg_match('/cust_(\d{10,12})/', $cid, $mCid)) {
                    $pInfo = cleanWhatsAppPhone($mCid[1]);
                    if (!empty($pInfo['clean10'])) {
                        $cid = 'cust_' . $pInfo['clean10'];
                    }
                }

                // Map message to customer: for inbound or outbound, sender_phone holds customer's phone (unless it's the business line itself)
                if (!empty($msg['sender_phone'])) {
                    $pInfo = cleanWhatsAppPhone($msg['sender_phone']);
                    $clean10 = $pInfo['clean10'];
                    if (!empty($clean10) && !in_array($clean10, $businessPhones10)) {
                        if (isset($phoneToCid[$clean10])) {
                            $cid = $phoneToCid[$clean10];
                        } elseif (empty($cid)) {
                            $cid = 'cust_' . $clean10;
                        }
                    }
                }

                // Skip messages if $cid points to the business itself
                if (!empty($cid)) {
                    $cleanCidDigits = preg_replace('/[^0-9]/', '', $cid);
                    if (in_array(substr($cleanCidDigits, -10), $businessPhones10)) {
                        continue;
                    }

                    if (!isset($conversations[$cid])) {
                        $conversations[$cid] = [];
                    }
                    $rawMediaUrl = $msg['media_url'];
                    $hasMedia = !empty($rawMediaUrl);
                    // Avoid bloating initial get_state payload with huge inline base64 media blobs (>32 KB); keep file URLs intact
                    if (is_string($rawMediaUrl) && str_starts_with($rawMediaUrl, 'data:') && strlen($rawMediaUrl) > 32768 && empty($_GET['include_blobs'])) {
                        $rawMediaUrl = '';
                    }
                    $conversations[$cid][] = [
                    'id' => (string)($msg['message_uid'] ?: $msg['id']),
                    'message_uid' => (string)($msg['message_uid'] ?: $msg['id']),
                    'db_id' => (int)$msg['id'],
                    'sender' => $msg['sender'],
                    'sender_name' => $msg['sender_name'] ?? ($msg['sender'] === 'bot' ? 'Bot (Auto-Reply)' : ($msg['sender'] === 'staff' ? 'Super Admin' : 'Customer')),
                    'sender_phone' => $msg['sender_phone'] ?? '',
                    'sender_jid' => $msg['sender_jid'] ?? '',
                    'direction' => $msg['direction'] ?? ($msg['sender'] === 'customer' ? 'inbound' : 'outbound'),
                    'isBot' => (bool)($msg['is_bot'] ?? ($msg['sender'] === 'bot')),
                    'is_bot' => (int)($msg['is_bot'] ?? ($msg['sender'] === 'bot' ? 1 : 0)),
                    'account_id' => $msg['account_id'] ?? 'account_1',
                    'accountId' => $msg['account_id'] ?? 'account_1',
                    'received_on_number' => $msg['received_on_number'] ?? '',
                    'rule_name' => $msg['rule_name'] ?? null,
                    'rule_id' => $msg['rule_id'] ?? null,
                    'source' => $msg['source'] ?? 'REAL_WHATSAPP_LIVE',
                    'text' => $msg['text'],
                    'message_text' => $msg['message_text'] ?: $msg['text'],
                    'type' => $msg['media_type'] ?: 'text',
                    'media_type' => $msg['media_type'],
                    'mediaType' => $msg['media_type'],
                    'has_media' => $hasMedia,
                    'media_url' => $rawMediaUrl,
                    'mediaUrl' => $rawMediaUrl,
                    'media_urls' => (count($mList = extractMediaUrlsList($rawMediaUrl)) > 1) ? $mList : null,
                    'duration' => (float)($msg['audio_duration'] ?: 8),
                    'audio_duration' => $msg['audio_duration'],
                    'audioDuration' => $msg['audio_duration'],
                    'time' => $msg['time_str'],
                    'timestamp_epoch' => (int)($msg['timestamp_epoch'] ?? strtotime($msg['created_at'])),
                    'whatsapp_msg_id' => $msg['whatsapp_msg_id'] ?? null,
                    'temp_client_id' => $msg['temp_client_id'] ?? null,
                    'remote_jid' => $msg['remote_jid'] ?? null,
                    'status' => $msg['status'] ?: ($dir === 'outbound' ? 'SENDING' : 'DELIVERED'),
                    'created_at' => $msg['created_at']
                ];
                }
            }
        }

        // 7. Orders (SQL-level RBAC staff isolation + pagination limit & large inline base64 screenshot guard)
        $orders = [];
        if (!$isInboxScope) {
            $oLimitParam = isset($_GET['o_limit']) ? max(0, (int)$_GET['o_limit']) : 0;
            $oOffsetParam = isset($_GET['o_offset']) ? max(0, (int)$_GET['o_offset']) : 0;
            $ordersLimitSql = ($oLimitParam > 0 && $limitParam !== 'all' && empty($_GET['export']))
                ? " LIMIT {$oLimitParam} OFFSET {$oOffsetParam}"
                : '';
            if ($isRbacAdmin) {
                $oStmt = $pdo->query("SELECT * FROM `orders` ORDER BY `created_at` DESC, `id` DESC{$ordersLimitSql}");
            } else {
                $oStmt = $pdo->prepare("SELECT * FROM `orders` WHERE `staff_id` = ? ORDER BY `created_at` DESC, `id` DESC{$ordersLimitSql}");
                $oStmt->execute([$currentUserId]);
            }
            $orders = $oStmt->fetchAll();
            foreach ($orders as &$o) {
                if (!empty($o['items_json']) && is_string($o['items_json'])) {
                    $o['items'] = json_decode($o['items_json'], true) ?: [];
                }
                $rawShot = (string)($o['payment_screenshot'] ?? '');
                $o['has_payment_screenshot'] = ($rawShot !== '');
                // Avoid bloating initial get_state payload with huge inline base64 screenshots (keep file paths intact)
                if ($rawShot !== '' && str_starts_with($rawShot, 'data:') && strlen($rawShot) > 16384 && empty($_GET['include_blobs'])) {
                    $o['payment_screenshot'] = '';
                    $rawShot = '';
                }
                $o['queryId'] = $o['query_id'] ?? '';
                $o['customerId'] = $o['customer_id'] ?? '';
                $o['customerName'] = $o['customer_name'] ?? 'Customer';
                $o['customerPhone'] = $o['customer_phone'] ?? '';
                $o['shippingAddress'] = $o['shipping_address'] ?? '';
                $o['grandTotal'] = (float)($o['grand_total'] ?? 0);
                $o['codAdvance'] = (float)($o['cod_advance'] ?? ($o['advance_payment'] ?? 0));
                $o['codBalanceDue'] = (float)($o['cod_balance_due'] ?? ($o['balance_amount'] ?? 0));
                $o['shippingAmount'] = (float)($o['shipping_amount'] ?? 0);
                $o['shippingCharge'] = (float)($o['shipping_amount'] ?? 0);
                $o['advancePayment'] = (float)($o['advance_payment'] ?? ($o['cod_advance'] ?? 0));
                $o['balanceAmount'] = (float)($o['balance_amount'] ?? ($o['cod_balance_due'] ?? 0));
                $o['paymentMethod'] = $o['payment_method'] ?? 'COD';
                $o['paymentStatus'] = $o['payment_status'] ?? 'PENDING';
                $o['upiTransactionId'] = $o['upi_transaction_id'] ?? '';
                $o['paymentScreenshot'] = $rawShot;
                $o['orderStatus'] = $o['order_status'] ?? 'PLACED';
                $o['staffId'] = $o['staff_id'] ?? ($o['created_by'] ?? 'staff_01');
                $o['staffName'] = $o['staff_name'] ?? ($o['created_by'] ?? 'Super Admin');
                $o['createdBy'] = $o['created_by'] ?? ($o['staff_name'] ?? 'Staff');
                $o['trackingNumber'] = $o['tracking_number'] ?? '';
                $o['courierName'] = $o['courier_name'] ?? '';
                $o['createdAt'] = $o['created_at'] ?? '';
            }
        }
        // Lightweight orders count (always populated even on inbox scope so sidebar badge is accurate immediately on login)
        $ordersCount = count($orders);
        if ($isInboxScope) {
            try {
                if ($isRbacAdmin) {
                    $ordersCount = (int)$pdo->query("SELECT COUNT(*) FROM `orders`")->fetchColumn();
                } else {
                    $ocStmt = $pdo->prepare("SELECT COUNT(*) FROM `orders` WHERE `staff_id` = ?");
                    $ocStmt->execute([$currentUserId]);
                    $ordersCount = (int)$ocStmt->fetchColumn();
                }
            } catch (Exception $eOC) {}
        }

        // 8. Followups (SQL-level RBAC staff isolation — staff see only their own follow-ups)
        if ($isRbacAdmin) {
            $fStmt = $pdo->query("SELECT * FROM `followups` WHERE `id` NOT LIKE 'FU-2026-000%' AND `id` NOT IN ('FU-2026-00107', 'FU-2026-00108', 'FU-2026-00109', 'FU-2026-00110') AND `customer_id` NOT IN ('cust_101', 'cust_102', 'cust_103') AND (`reason` IS NULL OR `reason` NOT LIKE '%ytfdw%') ORDER BY `created_at` DESC");
        } else {
            $fStmt = $pdo->prepare("SELECT * FROM `followups` WHERE `assigned_to` = ? AND `id` NOT LIKE 'FU-2026-000%' AND `id` NOT IN ('FU-2026-00107', 'FU-2026-00108', 'FU-2026-00109', 'FU-2026-00110') AND `customer_id` NOT IN ('cust_101', 'cust_102', 'cust_103') AND (`reason` IS NULL OR `reason` NOT LIKE '%ytfdw%') ORDER BY `created_at` DESC");
            $fStmt->execute([$currentUserId]);
        }
        $rawFollowups = $fStmt->fetchAll();
        $followups = array_map(function($fu) {
            return [
                'id'                => $fu['id'],
                'queryId'           => $fu['query_id'] ?? '',
                'customerId'        => $fu['customer_id'] ?? '',
                'customerName'      => $fu['customer_name'] ?? 'Customer',
                'assignedTo'        => $fu['assigned_to'] ?? 'staff_01',
                'date'              => $fu['date_str'] ?? '',
                'date_str'          => $fu['date_str'] ?? '',
                'time'              => $fu['time_str'] ?? '',
                'time_str'          => $fu['time_str'] ?? '',
                'reason'            => $fu['reason'] ?? '',
                'status'            => $fu['status'] ?? 'PENDING',
                'outcome'           => $fu['outcome'] ?? 'PENDING',
                'priority'          => $fu['priority'] ?? 'NORMAL',
                'channel'           => $fu['contact_channel'] ?? 'WHATSAPP',
                'contact_channel'   => $fu['contact_channel'] ?? 'WHATSAPP',
                'outcomeNotes'      => $fu['outcome_notes'] ?? '',
                'outcome_notes'     => $fu['outcome_notes'] ?? '',
                'completedAt'       => $fu['completed_at'] ?? null,
                'rescheduledFromId' => $fu['rescheduled_from_id'] ?? null,
                'createdAt'         => $fu['created_at'] ?? '',
                'isPaymentPending'  => (bool)($fu['is_payment_pending'] ?? false),
                'paymentAmount'     => (float)($fu['payment_amount'] ?? 0),
                'shippingAmount'    => (float)($fu['shipping_amount'] ?? 0),
                'paymentMode'       => $fu['payment_mode'] ?? 'UPI',
                'advancePayment'    => (float)($fu['advance_payment'] ?? 0),
                'paymentDueDate'    => $fu['payment_due_date'] ?? '',
                'paymentNotes'      => $fu['payment_notes'] ?? '',
                'quotedItems'       => $fu['quoted_items'] ?? ''
            ];
        }, $rawFollowups);

        // 9. Audit Logs (Loaded for full scope or audit tab)
        $auditLogs = [];
        if (!$isInboxScope && !$isDashboardScope) {
            try {
                $aStmt = $pdo->query("SELECT * FROM `audit_logs` ORDER BY `id` DESC LIMIT 500");
                $auditLogs = $aStmt->fetchAll();
            } catch (Exception $e) {}
        }

        // 9.1 Dedicated DND Records Table
        $dndRecords = [];
        if (!$isInboxScope && !$isDashboardScope) {
            try {
                $dndStmt = $pdo->query("SELECT * FROM `dnd_records` ORDER BY `created_at` DESC");
                $dndRecords = $dndStmt->fetchAll();
            } catch (Exception $e) {}
        }

        // 10. Categories, Subcategories, Attributes, Auto-Reply Rules & Role Permissions
        // Direct zero-lag MySQL queries ensures all browsers always show 100% synchronized live data
        $rolePermissions = [];
        $categories = [];
        $subcategories = [];
        $attributes = ['sizes' => [], 'colors' => [], 'fabrics' => [], 'specifications' => [], 'custom' => []];
        $arRules = [];
        $bcTemplates = [];

        try {
            $catStmt = $pdo->query("SELECT * FROM `categories` ORDER BY `display_order` ASC, `name` ASC");
            $categories = $catStmt->fetchAll();

            $subStmt = $pdo->query("SELECT * FROM `subcategories` ORDER BY `name` ASC");
            $subcategories = $subStmt->fetchAll();

            // Auto-heal attributes table: Remove inverted permissions or update type to role_permissions
            try {
                $pdo->exec("DELETE FROM `attributes` WHERE `value` LIKE '{\"dashboard\"%' OR `value` LIKE '{\"bulk-assign\"%'");
                $pdo->exec("UPDATE `attributes` SET `type` = 'role_permissions' WHERE (`extra` LIKE '{\"dashboard\"%' OR `extra` LIKE '{\"bulk-assign\"%') AND `type` != 'role_permissions'");
            } catch (Exception $eClean) {}

            $attrStmt = $pdo->query("SELECT * FROM `attributes` ORDER BY `id` ASC");
            $rawAttrs = $attrStmt->fetchAll();
            foreach ($rawAttrs as $ra) {
                $type = strtolower(trim($ra['type'] ?? ''));
                $extraRaw = trim($ra['extra'] ?? '');
                $valRaw = trim($ra['value'] ?? '');

                // Safety guard: If extra or value is a role_permissions JSON matrix, NEVER treat as garment attribute!
                if (strpos($extraRaw, '"dashboard"') !== false || strpos($extraRaw, '"bulk-assign"') !== false || strpos($extraRaw, '"inbox"') !== false || str_starts_with($extraRaw, '{"')) {
                    $decoded = json_decode($extraRaw, true);
                    if ($decoded && is_array($decoded)) {
                        $rolePermissions[$valRaw] = $decoded;
                    }
                    continue;
                }
                if (strpos($valRaw, '"dashboard"') !== false || strpos($valRaw, '"bulk-assign"') !== false || str_starts_with($valRaw, '{"')) {
                    // Corrupted or inverted permissions row, discard from attributes completely
                    continue;
                }

                if ($type === 'size') $attributes['sizes'][] = $valRaw;
                else if ($type === 'color') $attributes['colors'][] = $valRaw;
                else if ($type === 'fabric') $attributes['fabrics'][] = $valRaw;
                else if ($type === 'role_permissions' || $type === 'role' || $type === 'permission') {
                    $decoded = json_decode($extraRaw, true);
                    if ($decoded) {
                        $rolePermissions[$valRaw] = $decoded;
                    }
                } else if ($type === 'specification') {
                    $extraStr = $extraRaw;
                    if (strpos($extraStr, ',') !== false) {
                        $parts = array_filter(array_map('trim', explode(',', $extraStr)));
                        foreach ($parts as $pIdx => $part) {
                            $attributes['specifications'][] = [
                                'id' => (int)$ra['id'] * 1000 + $pIdx,
                                'label' => $valRaw,
                                'content' => $part
                            ];
                        }
                    } else {
                        $attributes['specifications'][] = [
                            'id' => (int)$ra['id'],
                            'label' => $valRaw,
                            'content' => $extraStr
                        ];
                    }
                } else if ($type === 'attribute_type') {
                    $attrName = $valRaw;
                    if (!empty($attrName) && !str_starts_with($attrName, '{') && strlen($attrName) <= 50) {
                        if (!isset($attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName] = [];
                        }
                    }
                } else if ($type === 'attribute_value' || $type === 'custom') {
                    $attrName = !empty($extraRaw) ? $extraRaw : 'Custom';
                    if (!empty($attrName) && !str_starts_with($attrName, '{') && strlen($attrName) <= 50) {
                        if (!isset($attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName] = [];
                        }
                        if (!empty($valRaw) && !in_array($valRaw, $attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName][] = $valRaw;
                        }
                    }
                } else {
                    $attrName = !empty($extraRaw) ? $extraRaw : ucfirst($type);
                    if (!empty($attrName) && !str_starts_with($attrName, '{') && strlen($attrName) <= 50) {
                        if (!isset($attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName] = [];
                        }
                        if (!empty($valRaw) && !in_array($valRaw, $attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName][] = $valRaw;
                        }
                    }
                }
            }
        } catch (Exception $e) {}

        try {
            $arRules = $pdo->query("SELECT * FROM `auto_reply_rules` ORDER BY `created_at` ASC")->fetchAll();
            foreach ($arRules as &$r) {
                if (!empty($r['keywords']) && is_string($r['keywords'])) {
                    $r['keywords'] = json_decode($r['keywords'], true) ?: [$r['keywords']];
                }
                $r['actionType'] = $r['action_type'] ?? ($r['actionType'] ?? 'custom_text');
                $r['categoryId'] = $r['category_id'] ?? ($r['categoryId'] ?? null);
                $r['replyText'] = $r['reply_text'] ?? ($r['replyText'] ?? '');
                $r['enabled'] = isset($r['enabled']) ? (bool)$r['enabled'] : true;
                $r['autoSend'] = isset($r['auto_send']) ? (bool)$r['auto_send'] : true;
            }
        } catch (Exception $e) {}

        try {
            $bcTemplates = $pdo->query("SELECT * FROM `broadcast_templates` ORDER BY `created_at` ASC")->fetchAll();
        } catch (Exception $e) {}

        $maskingSettings = null;
        try {
            $mStmt = $pdo->query("SELECT * FROM `masking_settings` ORDER BY `id` ASC LIMIT 1");
            $maskingSettings = $mStmt ? $mStmt->fetch(PDO::FETCH_ASSOC) : null;
            if ($maskingSettings && !array_key_exists('call_module_enabled', $maskingSettings)) {
                $maskingSettings['call_module_enabled'] = 1;
            }
        } catch (Exception $e) {}

        $jsonOut = json_encode([
            "status" => "success",
            "source" => "MYSQL_DATABASE",
            "server_time" => time(),
            "data" => [
                "server_time" => time(),
                "whatsappAccount" => $primaryWA,
                "whatsappAccounts" => $waAccounts,
                "staffList" => $staffList,
                "products" => $products,
                "customers" => $customers,
                "queries" => $queries,
                "queryCounts" => $queryCounts,
                "pagination" => [
                    "queries_loaded" => count($queries),
                    "queries_total" => (int)($queryCounts['total'] ?? count($queries)),
                    "has_more_queries" => (isset($qLimitParam) && $qLimitParam > 0) ? ((($qOffsetParam ?? 0) + count($queries)) < (int)($queryCounts['total'] ?? 0)) : false,
                    "orders_loaded" => count($orders),
                    "orders_total" => isset($ordersCount) ? (int)$ordersCount : count($orders),
                    "has_more_orders" => (isset($oLimitParam) && $oLimitParam > 0 && isset($ordersCount)) ? ((($oOffsetParam ?? 0) + count($orders)) < (int)$ordersCount) : false
                ],
                "conversations" => (object)$conversations,
                "orders" => $orders,
                "ordersCount" => $ordersCount,
                "followups" => $followups,
                "auditLogs" => $auditLogs,
                "categories" => $categories,
                "subcategories" => $subcategories,
                "attributes" => $attributes,
                "rolePermissions" => $rolePermissions,
                "dndRecords" => $dndRecords,
                "dnd_records" => $dndRecords,
                "autoReplyRules" => $arRules,
                "broadcastTemplates" => $bcTemplates,
                "lidMappings" => $activeLidMappings,
                "userUnreadMap" => $userUnreadMap,
                "currentUserId" => $currentUserId,
                "maskingSettings" => $maskingSettings
            ]
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($jsonOut === false) {
            echo json_encode(["status" => "error", "message" => "JSON encode failed: " . json_last_error_msg()]);
        } else {
            echo $jsonOut;
        }
        exit;
    } catch (Exception $e) {
        // Return fallback from config file if MySQL is offline
        $configData = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
        $fallbackFuFile = __DIR__ . '/config/followups_fallback.json';
        $fallbackFollowups = file_exists($fallbackFuFile) ? json_decode(file_get_contents($fallbackFuFile), true) : [];
        echo json_encode([
            "status" => "fallback",
            "message" => $e->getMessage(),
            "data" => [
                "whatsappAccount" => $configData,
                "followups" => $fallbackFollowups
            ]
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
}

// =========================================================================
// 1B. CENTRALIZED LIGHTWEIGHT COUNTS & SYNC VERSION ENDPOINT
// =========================================================================
if ($action === 'get_counts' || $action === 'get_sync_state') {
    header('Cache-Control: no-cache, no-store, must-revalidate');
    try {
        $pdo = getDBConnection();
        $dataVersion = 1;
        try {
            $vStmt = $pdo->query("SELECT `data_version` FROM `crm_sync_state` WHERE `id` = 1 LIMIT 1");
            $vRow = $vStmt ? $vStmt->fetchColumn() : false;
            if ($vRow !== false) $dataVersion = (int)$vRow;
        } catch (Exception $eV) {}

        $accountFilter = isset($_GET['account_id']) ? trim((string)$_GET['account_id']) : '';
        $hasAcc = ($accountFilter !== '' && strtoupper($accountFilter) !== 'ALL');

        $counts = [
            'total' => 0,
            'unassigned' => 0,
            'assigned' => 0,
            'active_assigned' => 0,
            'resolved' => 0,
            'closed' => 0,
            'dnd' => 0,
            'byStaff' => [],
            'byAccount' => []
        ];

        $sql = "SELECT COALESCE(NULLIF(TRIM(`account_id`), ''), 'account_1') AS `acc_key`,
                       COALESCE(NULLIF(TRIM(`assigned_to`), ''), 'UNASSIGNED') AS `assigned_key`,
                       COUNT(DISTINCT CASE WHEN UPPER(COALESCE(`status`, '')) != 'DND' THEN COALESCE(NULLIF(`customer_id`, ''), `id`) END) AS `total_cnt`,
                       COUNT(DISTINCT CASE WHEN UPPER(COALESCE(`status`, 'OPEN')) NOT IN ('RESOLVED', 'CLOSED', 'DND') THEN COALESCE(NULLIF(`customer_id`, ''), `id`) END) AS `active_cnt`,
                       COUNT(DISTINCT CASE WHEN UPPER(COALESCE(`status`, '')) = 'RESOLVED' THEN COALESCE(NULLIF(`customer_id`, ''), `id`) END) AS `resolved_cnt`,
                       COUNT(DISTINCT CASE WHEN UPPER(COALESCE(`status`, '')) = 'CLOSED' THEN COALESCE(NULLIF(`customer_id`, ''), `id`) END) AS `closed_cnt`,
                       COUNT(DISTINCT CASE WHEN UPPER(COALESCE(`status`, '')) = 'DND' THEN COALESCE(NULLIF(`customer_id`, ''), `id`) END) AS `dnd_cnt`
                FROM `queries`";
        if ($hasAcc) {
            $sql .= " WHERE `account_id` = ?";
        }
        $sql .= " GROUP BY `acc_key`, `assigned_key`";

        $stmt = $pdo->prepare($sql);
        if ($hasAcc) $stmt->bindValue(1, $accountFilter, PDO::PARAM_STR);
        $stmt->execute();

        foreach ($stmt->fetchAll() as $row) {
            $acc = $row['acc_key'];
            $aKey = $row['assigned_key'];
            $tot = (int)$row['total_cnt'];
            $act = (int)$row['active_cnt'];
            $res = (int)$row['resolved_cnt'];
            $cls = (int)$row['closed_cnt'];
            $dnd = (int)$row['dnd_cnt'];

            $counts['total'] += $tot;
            $counts['resolved'] += $res;
            $counts['closed'] += $cls;
            $counts['dnd'] += $dnd;

            if (!isset($counts['byAccount'][$acc])) {
                $counts['byAccount'][$acc] = ['total' => 0, 'active' => 0, 'resolved' => 0, 'closed' => 0, 'dnd' => 0];
            }
            $counts['byAccount'][$acc]['total'] += $tot;
            $counts['byAccount'][$acc]['active'] += $act;
            $counts['byAccount'][$acc]['resolved'] += $res;
            $counts['byAccount'][$acc]['closed'] += $cls;
            $counts['byAccount'][$acc]['dnd'] += $dnd;

            if (strtoupper($aKey) === 'UNASSIGNED') {
                $counts['unassigned'] += $tot;
            } else {
                $counts['assigned'] += $tot;
                $counts['active_assigned'] += $act;
                if (!isset($counts['byStaff'][$aKey])) {
                    $counts['byStaff'][$aKey] = ['total' => 0, 'active' => 0, 'resolved' => 0, 'closed' => 0, 'dnd' => 0];
                }
                $counts['byStaff'][$aKey]['total'] += $tot;
                $counts['byStaff'][$aKey]['active'] += $act;
                $counts['byStaff'][$aKey]['resolved'] += $res;
                $counts['byStaff'][$aKey]['closed'] += $cls;
                $counts['byStaff'][$aKey]['dnd'] += $dnd;
            }
        }

        echo json_encode([
            'status' => 'success',
            'data_version' => $dataVersion,
            'queryCounts' => $counts
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// 2. STAFF MANAGEMENT CRUD (CREATE, UPDATE ROLE, DELETE)
// =========================================================================
if ($action === 'create_staff' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $staff = json_decode($input, true);

    if (empty($staff['name']) || empty($staff['phone'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Staff name and phone are required."]);
        exit;
    }

    try {
        $staffId = $staff['id'] ?? ('staff_' . str_pad(rand(1, 99), 2, '0', STR_PAD_LEFT));
        $firstNameSlug = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '', explode(' ', trim($staff['name']))[0] ?? ''));
        $username = !empty($staff['username']) ? $staff['username'] : (!empty($firstNameSlug) ? $firstNameSlug : $staffId);
        $password = $staff['password'] ?? 'staff123';
        $hashedPassword = password_hash($password, PASSWORD_BCRYPT);
        $avatar = $staff['avatar'] ?? strtoupper(substr($staff['name'], 0, 2));
        $permsJson = !empty($staff['permissions']) ? (is_string($staff['permissions']) ? $staff['permissions'] : json_encode($staff['permissions'])) : null;

        $stmt = $pdo->prepare("
            INSERT INTO `users` (`id`, `username`, `password`, `name`, `role`, `email`, `phone`, `specialization`, `avatar`, `status`, `permissions`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), `password`=VALUES(`password`), `role`=VALUES(`role`), `phone`=VALUES(`phone`), `status`=VALUES(`status`), `email`=VALUES(`email`), `specialization`=VALUES(`specialization`), `avatar`=VALUES(`avatar`), `permissions`=VALUES(`permissions`)
        ");

        $stmt->execute([
            $staffId,
            $username,
            $hashedPassword,
            $staff['name'],
            $staff['role'] ?? 'Sales Specialist',
            $staff['email'] ?? ($username . '@grmgarments.com'),
            $staff['phone'],
            $staff['specialization'] ?? 'General',
            $avatar,
            $staff['status'] ?? 'ACTIVE',
            $permsJson
        ]);

        echo json_encode(["status" => "success", "message" => "Staff member created in MySQL", "staff_id" => $staffId]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'save_role_permissions' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    $roleName = trim($data['role'] ?? '');
    $permissionsJson = isset($data['permissions']) ? json_encode($data['permissions']) : '';

    if (empty($roleName) || empty($permissionsJson)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Role name and permissions matrix are required."]);
        exit;
    }

    try {
        $checkStmt = $pdo->prepare("SELECT `id` FROM `attributes` WHERE `type` = 'role_permissions' AND `value` = ? LIMIT 1");
        $checkStmt->execute([$roleName]);
        $existingId = $checkStmt->fetchColumn();

        if ($existingId) {
            $stmt = $pdo->prepare("UPDATE `attributes` SET `extra` = ? WHERE `id` = ?");
            $stmt->execute([$permissionsJson, $existingId]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES ('role_permissions', ?, ?)");
            $stmt->execute([$roleName, $permissionsJson]);
        }

        // Audit log
        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `description`, `created_at`) VALUES ('ROLE_PERMISSIONS_UPDATED', 'ROLES', 'Super Admin', ?, NOW())")
                ->execute(["Updated granular module action permissions for role: $roleName"]);
        } catch (Exception $ae) {}

        echo json_encode(["status" => "success", "message" => "Role permissions saved in MySQL database.", "role" => $roleName]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'get_role_permissions') {
    try {
        $stmt = $pdo->query("SELECT `value`, `extra` FROM `attributes` WHERE `type` = 'role_permissions'");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $roleMap = [];
        foreach ($rows as $r) {
            $decoded = json_decode($r['extra'] ?? '', true);
            if ($decoded) {
                $roleMap[$r['value']] = $decoded;
            }
        }

        echo json_encode(["status" => "success", "roles" => $roleMap]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'delete_role_permissions' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    $roleName = trim($data['role'] ?? '');
    if (empty($roleName)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Role name is required."]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM `attributes` WHERE `type` = 'role_permissions' AND `value` = ?");
        $stmt->execute([$roleName]);

        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `description`, `created_at`) VALUES ('ROLE_DELETED', 'ROLES', 'Super Admin', ?, NOW())")
                ->execute(["Deleted custom role: $roleName"]);
        } catch (Exception $ae) {}

        echo json_encode(["status" => "success", "message" => "Role successfully deleted from database.", "role" => $roleName]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'update_staff' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $staff = json_decode($input, true);

    $staffId = trim($staff['id'] ?? '');
    if (empty($staffId) || empty($staff['name']) || empty($staff['phone'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Staff ID, name and phone are required."]);
        exit;
    }

    try {
        $avatar = $staff['avatar'] ?? strtoupper(substr($staff['name'], 0, 2));
        $fields = [
            "`name` = ?",
            "`email` = ?",
            "`phone` = ?",
            "`role` = ?",
            "`specialization` = ?",
            "`status` = ?",
            "`avatar` = ?"
        ];
        $params = [
            $staff['name'],
            $staff['email'] ?? '',
            $staff['phone'],
            $staff['role'] ?? 'Sales Specialist',
            $staff['specialization'] ?? 'General',
            $staff['status'] ?? 'ACTIVE',
            $avatar
        ];

        if (!empty($staff['password'])) {
            $fields[] = "`password` = ?";
            $params[] = password_hash($staff['password'], PASSWORD_BCRYPT);
        }

        if (isset($staff['permissions'])) {
            $fields[] = "`permissions` = ?";
            $params[] = is_string($staff['permissions']) ? $staff['permissions'] : json_encode($staff['permissions']);
        }

        $params[] = $staffId;
        $sql = "UPDATE `users` SET " . implode(", ", $fields) . " WHERE `id` = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `description`, `created_at`) VALUES ('STAFF_UPDATED', 'STAFF_MODULE', 'Super Admin', ?, NOW())")
                ->execute(["Updated staff member details: {$staff['name']} ({$staffId})"]);
        } catch (Exception $ae) {}

        echo json_encode(["status" => "success", "message" => "Staff member details updated in MySQL", "staff" => $staff]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'update_staff_role' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (empty($data['staff_id']) || empty($data['role'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Staff ID and new role are required."]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("UPDATE `users` SET `role` = ? WHERE `id` = ?");
        $stmt->execute([$data['role'], $data['staff_id']]);

        echo json_encode(["status" => "success", "message" => "Role updated in MySQL database."]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'delete_staff' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (empty($data['staff_id'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Staff ID is required."]);
        exit;
    }

    try {
        // Reassign active queries to UNASSIGNED
        $pdo->prepare("UPDATE `queries` SET `assigned_to` = 'UNASSIGNED', `status` = 'NEW' WHERE `assigned_to` = ?")->execute([$data['staff_id']]);
        
        // Delete user
        $pdo->prepare("DELETE FROM `users` WHERE `id` = ?")->execute([$data['staff_id']]);
        $pdo->prepare("UPDATE `queries` SET `assigned_to` = 'UNASSIGNED' WHERE `assigned_to` = ?")->execute([$data['staff_id']]);

        echo json_encode(["status" => "success", "message" => "Staff member removed and leads unassigned."]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'clear_inbox' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $postData = json_decode($rawInput, true) ?: $_POST;
    $maintenanceToken = $postData['maintenance_token'] ?? '';

    // Security Gate: Protect database messages from multi-tab / multi-browser wipeouts
    if ($maintenanceToken !== 'GRM_SECURITY_HARD_RESET_CONFIRMED_2026') {
        echo json_encode([
            "status" => "ignored",
            "message" => "Database clear ignored to preserve data across multiple tabs and browsers. Use view filter reset instead."
        ]);
        exit;
    }

    $accountId = trim($postData['account_id'] ?? '');
    $isDeviceScoped = ($accountId !== '' && strtolower($accountId) !== 'all');

    try {
        if ($pdo) {
            if ($isDeviceScoped) {
                $pdo->prepare("DELETE FROM `messages` WHERE `account_id` = ?")->execute([$accountId]);
                $pdo->prepare("DELETE FROM `queries` WHERE `account_id` = ?")->execute([$accountId]);
                $pdo->prepare("UPDATE `customers` SET `last_message` = NULL, `last_message_at` = NULL, `unread_count` = 0 WHERE `account_id` = ?")->execute([$accountId]);
                $pdo->prepare("DELETE FROM `customers` WHERE `account_id` = ? AND (`customer_type` = 'New WhatsApp Customer' OR `tags` LIKE '%Live Inbound%' OR `name` LIKE 'Customer (%')")->execute([$accountId]);
            } else {
                $pdo->exec("DELETE FROM `messages`");
                $pdo->exec("DELETE FROM `queries`");
                $pdo->exec("UPDATE `customers` SET `last_message` = NULL, `last_message_at` = NULL, `unread_count` = 0");
                $pdo->exec("DELETE FROM `customers` WHERE `customer_type` = 'New WhatsApp Customer' OR `tags` LIKE '%Live Inbound%' OR `name` LIKE 'Customer (%'");
            }
        }
        if (file_exists($messagesFile)) {
            if ($isDeviceScoped) {
                $existingQueue = json_decode(file_get_contents($messagesFile), true) ?: [];
                $filteredQueue = array_values(array_filter($existingQueue, function($item) use ($accountId) {
                    return ($item['account_id'] ?? '') !== $accountId;
                }));
                file_put_contents($messagesFile, json_encode($filteredQueue));
            } else {
                file_put_contents($messagesFile, json_encode([]));
            }
        }
        $msg = $isDeviceScoped
            ? "Inbox chat messages and active inquiries cleared for device {$accountId}."
            : "All inbox chat messages and active inquiries cleared.";
        echo json_encode(["status" => "success", "message" => $msg, "account_id" => $accountId ?: 'all']);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'delete_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['user']['id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $custId = trim((string)($data['customer_id'] ?? $data['id'] ?? ''));
    if ($custId === '') {
        echo json_encode(['status' => 'error', 'message' => 'customer_id is required']);
        exit;
    }
    try {
        if ($pdo) {
            $pdo->prepare("DELETE FROM `messages` WHERE `customer_id` = ?")->execute([$custId]);
            $pdo->prepare("DELETE FROM `queries` WHERE `customer_id` = ?")->execute([$custId]);
            $pdo->prepare("DELETE FROM `customers` WHERE `id` = ?")->execute([$custId]);
        }
        echo json_encode(['status' => 'success', 'message' => 'Customer deleted', 'customer_id' => $custId]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

if ($action === 'update_message_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $postData = json_decode($rawInput, true) ?: $_POST;

    $messageUid = trim((string)($postData['message_uid'] ?? ''));
    $tempClientId = trim((string)($postData['temp_client_id'] ?? ''));
    $whatsappMsgId = trim((string)($postData['whatsapp_msg_id'] ?? ''));
    $lookupId = $whatsappMsgId !== '' ? $whatsappMsgId : $messageUid;
    $newStatus = strtoupper(trim((string)($postData['status'] ?? '')));
    $accountId = trim((string)($postData['account_id'] ?? ''));
    $remoteJid = trim((string)($postData['remote_jid'] ?? ''));

    $allowedStatuses = ['SENDING', 'SENT', 'DELIVERED', 'READ', 'PLAYED', 'FAILED', 'UNKNOWN'];
    if (($messageUid === '' && $whatsappMsgId === '' && $tempClientId === '') || $accountId === '' || !in_array($newStatus, $allowedStatuses, true)) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "result" => "rejected",
            "message" => "Invalid message identifier, account_id, or status"
        ]);
        exit;
    }

    try {
        if (!$pdo) {
            throw new Exception("Database connection unavailable");
        }

        $rank = ['SENDING' => 0, 'SENT' => 1, 'DELIVERED' => 2, 'READ' => 3, 'PLAYED' => 4];
        $resultCode = 'unmatched';
        $canonicalUid = $messageUid !== '' ? $messageUid : $whatsappMsgId;
        $canonicalWaId = $whatsappMsgId !== '' ? $whatsappMsgId : $messageUid;
        $finalStatus = $newStatus;

        // Lock-free indexed lookup (avoids InnoDB gap-lock deadlocks & OR full-scans under bulk-album receipt bursts)
        $row = null;
        if ($whatsappMsgId !== '') {
            $s1 = $pdo->prepare("SELECT `id`, `message_uid`, `whatsapp_msg_id`, `remote_jid`, `status` FROM `messages` WHERE `whatsapp_msg_id` = ? AND `direction` = 'outbound' ORDER BY `id` DESC LIMIT 1");
            $s1->execute([$whatsappMsgId]);
            $row = $s1->fetch(PDO::FETCH_ASSOC);
        }
        if (!$row && $messageUid !== '') {
            $s2 = $pdo->prepare("SELECT `id`, `message_uid`, `whatsapp_msg_id`, `remote_jid`, `status` FROM `messages` WHERE `message_uid` = ? AND `direction` = 'outbound' ORDER BY `id` DESC LIMIT 1");
            $s2->execute([$messageUid]);
            $row = $s2->fetch(PDO::FETCH_ASSOC);
        }
        if (!$row && $tempClientId !== '') {
            try {
                $s3 = $pdo->prepare("SELECT `id`, `message_uid`, `whatsapp_msg_id`, `remote_jid`, `status` FROM `messages` WHERE `temp_client_id` = ? AND `direction` = 'outbound' ORDER BY `id` DESC LIMIT 1");
                $s3->execute([$tempClientId]);
                $row = $s3->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $eTmpCol) {}
        }

        // Check bulk album child photo IDs (photos #2..N) via PRIMARY KEY lookup
        $childUpdated = false;
        $childParentAggStatus = null;
        if (!$row && $whatsappMsgId !== '') {
            try {
                $chStmt = $pdo->prepare("SELECT `child_wa_msg_id`, `parent_message_id`, `parent_wa_msg_id`, `status` FROM `message_bulk_children` WHERE `child_wa_msg_id` = ? LIMIT 1");
                $chStmt->execute([$whatsappMsgId]);
                $childRow = $chStmt->fetch(PDO::FETCH_ASSOC);
                if ($childRow) {
                    $chCur = strtoupper(trim((string)($childRow['status'] ?? 'SENT')));
                    $chCurRank = array_key_exists($chCur, $rank) ? $rank[$chCur] : -1;
                    $chNewRank = array_key_exists($newStatus, $rank) ? $rank[$newStatus] : -1;
                    $isChildFail = in_array($newStatus, ['FAILED', 'UNKNOWN'], true);
                    if (($isChildFail && $chCurRank < 2 && $chCur !== $newStatus) || (!$isChildFail && $chNewRank > $chCurRank)) {
                        $pdo->prepare("UPDATE `message_bulk_children` SET `status` = ? WHERE `child_wa_msg_id` = ?")
                            ->execute([$newStatus, $whatsappMsgId]);
                        $childUpdated = true;
                    }
                    $parentId = (int)$childRow['parent_message_id'];
                    if ($parentId > 0) {
                        $pStmt = $pdo->prepare("SELECT `id`, `message_uid`, `whatsapp_msg_id`, `remote_jid`, `status` FROM `messages` WHERE `id` = ? LIMIT 1");
                        $pStmt->execute([$parentId]);
                        $row = $pStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        // Aggregate children so parent advances to DELIVERED/READ once all tracked children reach that rank
                        $sibStmt = $pdo->prepare("SELECT `status` FROM `message_bulk_children` WHERE `parent_message_id` = ?");
                        $sibStmt->execute([$parentId]);
                        $sibStatuses = $sibStmt->fetchAll(PDO::FETCH_COLUMN);
                        if (!empty($sibStatuses)) {
                            $minRank = 99;
                            foreach ($sibStatuses as $st) {
                                $su = strtoupper(trim((string)$st));
                                $sr = array_key_exists($su, $rank) ? $rank[$su] : 0;
                                if ($sr < $minRank) $minRank = $sr;
                            }
                            if ($minRank === 4) $childParentAggStatus = 'PLAYED';
                            elseif ($minRank === 3) $childParentAggStatus = 'READ';
                            elseif ($minRank === 2) $childParentAggStatus = 'DELIVERED';
                            elseif ($minRank === 1) $childParentAggStatus = 'SENT';
                        }
                        if ($childParentAggStatus === null) {
                            $childParentAggStatus = $row ? strtoupper(trim((string)($row['status'] ?? 'SENT'))) : $newStatus;
                        }
                    }
                    if (!$row) {
                        $resultCode = $childUpdated ? 'child_updated' : 'unchanged';
                    }
                }
            } catch (Exception $eBulkChild) {
                // Table may not exist yet before the first bulk photo #2..N registers
            }
        }

        if ($row) {
            $canonicalUid = (string)($row['message_uid'] ?: $canonicalUid);
            $canonicalWaId = (string)($row['whatsapp_msg_id'] ?: $canonicalWaId);
            $curStatus = strtoupper(trim((string)($row['status'] ?? 'SENDING')));
            $curRank = array_key_exists($curStatus, $rank) ? $rank[$curStatus] : -1;
            $targetStatus = ($childParentAggStatus !== null) ? $childParentAggStatus : $newStatus;
            $isFailureUpdate = in_array($targetStatus, ['FAILED', 'UNKNOWN'], true);
            $isConfirmedState = in_array($curStatus, ['DELIVERED', 'READ', 'PLAYED'], true);

            $shouldUpdate = false;
            if ($isFailureUpdate) {
                $shouldUpdate = !$isConfirmedState && ($curStatus !== $targetStatus);
            } else {
                $newRank = array_key_exists($targetStatus, $rank) ? $rank[$targetStatus] : -1;
                $shouldUpdate = ($newRank > $curRank);
            }

            if ($shouldUpdate) {
                // Single atomic monotonic UPDATE (no beginTransaction / no FOR UPDATE)
                $upStmt = $pdo->prepare("
                    UPDATE `messages`
                    SET `status` = ?
                    WHERE `id` = ?
                      AND (
                        (? IN ('FAILED', 'UNKNOWN') AND UPPER(COALESCE(`status`, '')) NOT IN ('DELIVERED', 'READ', 'PLAYED'))
                        OR (? = 'PLAYED' AND UPPER(COALESCE(`status`, '')) != 'PLAYED')
                        OR (? = 'READ' AND UPPER(COALESCE(`status`, '')) NOT IN ('READ', 'PLAYED'))
                        OR (? = 'DELIVERED' AND UPPER(COALESCE(`status`, '')) NOT IN ('DELIVERED', 'READ', 'PLAYED'))
                        OR (? = 'SENT' AND UPPER(COALESCE(`status`, '')) NOT IN ('SENT', 'DELIVERED', 'READ', 'PLAYED'))
                      )
                ");
                $upStmt->execute([$targetStatus, $row['id'], $targetStatus, $targetStatus, $targetStatus, $targetStatus, $targetStatus]);
                $resultCode = ($upStmt->rowCount() > 0) ? 'updated' : ($childUpdated ? 'child_updated' : 'unchanged');
                $finalStatus = $targetStatus;
            } else {
                $resultCode = $childUpdated ? 'child_updated' : 'unchanged';
                $finalStatus = $curStatus ?: $targetStatus;
            }
        }

        if ($resultCode === 'updated' && function_exists('publishRealtimeEvent')) {
            publishRealtimeEvent($pdo, 'message_status_update', [
                'message_uid' => $canonicalUid,
                'whatsapp_msg_id' => $canonicalWaId,
                'account_id' => $accountId,
                'remote_jid' => $remoteJid !== '' ? $remoteJid : ($row['remote_jid'] ?? null),
                'status' => $finalStatus,
                'timestamp_epoch' => time()
            ]);
        }

        echo json_encode([
            "status" => "success",
            "result" => $resultCode,
            "message" => "Message status processed ({$resultCode})",
            "message_uid" => $canonicalUid,
            "whatsapp_msg_id" => $canonicalWaId,
            "account_id" => $accountId,
            "message_status" => $finalStatus
        ]);
        exit;
    } catch (Exception $e) {
        if ($pdo && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(["status" => "error", "result" => "rejected", "message" => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// 3. WHATSAPP ACCOUNT CONFIGURATION & BRAND BANNER
// =========================================================================
if ($action === 'get_config') {
    if (file_exists($configFile)) {
        $configData = json_decode(file_get_contents($configFile), true);
    } else {
        $configData = [
            "id" => 1,
            "business_name" => "GRM Garments Business Hub",
            "display_name" => "GRM Garments Official",
            "brand_name" => "Blue Berry 💙",
            "phone_number" => "+91 98765 43210",
            "status" => "CONNECTED"
        ];
    }
    $configData['bridge_url'] = defined('BRIDGE_URL') ? BRIDGE_URL : '';
    echo json_encode(["status" => "success", "data" => $configData]);
    exit;
}

if ($action === 'sync_bridge_url' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $postData = json_decode($rawInput, true) ?: $_POST;
    $newBridgeUrl = trim($postData['bridge_url'] ?? '');
    $secret = trim($postData['secret'] ?? '');

    if ($secret !== 'GRM_BRIDGE_AUTO_SYNC_2026' || empty($newBridgeUrl)) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Unauthorized or empty bridge URL"]);
        exit;
    }

    if (strpos($newBridgeUrl, 'trycloudflare.com') !== false) {
        echo json_encode(["status" => "ignored", "message" => "Cloudflare tunnels are retired; Hostinger Node.js bridge is active."]);
        exit;
    }

    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    $currentConfig['bridge_url'] = rtrim($newBridgeUrl, '/');
    $currentConfig['last_bridge_sync'] = date("Y-m-d H:i:s");
    atomicWriteJson($configFile, $currentConfig);

    // Also update .env file if it exists
    $envPath = dirname(__DIR__) . '/.env';
    if (!file_exists($envPath)) $envPath = __DIR__ . '/.env';
    if (file_exists($envPath)) {
        $envContent = file_get_contents($envPath);
        if (preg_match('/^BRIDGE_URL=.*/m', $envContent)) {
            $envContent = preg_replace('/^BRIDGE_URL=.*/m', 'BRIDGE_URL=' . $currentConfig['bridge_url'], $envContent);
        } else {
            $envContent .= "\nBRIDGE_URL=" . $currentConfig['bridge_url'];
        }
        @file_put_contents($envPath, $envContent);
    }

    echo json_encode([
        "status" => "success",
        "message" => "Bridge URL synchronized successfully",
        "bridge_url" => $currentConfig['bridge_url'],
        "synced_at" => $currentConfig['last_bridge_sync']
    ]);
    exit;
}

if ($action === 'save_config' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true);

    if (empty($postData['phone_number'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Phone number is required"]);
        exit;
    }

    $slotId = $postData['account_id'] ?? $postData['accountId'] ?? $postData['account_slot'] ?? 'account_1';
    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    
    // Only update root phone/status config if saving Primary account (account_1)
    if ($slotId === 'account_1') {
        $updatedConfig = array_merge($currentConfig, $postData);
        $updatedConfig['status'] = 'CONNECTED';
    } else {
        $updatedConfig = $currentConfig;
    }
    $updatedConfig['last_sync'] = date("Y-m-d H:i:s");

    // Always update connected_lines array with slot isolation
    if (!isset($updatedConfig['connected_lines']) || !is_array($updatedConfig['connected_lines'])) {
        $updatedConfig['connected_lines'] = [];
    }
    $found = false;
    foreach ($updatedConfig['connected_lines'] as &$line) {
        if (($line['id'] ?? '') === $slotId) {
            $line['status'] = 'CONNECTED';
            $line['phone_number'] = $postData['phone_number'];
            if (!empty($postData['display_name'])) $line['label'] = $postData['display_name'];
            $found = true;
            break;
        }
    }
    if (!$found) {
        $updatedConfig['connected_lines'][] = [
            'id' => $slotId,
            'label' => $postData['display_name'] ?? ($slotId === 'account_1' ? 'Primary WhatsApp' : "WhatsApp Line ($slotId)"),
            'phone_number' => $postData['phone_number'],
            'status' => 'CONNECTED',
            'qr_code' => null
        ];
    }

    atomicWriteJson($configFile, $updatedConfig);

    // Update MySQL with slot isolation
    if ($pdo) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO `whatsapp_accounts` (`account_slot`, `phone_number`, `business_name`, `display_name`, `brand_name`, `status`)
                VALUES (?, ?, ?, ?, ?, 'CONNECTED')
                ON DUPLICATE KEY UPDATE 
                    `phone_number` = VALUES(`phone_number`),
                    `business_name` = VALUES(`business_name`),
                    `display_name` = VALUES(`display_name`),
                    `brand_name` = VALUES(`brand_name`),
                    `status` = 'CONNECTED'
            ");
            $stmt->execute([
                $slotId,
                $postData['phone_number'],
                $postData['business_name'] ?? 'GRM Garments',
                $postData['display_name'] ?? ($slotId === 'account_1' ? 'GRM Garments Official' : "WhatsApp Line ($slotId)"),
                $postData['brand_name'] ?? 'Blue Berry 💙'
            ]);
        } catch (Exception $e) {}
    }

    // Auto-sync brand name with live Bridge Server
    try {
        $brandToSync = $updatedConfig['display_name'] ?? $updatedConfig['brand_name'] ?? 'GRM Garments Official';
        $ch = curl_init($bridgeUrl . '/api/accounts/update_profile');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, getBridgeAuthHeaders());
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['brandName' => $brandToSync]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);
    } catch (Exception $e) {}

    echo json_encode([
        "status" => "success", 
        "message" => "WhatsApp Phone Number and Brand Configuration saved and synced with Live Bridge", 
        "data" => $updatedConfig
    ]);
    exit;
}

// =========================================================================
// SYNC ACCOUNT STATUS (From WhatsApp Bridge to Hostinger Database)
// =========================================================================
if ($action === 'sync_account_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $slotId = $data['account_slot'] ?? $data['account_id'] ?? 'account_1';
    $status = strtoupper($data['status'] ?? 'DISCONNECTED');
    $phoneNumber = $data['phone_number'] ?? null;
    $qrCode = $data['qr_code'] ?? null;
    $connectedName = $data['connected_name'] ?? null;
    $label = $data['label'] ?? ($slotId === 'account_1' ? 'Primary WhatsApp' : 'WhatsApp Line');

    // 1. Update config file
    $cfg = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    if (!isset($cfg['connected_lines']) || !is_array($cfg['connected_lines'])) {
        $cfg['connected_lines'] = [];
    }

    // If explicit disconnect or forced unbind is provided by authenticated admin, allow the update immediately!
    $isExplicitDisconnect = !empty($data['force_disconnect']) || !empty($data['explicit_disconnect']) || !empty($data['force']);
    $isForceReassign = !empty($data['force_reassign']);
    $hasValidQr = ($status === 'SCAN_QR' && !empty($qrCode));

    // Cross-slot phone swap / duplicate guard: never let slot A overwrite MySQL/config with a phone already CONNECTED on slot B
    if ($status === 'CONNECTED' && !empty($phoneNumber) && !$isForceReassign && $pdo) {
        $incomingDigits = preg_replace('/\D/', '', (string)$phoneNumber);
        $incoming10 = strlen($incomingDigits) >= 10 ? substr($incomingDigits, -10) : '';
        if (strlen($incoming10) === 10) {
            try {
                $dupStmt = $pdo->prepare("SELECT `account_slot`, `phone_number` FROM `whatsapp_accounts` WHERE `account_slot` <> ? AND `status` = 'CONNECTED'");
                $dupStmt->execute([$slotId]);
                $otherRows = $dupStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($otherRows as $otherRow) {
                    $otherDigits = preg_replace('/\D/', '', (string)($otherRow['phone_number'] ?? ''));
                    $other10 = strlen($otherDigits) >= 10 ? substr($otherDigits, -10) : '';
                    if ($other10 === $incoming10) {
                        $ownerSlot = $otherRow['account_slot'];
                        error_log("[Slot Guard] Blocked sync_account_status: $slotId attempted to claim $incoming10 already CONNECTED on $ownerSlot.");
                        http_response_code(409);
                        echo json_encode([
                            "status" => "error",
                            "code" => "SLOT_PHONE_CONFLICT",
                            "message" => "Phone ending " . substr($incoming10, -4) . " is already connected on $ownerSlot; refusing to overwrite $slotId."
                        ]);
                        exit;
                    }
                }
            } catch (Exception $eSlotChk) {
                error_log("[Slot Guard] Conflict check error: " . $eSlotChk->getMessage());
            }
        }
    }

    if (($status === 'DISCONNECTED' || $status === 'LOGGED_OUT' || ($status === 'SCAN_QR' && empty($qrCode))) && !$isExplicitDisconnect) {
        $alreadyConnected = false;
        $connectedPhone = null;

        // Check MySQL database first (authoritative single source of truth)
        if ($pdo) {
            try {
                $chkStmt = $pdo->prepare("SELECT `status`, `phone_number` FROM `whatsapp_accounts` WHERE `account_slot` = ? LIMIT 1");
                $chkStmt->execute([$slotId]);
                $currAcc = $chkStmt->fetch(PDO::FETCH_ASSOC);
                if ($currAcc && ($currAcc['status'] ?? '') === 'CONNECTED' && !empty($currAcc['phone_number']) && $currAcc['phone_number'] !== 'Awaiting Link') {
                    $alreadyConnected = true;
                    $connectedPhone = $currAcc['phone_number'];
                }
            } catch (Exception $eDbChk) {}
        }

        // Check config file cache
        if (!$alreadyConnected && isset($cfg['connected_lines']) && is_array($cfg['connected_lines'])) {
            foreach ($cfg['connected_lines'] as $existingLine) {
                if (($existingLine['id'] ?? '') === $slotId && ($existingLine['status'] ?? '') === 'CONNECTED' && !empty($existingLine['phone_number']) && $existingLine['phone_number'] !== 'Awaiting Link') {
                    $alreadyConnected = true;
                    $connectedPhone = $existingLine['phone_number'];
                    break;
                }
            }
        }

        if ($alreadyConnected) {
            echo json_encode([
                "status" => "success",
                "message" => "Account $slotId is already authenticated & LIVE ($connectedPhone). Spurious $status demotion blocked."
            ]);
            exit;
        }
    }
    $found = false;
    foreach ($cfg['connected_lines'] as &$line) {
        if (($line['id'] ?? '') === $slotId) {
            $line['status'] = $status;
            if ($phoneNumber) $line['phone_number'] = $phoneNumber;
            if ($status === 'DISCONNECTED' || $status === 'LOGGED_OUT') {
                $line['phone_number'] = 'Awaiting Link';
                unset($line['qr_code']);
            } else if ($status === 'CONNECTED') {
                unset($line['qr_code']);
            } else if ($qrCode) {
                $line['qr_code'] = $qrCode;
            }
            $line['label'] = $label;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $cfg['connected_lines'][] = [
            'id' => $slotId,
            'label' => $label,
            'phone_number' => ($status === 'CONNECTED' && $phoneNumber) ? $phoneNumber : 'Awaiting Link',
            'status' => $status,
            'qr_code' => ($status === 'CONNECTED' || $status === 'DISCONNECTED' || $status === 'LOGGED_OUT') ? null : $qrCode
        ];
    }
    if ($slotId === 'account_1') {
        $cfg['status'] = $status;
        if ($phoneNumber && $status === 'CONNECTED') $cfg['phone_number'] = $phoneNumber;
        if ($status === 'DISCONNECTED' || $status === 'LOGGED_OUT') $cfg['phone_number'] = 'Awaiting Link';
    }
    $cfg['last_sync'] = date("Y-m-d H:i:s");
    atomicWriteJson($configFile, $cfg);

    // 2. Update MySQL database
    if ($pdo) {
        try {
            $disconnectReason = $data['disconnect_reason'] ?? $data['last_disconnect_reason'] ?? null;
            $reconnectAttempts = isset($data['reconnect_attempts']) ? (int)$data['reconnect_attempts'] : 0;
            $now = date('Y-m-d H:i:s');
            $dbPhone = ($status === 'CONNECTED' && $phoneNumber) ? $phoneNumber : (($status === 'DISCONNECTED' || $status === 'LOGGED_OUT' || $status === 'SCAN_QR') ? 'Awaiting Link' : null);
            $dbQr = ($status === 'CONNECTED' || $status === 'DISCONNECTED' || $status === 'LOGGED_OUT') ? null : $qrCode;

            if ($status === 'CONNECTED') {
                $stmt = $pdo->prepare("
                    UPDATE `whatsapp_accounts` 
                    SET `status` = ?, 
                        `phone_number` = COALESCE(?, `phone_number`), 
                        `qr_code` = NULL, 
                        `display_name` = COALESCE(?, `display_name`),
                        `last_connected_at` = ?,
                        `last_disconnect_reason` = NULL,
                        `reconnect_attempts` = 0
                    WHERE `account_slot` = ?
                ");
                $stmt->execute([$status, $dbPhone, $label, $now, $slotId]);
            } else if ($status === 'RECONNECTING') {
                $stmt = $pdo->prepare("
                    UPDATE `whatsapp_accounts` 
                    SET `status` = ?, 
                        `display_name` = COALESCE(?, `display_name`),
                        `last_disconnected_at` = ?,
                        `last_disconnect_reason` = COALESCE(?, `last_disconnect_reason`),
                        `reconnect_attempts` = ?
                    WHERE `account_slot` = ?
                ");
                $stmt->execute([$status, $label, $now, $disconnectReason, $reconnectAttempts, $slotId]);
            } else if ($status === 'DISCONNECTED' || $status === 'LOGGED_OUT') {
                $stmt = $pdo->prepare("
                    UPDATE `whatsapp_accounts` 
                    SET `status` = ?, 
                        `phone_number` = 'Awaiting Link', 
                        `qr_code` = NULL, 
                        `display_name` = COALESCE(?, `display_name`),
                        `last_disconnected_at` = ?,
                        `last_disconnect_reason` = COALESCE(?, 'Disconnected'),
                        `reconnect_attempts` = 0
                    WHERE `account_slot` = ?
                ");
                $stmt->execute([$status, $label, $now, $disconnectReason, $slotId]);
            } else {
                $stmt = $pdo->prepare("
                    UPDATE `whatsapp_accounts` 
                    SET `status` = ?, 
                        `phone_number` = COALESCE(?, `phone_number`), 
                        `qr_code` = ?, 
                        `display_name` = COALESCE(?, `display_name`),
                        `reconnect_attempts` = ?
                    WHERE `account_slot` = ?
                ");
                $stmt->execute([$status, $dbPhone, $dbQr, $label, $reconnectAttempts, $slotId]);
            }

            if ($stmt->rowCount() === 0) {
                $check = $pdo->prepare("SELECT `id` FROM `whatsapp_accounts` WHERE `account_slot` = ? LIMIT 1");
                $check->execute([$slotId]);
                if (!$check->fetch()) {
                    $ins = $pdo->prepare("
                        INSERT INTO `whatsapp_accounts` (`account_slot`, `phone_number`, `business_name`, `display_name`, `brand_name`, `status`, `qr_code`, `last_connected_at`, `last_disconnected_at`, `last_disconnect_reason`, `reconnect_attempts`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $ins->execute([
                        $slotId,
                        $dbPhone ?: 'Awaiting Link',
                        'GRM Garments Business Hub',
                        $label,
                        $label,
                        $status,
                        $dbQr,
                        ($status === 'CONNECTED' ? $now : null),
                        (in_array($status, ['DISCONNECTED', 'LOGGED_OUT', 'RECONNECTING']) ? $now : null),
                        $disconnectReason,
                        $reconnectAttempts
                    ]);
                }
            }
        } catch (Exception $e) {}
    }

    // 3. Publish account status update to MySQL realtime outbox
    if (function_exists('publishRealtimeEvent')) {
        publishRealtimeEvent($pdo, 'accounts_updated', [
            'action' => 'status_sync',
            'account_slot' => $slotId,
            'status' => $status,
            'phone_number' => $phoneNumber,
            'has_qr' => !empty($qrCode),
            'timestamp' => time()
        ]);
    }

    echo json_encode(["status" => "success", "message" => "Account $slotId status synced: $status"]);
    exit;
}

// =========================================================================
// REQUEST WHATSAPP QR RELAY (Fallback when browser cannot reach Bridge HTTP)
// =========================================================================
if ($action === 'request_whatsapp_qr' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $slotId = trim($data['account_slot'] ?? ($data['accountId'] ?? 'account_1'));
    if (empty($slotId)) $slotId = 'account_1';

    $storageDir = __DIR__ . '/storage';
    if (!is_dir($storageDir)) @mkdir($storageDir, 0777, true);
    $cmdFile = $storageDir . '/bridge_commands.json';

    $commands = [];
    if (file_exists($cmdFile)) {
        $decoded = json_decode(@file_get_contents($cmdFile), true);
        if (is_array($decoded)) $commands = $decoded;
    }

    // Deduplicate pending refresh_qr for the same slot
    $now = time();
    $commands = array_values(array_filter($commands, function($cmd) use ($slotId, $now) {
        if (!is_array($cmd)) return false;
        if (($now - (int)($cmd['requested_at'] ?? 0)) > 300) return false;
        return !($cmd['action'] === 'refresh_qr' && ($cmd['account_slot'] ?? '') === $slotId);
    }));
    $commands[] = [
        'action' => 'refresh_qr',
        'account_slot' => $slotId,
        'force_reset' => true,
        'requested_at' => $now
    ];
    @file_put_contents($cmdFile, json_encode($commands, JSON_PRETTY_PRINT));

    if ($pdo) {
        try {
            $pdo->prepare("UPDATE `whatsapp_accounts` SET `status` = 'CONNECTING', `qr_code` = NULL WHERE `account_slot` = ?")->execute([$slotId]);
        } catch (Exception $e) {}
    }

    echo json_encode(["status" => "success", "message" => "QR generation queued for $slotId", "account_slot" => $slotId]);
    exit;
}

if ($action === 'get_bridge_commands') {
    $cmdFile = __DIR__ . '/storage/bridge_commands.json';
    $commands = [];
    if (file_exists($cmdFile)) {
        $raw = @file_get_contents($cmdFile);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $now = time();
            $commands = array_values(array_filter($decoded, function($cmd) use ($now) {
                return is_array($cmd) && (($now - (int)($cmd['requested_at'] ?? 0)) <= 300);
            }));
        }
        @file_put_contents($cmdFile, '[]');
    }
    echo json_encode(["status" => "success", "commands" => $commands]);
    exit;
}

// =========================================================================
// WHATSAPP BAILEYS PERMANENT SESSION PERSISTENCE & DISTRIBUTED LOCKING
// =========================================================================
function getSessionEncryptionKey(): string {
    $rawKey = (string)(getenv('SESSION_ENCRYPTION_KEY') ?: (getenv('BRIDGE_RECEIPT_SECRET') ?: (getenv('BRIDGE_INTERNAL_SECRET') ?: ($_ENV['SESSION_ENCRYPTION_KEY'] ?? ($_ENV['BRIDGE_RECEIPT_SECRET'] ?? '')))));
    if ($rawKey === '' && is_readable(__DIR__ . '/.env')) {
        $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($envLines)) {
            foreach ($envLines as $envLine) {
                $envLine = trim($envLine);
                if ($envLine === '' || $envLine[0] === '#') continue;
                if (preg_match('/^(SESSION_ENCRYPTION_KEY|BRIDGE_RECEIPT_SECRET|BRIDGE_INTERNAL_SECRET)\s*=\s*(.*)$/', $envLine, $m)) {
                    $val = trim($m[2], " \t\n\r\0\x0B\"'");
                    if ($val !== '') {
                        $rawKey = $val;
                        break;
                    }
                }
            }
        }
    }
    if ($rawKey === '') {
        $rawKey = (defined('DB_NAME') ? DB_NAME : 'grm_crm_db') . '|' . (defined('DB_USER') ? DB_USER : 'root') . '|' . (defined('DB_PASS') ? DB_PASS : '');
    }
    return hash('sha256', $rawKey, true);
}

function encryptAuthSessionData(string $plaintext): string {
    if (!function_exists('openssl_encrypt')) {
        return $plaintext;
    }
    $key = getSessionEncryptionKey();
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false) {
        return $plaintext;
    }
    return 'ENC:v1:' . base64_encode($iv . $tag . $cipher);
}

function decryptAuthSessionData(string $stored): string {
    if (!str_starts_with($stored, 'ENC:v1:')) {
        // Legacy plaintext row: preserve seamlessly without deleting production sessions
        return $stored;
    }
    if (!function_exists('openssl_decrypt')) {
        return '';
    }
    $raw = base64_decode(substr($stored, 7), true);
    if ($raw === false || strlen($raw) < 28) {
        return '';
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', getSessionEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag, '');
    return ($plain === false) ? '' : $plain;
}

function ensureAccountLocksTable(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!isset($_GET['migrate']) && file_exists(__DIR__ . '/config/.db_migrated')) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS `whatsapp_account_locks` (
        `account_slot` VARCHAR(50) PRIMARY KEY,
        `owner_id` VARCHAR(120) NOT NULL,
        `acquired_at` DATETIME NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `updated_at` DATETIME NOT NULL,
        INDEX `idx_wa_lock_expires` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

if ($action === 'acquire_account_lock' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(503);
        echo json_encode(["status" => "error", "code" => "DB_UNAVAILABLE", "message" => "Database unavailable"]);
        exit;
    }
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $slotId = trim((string)($data['account_slot'] ?? ($data['account_id'] ?? 'account_1')));
    $ownerId = trim((string)($data['owner_id'] ?? ''));
    $ttlSec = max(30, min(300, (int)($data['ttl_seconds'] ?? 90)));
    if ($slotId === '' || $ownerId === '') {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "account_slot and owner_id are required"]);
        exit;
    }
    try {
        ensureAccountLocksTable($pdo);
        $stmt = $pdo->prepare("
            INSERT INTO `whatsapp_account_locks` (`account_slot`, `owner_id`, `acquired_at`, `expires_at`, `updated_at`)
            VALUES (?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())
            ON DUPLICATE KEY UPDATE
                `acquired_at` = IF(`owner_id` = VALUES(`owner_id`) OR `expires_at` < NOW(), NOW(), `acquired_at`),
                `owner_id` = IF(`owner_id` = VALUES(`owner_id`) OR `expires_at` < NOW(), VALUES(`owner_id`), `owner_id`),
                `expires_at` = IF(`owner_id` = VALUES(`owner_id`) OR `expires_at` < NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), `expires_at`),
                `updated_at` = NOW()
        ");
        $stmt->execute([$slotId, $ownerId, $ttlSec, $ttlSec]);

        $chk = $pdo->prepare("SELECT `owner_id`, `expires_at` FROM `whatsapp_account_locks` WHERE `account_slot` = ? LIMIT 1");
        $chk->execute([$slotId]);
        $row = $chk->fetch(PDO::FETCH_ASSOC);
        $acquired = ($row && $row['owner_id'] === $ownerId);
        echo json_encode([
            "status" => "success",
            "acquired" => $acquired,
            "account_slot" => $slotId,
            "holder" => $row['owner_id'] ?? null,
            "expires_at" => $row['expires_at'] ?? null
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'renew_account_lock' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(503);
        echo json_encode(["status" => "error", "code" => "DB_UNAVAILABLE", "message" => "Database unavailable"]);
        exit;
    }
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $slotId = trim((string)($data['account_slot'] ?? ($data['account_id'] ?? 'account_1')));
    $ownerId = trim((string)($data['owner_id'] ?? ''));
    $ttlSec = max(30, min(300, (int)($data['ttl_seconds'] ?? 90)));
    try {
        ensureAccountLocksTable($pdo);
        $stmt = $pdo->prepare("UPDATE `whatsapp_account_locks` SET `expires_at` = DATE_ADD(NOW(), INTERVAL ? SECOND), `updated_at` = NOW() WHERE `account_slot` = ? AND `owner_id` = ?");
        $stmt->execute([$ttlSec, $slotId, $ownerId]);
        echo json_encode(["status" => "success", "renewed" => ($stmt->rowCount() > 0)]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'release_account_lock' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        echo json_encode(["status" => "success", "released" => false]);
        exit;
    }
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $slotId = trim((string)($data['account_slot'] ?? ($data['account_id'] ?? 'account_1')));
    $ownerId = trim((string)($data['owner_id'] ?? ''));
    try {
        ensureAccountLocksTable($pdo);
        $stmt = $pdo->prepare("DELETE FROM `whatsapp_account_locks` WHERE `account_slot` = ? AND `owner_id` = ?");
        $stmt->execute([$slotId, $ownerId]);
        echo json_encode(["status" => "success", "released" => ($stmt->rowCount() > 0)]);
        exit;
    } catch (Exception $e) {
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

function ensureAuthSessionsVersionColumns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (!isset($_GET['migrate']) && file_exists(__DIR__ . '/config/.db_migrated')) {
        return;
    }
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `whatsapp_auth_sessions`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $lower = array_map('strtolower', $cols);
        if (!in_array('session_version', $lower, true)) {
            $pdo->exec("ALTER TABLE `whatsapp_auth_sessions` ADD COLUMN `session_version` BIGINT NOT NULL DEFAULT 1");
        }
        if (!in_array('last_owner_id', $lower, true)) {
            $pdo->exec("ALTER TABLE `whatsapp_auth_sessions` ADD COLUMN `last_owner_id` VARCHAR(120) NULL");
        }
    } catch (Exception $e) {}
}

if ($action === 'verify_bridge_auth') {
    echo json_encode([
        "status" => "success",
        "authenticated" => true,
        "db_ok" => (bool)$pdo,
        "timestamp" => date('c')
    ]);
    exit;
}

if ($action === 'save_auth_session' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $slotId = $data['account_slot'] ?? $data['account_id'] ?? 'account_1';
    $ownerId = trim((string)($data['owner_id'] ?? ''));
    $files = $data['files'] ?? [];
    if (!empty($data['file_id']) && isset($data['data'])) {
        $files[$data['file_id']] = $data['data'];
    }

    if (!$pdo) {
        http_response_code(503);
        echo json_encode(["status" => "error", "code" => "DB_UNAVAILABLE", "message" => "Database unavailable"]);
        exit;
    }

    if (!empty($files) && is_array($files)) {
        try {
            ensureAccountLocksTable($pdo);
            ensureAuthSessionsVersionColumns($pdo);

            // Prevent an old bridge instance from overwriting session data after losing its distributed lock
            if ($ownerId !== '') {
                $lkStmt = $pdo->prepare("SELECT `owner_id`, (`expires_at` >= NOW()) AS `is_active` FROM `whatsapp_account_locks` WHERE `account_slot` = ? LIMIT 1");
                $lkStmt->execute([$slotId]);
                $lkRow = $lkStmt->fetch(PDO::FETCH_ASSOC);
                if ($lkRow && !empty($lkRow['is_active']) && $lkRow['owner_id'] !== $ownerId) {
                    http_response_code(409);
                    echo json_encode([
                        "status" => "error",
                        "code" => "LOCK_LOST",
                        "message" => "Account lock is held by a newer bridge instance.",
                        "holder" => $lkRow['owner_id']
                    ]);
                    exit;
                }
            }

            // Validate creds.json if present so partial/empty credentials never overwrite valid DB state
            if (isset($files['creds.json'])) {
                $parsedCreds = json_decode((string)$files['creds.json'], true);
                if (!is_array($parsedCreds) || (empty($parsedCreds['me']['id']) && empty($parsedCreds['registered']) && empty($parsedCreds['noiseKey']))) {
                    http_response_code(400);
                    echo json_encode(["status" => "error", "code" => "INVALID_CREDS", "message" => "Refusing to overwrite with incomplete creds.json"]);
                    exit;
                }
            }

            $verStmt = $pdo->prepare("SELECT COALESCE(MAX(`session_version`), 0) FROM `whatsapp_auth_sessions` WHERE `account_slot` = ?");
            $verStmt->execute([$slotId]);
            $nextVersion = ((int)$verStmt->fetchColumn()) + 1;

            $stmt = $pdo->prepare("
                INSERT INTO `whatsapp_auth_sessions` (`account_slot`, `file_id`, `data`, `session_version`, `last_owner_id`, `updated_at`)
                VALUES (?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE `data` = VALUES(`data`), `session_version` = VALUES(`session_version`), `last_owner_id` = VALUES(`last_owner_id`), `updated_at` = NOW()
            ");
            foreach ($files as $fileId => $content) {
                if (is_string($fileId) && strlen($fileId) > 0 && is_string($content)) {
                    $encryptedContent = encryptAuthSessionData($content);
                    $stmt->execute([$slotId, $fileId, $encryptedContent, $nextVersion, ($ownerId !== '' ? $ownerId : null)]);
                }
            }
            echo json_encode(["status" => "success", "encrypted" => true, "session_version" => $nextVersion, "message" => "Saved " . count($files) . " encrypted session files for $slotId"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "No files to save"]);
    exit;
}

if ($action === 'get_auth_session') {
    if (!$pdo) {
        http_response_code(503);
        echo json_encode(["status" => "error", "code" => "DB_UNAVAILABLE", "message" => "Database unavailable"]);
        exit;
    }
    $rawJson = file_get_contents('php://input');
    $jsonBody = $rawJson ? (json_decode($rawJson, true) ?: []) : [];
    // NEVER default a missing slot to 'account_1' — doing so clones account_1's WhatsApp session into other slots!
    $slotId = trim((string)($_GET['account_slot'] ?? $_GET['account_id'] ?? ($jsonBody['account_slot'] ?? ($jsonBody['account_id'] ?? ($_POST['account_slot'] ?? ($_POST['account_id'] ?? ''))))));
    if ($slotId === '') {
        http_response_code(400);
        echo json_encode(["status" => "error", "code" => "MISSING_SLOT", "message" => "account_slot is required"]);
        exit;
    }
    $filesMap = [];
    $sessionVersion = 0;
    try {
        ensureAuthSessionsVersionColumns($pdo);
        $stmt = $pdo->prepare("SELECT `file_id`, `data`, `session_version` FROM `whatsapp_auth_sessions` WHERE `account_slot` = ?");
        $stmt->execute([$slotId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $decrypted = decryptAuthSessionData((string)$r['data']);
            if ($decrypted !== '') {
                $filesMap[$r['file_id']] = $decrypted;
                $v = (int)($r['session_version'] ?? 0);
                if ($v > $sessionVersion) $sessionVersion = $v;
            }
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "code" => "DB_ERROR", "message" => $e->getMessage()]);
        exit;
    }
    echo json_encode([
        "status" => "success",
        "account_slot" => $slotId,
        "session_version" => $sessionVersion,
        "files" => $filesMap,
        "count" => count($filesMap)
    ]);
    exit;
}

if ($action === 'clear_auth_session' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;
    $slotId = $data['account_slot'] ?? $data['account_id'] ?? 'account_1';
    $ownerId = trim((string)($data['owner_id'] ?? ''));
    $reason = trim((string)($data['reason'] ?? 'explicit'));
    if (!$pdo) {
        http_response_code(503);
        echo json_encode(["status" => "error", "code" => "DB_UNAVAILABLE", "message" => "Database unavailable"]);
        exit;
    }
    try {
        ensureAccountLocksTable($pdo);
        if ($ownerId !== '') {
            $lkStmt = $pdo->prepare("SELECT `owner_id`, (`expires_at` >= NOW()) AS `is_active` FROM `whatsapp_account_locks` WHERE `account_slot` = ? LIMIT 1");
            $lkStmt->execute([$slotId]);
            $lkRow = $lkStmt->fetch(PDO::FETCH_ASSOC);
            if ($lkRow && !empty($lkRow['is_active']) && $lkRow['owner_id'] !== $ownerId) {
                http_response_code(409);
                echo json_encode(["status" => "error", "code" => "LOCK_LOST", "message" => "Cannot clear session held by another active bridge."]);
                exit;
            }
        }
        $stmt = $pdo->prepare("DELETE FROM `whatsapp_auth_sessions` WHERE `account_slot` = ?");
        $stmt->execute([$slotId]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
    echo json_encode(["status" => "success", "reason" => $reason, "message" => "Auth session for $slotId cleared from database"]);
    exit;
}

if ($action === 'toggle_autoreply' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true) ?: [];

    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    if (isset($postData['enabled'])) {
        $currentConfig['autoReplyEnabled'] = (bool)$postData['enabled'];
    } else {
        $currentConfig['autoReplyEnabled'] = empty($currentConfig['autoReplyEnabled']);
    }

    if (isset($postData['cooldownMinutes'])) {
        $currentConfig['autoReplyCooldownMinutes'] = (int)$postData['cooldownMinutes'];
    }
    if (isset($postData['keywordMatching'])) {
        $currentConfig['autoReplyKeywordMatching'] = (bool)$postData['keywordMatching'];
    }

    atomicWriteJson($configFile, $currentConfig);

    // Propagate to live Node Bridge
    $bridgeRes = null;
    try {
        $ch = curl_init($bridgeUrl . '/api/autoreply/toggle');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, getBridgeAuthHeaders());
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'enabled' => $currentConfig['autoReplyEnabled'],
            'cooldownMinutes' => $currentConfig['autoReplyCooldownMinutes'] ?? 0,
            'keywordMatching' => $currentConfig['autoReplyKeywordMatching'] ?? true
        ]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        $bridgeRes = curl_exec($ch);
        curl_close($ch);
    } catch (Exception $e) {}

    echo json_encode([
        "status" => "success",
        "enabled" => $currentConfig['autoReplyEnabled'],
        "message" => "Auto-reply is now " . ($currentConfig['autoReplyEnabled'] ? "ON" : "OFF"),
        "config" => $currentConfig
    ]);
    exit;
}

if ($action === 'get_autoreply') {
    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    echo json_encode([
        "status" => "success",
        "enabled" => isset($currentConfig['autoReplyEnabled']) ? (bool)$currentConfig['autoReplyEnabled'] : false,
        "cooldownMinutes" => $currentConfig['autoReplyCooldownMinutes'] ?? 0,
        "keywordMatching" => $currentConfig['autoReplyKeywordMatching'] ?? true,
        "rules" => $currentConfig['autoReplyRules'] ?? []
    ]);
    exit;
}

if ($action === 'get_autoreply_rules') {
    $rules = [];
    if ($pdo) {
        try {
            $stmt = $pdo->query("SELECT * FROM `auto_reply_rules` ORDER BY `created_at` ASC");
            $dbRules = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($dbRules)) {
                foreach ($dbRules as $r) {
                    $kws = $r['keywords'] ?? '[]';
                    if (is_string($kws)) {
                        $kws = json_decode($kws, true) ?: [$kws];
                    }
                    $rules[] = [
                        'id' => $r['id'],
                        'name' => $r['name'],
                        'keywords' => $kws,
                        'actionType' => $r['action_type'] ?? 'custom_text',
                        'action_type' => $r['action_type'] ?? 'custom_text',
                        'categoryId' => $r['category_id'] ?? null,
                        'category_id' => $r['category_id'] ?? null,
                        'replyText' => $r['reply_text'] ?? '',
                        'reply_text' => $r['reply_text'] ?? '',
                        'enabled' => isset($r['enabled']) ? (bool)$r['enabled'] : true,
                        'autoSend' => isset($r['auto_send']) ? (bool)$r['auto_send'] : true
                    ];
                }
            }
        } catch (Exception $e) {}
    }
    echo json_encode([
        "status" => "success",
        "rules" => $rules
    ]);
    exit;
}

if ($action === 'save_autoreply_rules' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true) ?: [];
    $rules = $postData['rules'] ?? [];

    // 1. Persist to MySQL auto_reply_rules table
    if ($pdo && is_array($rules)) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO `auto_reply_rules` (`id`, `name`, `keywords`, `action_type`, `category_id`, `reply_text`, `enabled`, `auto_send`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                    `name` = VALUES(`name`),
                    `keywords` = VALUES(`keywords`),
                    `action_type` = VALUES(`action_type`),
                    `category_id` = VALUES(`category_id`),
                    `reply_text` = VALUES(`reply_text`),
                    `enabled` = VALUES(`enabled`),
                    `auto_send` = VALUES(`auto_send`)
            ");

            $activeIds = [];
            foreach ($rules as $r) {
                if (empty($r['id'])) continue;
                $activeIds[] = $r['id'];
                $keywordsJson = is_array($r['keywords'] ?? null) 
                    ? json_encode($r['keywords'], JSON_UNESCAPED_UNICODE) 
                    : json_encode([$r['keywords'] ?? '']);
                $stmt->execute([
                    $r['id'],
                    $r['name'] ?? 'Pre-set Rule',
                    $keywordsJson,
                    $r['actionType'] ?? ($r['action_type'] ?? 'custom_text'),
                    $r['categoryId'] ?? ($r['category_id'] ?? null),
                    $r['replyText'] ?? ($r['reply_text'] ?? ''),
                    isset($r['enabled']) ? ($r['enabled'] ? 1 : 0) : 1,
                    isset($r['autoSend']) ? ($r['autoSend'] ? 1 : 0) : 1
                ]);
            }

            // Remove any rules from MySQL that were deleted in the UI
            if (!empty($activeIds)) {
                $inClause = implode(',', array_fill(0, count($activeIds), '?'));
                $delStmt = $pdo->prepare("DELETE FROM `auto_reply_rules` WHERE `id` NOT IN ($inClause)");
                $delStmt->execute($activeIds);
            }
        } catch (Exception $e) {
            error_log("Error saving auto_reply_rules to MySQL: " . $e->getMessage());
        }
    }

    // 2. Persist to config JSON file
    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    $currentConfig['autoReplyRules'] = $rules;
    atomicWriteJson($configFile, $currentConfig);

    // 3. Propagate to live Node Bridge
    try {
        $ch = curl_init($bridgeUrl . '/api/autoreply/rules');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, getBridgeAuthHeaders());
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['rules' => $rules]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_exec($ch);
        curl_close($ch);
    } catch (Exception $e) {}

    echo json_encode([
        "status" => "success",
        "source" => "MYSQL_AND_CONFIG",
        "message" => "Auto-reply rules updated successfully in MySQL and Bridge",
        "rules" => $rules
    ]);
    exit;
}

if ($action === 'disconnect_account' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true) ?: $_POST;
    $accountId = $postData['accountId'] ?? $postData['account_id'] ?? $postData['account_slot'] ?? $_POST['accountId'] ?? $_POST['account_id'] ?? 'account_1';

    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    if ($accountId === 'account_1') {
        $currentConfig['status'] = 'DISCONNECTED';
        $currentConfig['phone_number'] = 'Awaiting Link';
    }
    if (isset($currentConfig['connected_lines']) && is_array($currentConfig['connected_lines'])) {
        foreach ($currentConfig['connected_lines'] as &$l) {
            if (($l['id'] ?? '') === $accountId) {
                $l['status'] = 'DISCONNECTED';
                $l['phone_number'] = 'Awaiting Link';
                unset($l['qr_code']);
            }
        }
    }
    $currentConfig['last_sync'] = date("Y-m-d H:i:s");
    atomicWriteJson($configFile, $currentConfig);

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("
                UPDATE `whatsapp_accounts` 
                SET `status` = 'DISCONNECTED', 
                    `phone_number` = 'Awaiting Link',
                    `qr_code` = NULL,
                    `last_disconnected_at` = NOW(),
                    `last_disconnect_reason` = 'Admin disconnected via CRM',
                    `reconnect_attempts` = 0
                WHERE `account_slot` = ? 
                   OR (`id` = 1 AND ? = 'account_1')
            ");
            $stmt->execute([$accountId, $accountId]);
        } catch (Exception $e) {}
    }

    // Publish account disconnect to MySQL realtime outbox
    if (function_exists('publishRealtimeEvent')) {
        publishRealtimeEvent($pdo, 'accounts_updated', [
            'action' => 'disconnect',
            'account_slot' => $accountId,
            'status' => 'DISCONNECTED',
            'timestamp' => time()
        ]);
    }

    // Forward disconnect request directly to Baileys bridge to unlink session on mobile phone
    try {
        $ch = curl_init($bridgeUrl . '/api/accounts/disconnect');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, getBridgeAuthHeaders());
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['accountId' => $accountId]));
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_exec($ch);
        curl_close($ch);
    } catch (Exception $e) {}

    echo json_encode(["status" => "success", "message" => "Account $accountId disconnected in backend. Customer records safely preserved."]);
    exit;
}

if ($action === 'add_account_slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true);
    $accountId = $postData['accountId'] ?? '';
    $label = trim($postData['label'] ?? '');

    if (empty($accountId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "accountId is required"]);
        exit;
    }
    if (empty($label)) {
        $label = "WhatsApp Line ($accountId)";
    }

    $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
    if (!isset($currentConfig['connected_lines']) || !is_array($currentConfig['connected_lines'])) {
        $currentConfig['connected_lines'] = [];
    }

    $found = false;
    foreach ($currentConfig['connected_lines'] as &$line) {
        if (($line['id'] ?? '') === $accountId) {
            $line['label'] = $label;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $currentConfig['connected_lines'][] = [
            'id' => $accountId,
            'label' => $label,
            'phone_number' => 'Awaiting Link',
            'status' => 'DISCONNECTED',
            'qr_code' => null
        ];
    }
    $currentConfig['last_sync'] = date("Y-m-d H:i:s");
    atomicWriteJson($configFile, $currentConfig);

    if ($pdo) {
        try {
            $check = $pdo->prepare("SELECT `id` FROM `whatsapp_accounts` WHERE `account_slot` = ? LIMIT 1");
            $check->execute([$accountId]);
            if (!$check->fetch()) {
                $ins = $pdo->prepare("
                    INSERT INTO `whatsapp_accounts` (`account_slot`, `phone_number`, `business_name`, `display_name`, `brand_name`, `status`, `qr_code`)
                    VALUES (?, ?, ?, ?, ?, 'DISCONNECTED', NULL)
                ");
                $ins->execute([
                    $accountId,
                    'Awaiting Link',
                    'GRM Garments Business Hub',
                    $label,
                    $label
                ]);
            }
        } catch (Exception $e) {}
    }

    // Publish add_slot event to MySQL realtime outbox
    if (function_exists('publishRealtimeEvent')) {
        publishRealtimeEvent($pdo, 'accounts_updated', [
            'action' => 'add_slot',
            'account_slot' => $accountId,
            'label' => $label,
            'status' => 'DISCONNECTED',
            'timestamp' => time()
        ]);
    }

    echo json_encode([
        "status" => "success",
        "message" => "Account slot $accountId created successfully",
        "account" => [
            "id" => $accountId,
            "label" => $label,
            "status" => "DISCONNECTED",
            "phone_number" => "Awaiting Link"
        ]
    ]);
    exit;
}

if ($action === 'delete_account_slot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true);
    $accountId = $postData['accountId'] ?? '';

    if (!empty($accountId) && $accountId !== 'account_1') {
        $currentConfig = file_exists($configFile) ? json_decode(file_get_contents($configFile), true) : [];
        if (isset($currentConfig['connected_lines']) && is_array($currentConfig['connected_lines'])) {
            $currentConfig['connected_lines'] = array_values(array_filter($currentConfig['connected_lines'], function($line) use ($accountId) {
                return ($line['id'] ?? '') !== $accountId;
            }));
            atomicWriteJson($configFile, $currentConfig);
        }

        if ($pdo) {
            try {
                $stmt = $pdo->prepare("DELETE FROM `whatsapp_accounts` WHERE `account_slot` = ?");
                $stmt->execute([$accountId]);
            } catch (Exception $e) {}
        }

        // Publish delete_slot event to MySQL realtime outbox
        if (function_exists('publishRealtimeEvent')) {
            publishRealtimeEvent($pdo, 'accounts_updated', [
                'action' => 'delete_slot',
                'account_slot' => $accountId,
                'timestamp' => time()
            ]);
        }

        echo json_encode(["status" => "success", "message" => "Account slot $accountId deleted successfully"]);
        exit;
    }
    echo json_encode(["status" => "error", "message" => "Invalid account slot"]);
    exit;
}

if ($action === 'save_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (empty($data['id'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Customer ID is required"]);
        exit;
    }

    // Strict 10-digit validation for WhatsApp Phone (Required)
    $rawPhone = preg_replace('/[^0-9]/', '', $data['phone'] ?? ($data['whatsapp'] ?? ''));
    if (strlen($rawPhone) === 12 && str_starts_with($rawPhone, '91')) {
        $rawPhone = substr($rawPhone, 2);
    } elseif (strlen($rawPhone) === 11 && str_starts_with($rawPhone, '0')) {
        $rawPhone = substr($rawPhone, 1);
    }
    if (strlen($rawPhone) !== 10) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "WhatsApp Phone must be exactly 10 digits (0-9 only)"]);
        exit;
    }

    // Strict 10-digit validation for Alternative Phone (Optional, but if supplied must be 10 digits)
    $rawAltPhone = preg_replace('/[^0-9]/', '', $data['alt_phone'] ?? ($data['altPhone'] ?? ''));
    if (!empty($rawAltPhone)) {
        if (strlen($rawAltPhone) === 12 && str_starts_with($rawAltPhone, '91')) {
            $rawAltPhone = substr($rawAltPhone, 2);
        } elseif (strlen($rawAltPhone) === 11 && str_starts_with($rawAltPhone, '0')) {
            $rawAltPhone = substr($rawAltPhone, 1);
        }
        if (strlen($rawAltPhone) !== 10) {
            http_response_code(400);
            echo json_encode(["status" => "error", "message" => "Alternative phone must be exactly 10 digits (0-9 only)"]);
            exit;
        }
    }

    $phoneToSave = '+91 ' . substr($rawPhone, 0, 5) . ' ' . substr($rawPhone, 5);
    $altPhoneToSave = !empty($rawAltPhone) ? ('+91 ' . substr($rawAltPhone, 0, 5) . ' ' . substr($rawAltPhone, 5)) : '';

    if ($pdo) {
        try {
            // Check whether `customers.updated_at` actually exists (cached per request/worker so saves never 500 on older schemas)
            static $hasCUpdatedAt = null;
            if ($hasCUpdatedAt === null) {
                try {
                    $hasCUpdatedAt = (bool)$pdo->query("SHOW COLUMNS FROM `customers` LIKE 'updated_at'")->fetch();
                    if (!$hasCUpdatedAt && shouldRunRuntimeDDL()) {
                        $pdo->exec("ALTER TABLE `customers` ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
                        $hasCUpdatedAt = true;
                    }
                } catch (Exception $eCol) {
                    $hasCUpdatedAt = false;
                }
            }
            $updatedAtSet = $hasCUpdatedAt ? ", `updated_at` = NOW()" : "";

            $stmt = $pdo->prepare("
                UPDATE `customers` 
                SET `name` = ?, `phone` = ?, `whatsapp` = ?, `alt_phone` = ?, `email` = ?, `gender` = ?, `age` = ?, `address` = ?, `alt_address` = ?, `notes` = COALESCE(?, `notes`){$updatedAtSet}
                WHERE `id` = ?
            ");
            $stmt->execute([
                $data['name'] ?? '',
                $phoneToSave,
                $phoneToSave,
                $altPhoneToSave,
                $data['email'] ?? null,
                $data['gender'] ?? null,
                $data['age'] ?? null,
                $data['address'] ?? '',
                $data['alt_address'] ?? ($data['altAddress'] ?? ''),
                $data['notes'] ?? null,
                $data['id']
            ]);

            // Fallback 1: If 0 rows matched by ID, match by clean 10-digit phone
            if ($stmt->rowCount() === 0 && strlen($rawPhone) === 10) {
                $stmtPhone = $pdo->prepare("
                    UPDATE `customers` 
                    SET `name` = ?, `phone` = ?, `whatsapp` = ?, `alt_phone` = ?, `email` = ?, `gender` = ?, `age` = ?, `address` = ?, `alt_address` = ?, `notes` = COALESCE(?, `notes`){$updatedAtSet}
                    WHERE RIGHT(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), 10) = ?
                ");
                $stmtPhone->execute([
                    $data['name'] ?? '',
                    $phoneToSave,
                    $phoneToSave,
                    $altPhoneToSave,
                    $data['email'] ?? null,
                    $data['gender'] ?? null,
                    $data['age'] ?? null,
                    $data['address'] ?? '',
                    $data['alt_address'] ?? ($data['altAddress'] ?? ''),
                    $data['notes'] ?? null,
                    $rawPhone
                ]);

                // Fallback 2: If customer doesn't exist in customers table at all, insert them!
                if ($stmtPhone->rowCount() === 0) {
                    $cNameVal = !empty($data['name']) ? $data['name'] : 'Customer';
                    $avatarVal = strtoupper(substr($cNameVal, 0, 2));
                    $insUpdatedCol = $hasCUpdatedAt ? ", `updated_at`" : "";
                    $insUpdatedVal = $hasCUpdatedAt ? ", NOW()" : "";
                    $insCustStmt = $pdo->prepare("
                        INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `alt_phone`, `email`, `gender`, `age`, `address`, `alt_address`, `notes`, `created_at`{$insUpdatedCol}, `avatar`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(){$insUpdatedVal}, ?)
                        ON DUPLICATE KEY UPDATE 
                            `name` = VALUES(`name`),
                            `phone` = VALUES(`phone`),
                            `whatsapp` = VALUES(`whatsapp`),
                            `alt_phone` = VALUES(`alt_phone`),
                            `email` = VALUES(`email`),
                            `gender` = VALUES(`gender`),
                            `age` = VALUES(`age`),
                            `address` = VALUES(`address`),
                            `alt_address` = VALUES(`alt_address`),
                            `notes` = VALUES(`notes`){$updatedAtSet}
                    ");
                    $insCustStmt->execute([
                        $data['id'],
                        'CUST-' . $rawPhone,
                        $cNameVal,
                        $phoneToSave,
                        $phoneToSave,
                        $altPhoneToSave,
                        $data['email'] ?? null,
                        $data['gender'] ?? null,
                        $data['age'] ?? null,
                        $data['address'] ?? '',
                        $data['alt_address'] ?? ($data['altAddress'] ?? ''),
                        $data['notes'] ?? null,
                        $avatarVal
                    ]);
                }
            }

            // Sync profile fields across any duplicate customer rows sharing the same 10-digit phone
            if (strlen($rawPhone) === 10) {
                $stmtSyncPhone = $pdo->prepare("
                    UPDATE `customers` 
                    SET `name` = ?, `alt_phone` = ?, `email` = ?, `gender` = ?, `age` = ?, `address` = ?, `alt_address` = ?, `notes` = COALESCE(?, `notes`){$updatedAtSet}
                    WHERE `id` != ? AND RIGHT(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), 10) = ?
                ");
                $stmtSyncPhone->execute([
                    $data['name'] ?? '',
                    $altPhoneToSave,
                    $data['email'] ?? null,
                    $data['gender'] ?? null,
                    $data['age'] ?? null,
                    $data['address'] ?? '',
                    $data['alt_address'] ?? ($data['altAddress'] ?? ''),
                    $data['notes'] ?? null,
                    $data['id'],
                    $rawPhone
                ]);
            }

            // Phase 3: Synchronize customer name and phone into queries table
            if (!empty($data['name'])) {
                $pdo->prepare("
                    UPDATE `queries` 
                    SET `customer_name` = ?, `customer_phone` = ?
                    WHERE `customer_id` = ? OR RIGHT(REPLACE(REPLACE(REPLACE(`customer_phone`, ' ', ''), '+', ''), '-', ''), 10) = ?
                ")->execute([
                    $data['name'],
                    $phoneToSave,
                    $data['id'],
                    $rawPhone
                ]);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => "Failed to save customer details: " . $e->getMessage()]);
            exit;
        }
    }

    // Publish customer profile update to MySQL realtime outbox
    try {
        if (function_exists('publishRealtimeEvent')) {
            publishRealtimeEvent($pdo, 'customer_updated', [
                'id' => $data['id'],
                'name' => $data['name'] ?? '',
                'phone' => $phoneToSave,
                'whatsapp' => $phoneToSave,
                'alt_phone' => $altPhoneToSave,
                'altPhone' => $altPhoneToSave,
                'email' => $data['email'] ?? null,
                'gender' => $data['gender'] ?? null,
                'age' => $data['age'] ?? null,
                'address' => $data['address'] ?? '',
                'alt_address' => $data['alt_address'] ?? ($data['altAddress'] ?? ''),
                'altAddress' => $data['alt_address'] ?? ($data['altAddress'] ?? ''),
                'notes' => $data['notes'] ?? null,
                'updated_at' => date('Y-m-d H:i:s'),
                'timestamp_epoch' => time()
            ]);
        }
    } catch (Exception $e) {}

    echo json_encode(["status" => "success", "message" => "Customer details saved successfully"]);
    exit;
}

// =========================================================================
// CUSTOMER REQUIREMENTS MODULE (Customer 360 Submodule)
// =========================================================================
if ($action === 'get_customer_requirements') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    try {
        $statusFilter = trim($_GET['status'] ?? '');
        $search = trim($_GET['search'] ?? '');
        
        $sql = "SELECT * FROM `customer_requirements` WHERE 1=1";
        $params = [];
        
        if (!empty($statusFilter) && $statusFilter !== 'ALL') {
            $sql .= " AND `status` = ?";
            $params[] = $statusFilter;
        }
        if (!empty($search)) {
            $sql .= " AND (`customer_name` LIKE ? OR `phone` LIKE ? OR `email` LIKE ? OR `dress` LIKE ? OR `dress_requirement` LIKE ?)";
            $searchTerm = "%$search%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }
        $sql .= " ORDER BY `created_at` DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $requirements = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode([
            "status" => "success",
            "data" => $requirements,
            "total" => count($requirements)
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'add_customer_requirement' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $customerName = trim($data['customer_name'] ?? ($data['name'] ?? ''));
    $phone = trim($data['phone'] ?? ($data['phone_no'] ?? ''));
    $email = trim($data['email'] ?? '');
    $dress = trim($data['dress'] ?? '');
    $dressRequirement = trim($data['dress_requirement'] ?? ($data['requirement'] ?? ''));
    $status = trim($data['status'] ?? 'PENDING');
    $createdBy = trim($data['created_by'] ?? 'Super Admin');

    if (empty($customerName) || empty($phone) || empty($dress) || empty($dressRequirement)) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Customer Name, Phone No, Dress, and Dress Requirement are required."
        ]);
        exit;
    }

    $validStatuses = ['PENDING', 'SOURCING', 'QUOTED', 'FULFILLED', 'CANCELLED'];
    if (!in_array($status, $validStatuses)) {
        $status = 'PENDING';
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO `customer_requirements` 
                (`customer_name`, `phone`, `email`, `dress`, `dress_requirement`, `status`, `created_by`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $customerName,
            $phone,
            $email ?: null,
            $dress,
            $dressRequirement,
            $status,
            $createdBy
        ]);
        $newId = (int)$pdo->lastInsertId();

        $fetchStmt = $pdo->prepare("SELECT * FROM `customer_requirements` WHERE `id` = ?");
        $fetchStmt->execute([$newId]);
        $createdRecord = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        echo json_encode([
            "status" => "success",
            "message" => "Customer requirement saved successfully",
            "id" => $newId,
            "data" => $createdRecord
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'update_customer_requirement' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $id = (int)($data['id'] ?? 0);
    $customerName = trim($data['customer_name'] ?? ($data['name'] ?? ''));
    $phone = trim($data['phone'] ?? ($data['phone_no'] ?? ''));
    $email = trim($data['email'] ?? '');
    $dress = trim($data['dress'] ?? '');
    $dressRequirement = trim($data['dress_requirement'] ?? ($data['requirement'] ?? ''));

    if ($id <= 0 || empty($customerName) || empty($phone) || empty($dress) || empty($dressRequirement)) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Valid ID, Customer Name, Phone No, Dress, and Dress Requirement are required."
        ]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE `customer_requirements` 
            SET `customer_name` = ?, `phone` = ?, `email` = ?, `dress` = ?, `dress_requirement` = ?, `updated_at` = NOW()
            WHERE `id` = ?
        ");
        $stmt->execute([
            $customerName,
            $phone,
            $email ?: null,
            $dress,
            $dressRequirement,
            $id
        ]);

        $fetchStmt = $pdo->prepare("SELECT * FROM `customer_requirements` WHERE `id` = ?");
        $fetchStmt->execute([$id]);
        $updatedRecord = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        echo json_encode([
            "status" => "success",
            "message" => "Customer requirement updated successfully",
            "id" => $id,
            "data" => $updatedRecord
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'update_customer_requirement_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $id = (int)($data['id'] ?? 0);
    $status = trim($data['status'] ?? '');
    $validStatuses = ['PENDING', 'SOURCING', 'QUOTED', 'FULFILLED', 'CANCELLED'];

    if ($id <= 0 || !in_array($status, $validStatuses)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Valid ID and status are required"]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("UPDATE `customer_requirements` SET `status` = ?, `updated_at` = NOW() WHERE `id` = ?");
        $stmt->execute([$status, $id]);

        echo json_encode([
            "status" => "success",
            "message" => "Customer requirement status updated to $status",
            "id" => $id,
            "new_status" => $status
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'delete_customer_requirement' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    $rawInput = file_get_contents('php://input');
    $data = json_decode($rawInput, true) ?: $_POST;

    $id = (int)($data['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Valid ID is required"]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM `customer_requirements` WHERE `id` = ?");
        $stmt->execute([$id]);

        echo json_encode([
            "status" => "success",
            "message" => "Customer requirement deleted successfully",
            "id" => $id
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// BULK PRICE REQUEST ACTIONS (Staff Request, Admin Approve / Reject with Notes)
// =========================================================================
if ($action === 'get_bulk_price_requests') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }

    $statusFilter = $_GET['status'] ?? null;
    $customerPhone = $_GET['customer_phone'] ?? null;
    $staffId = $_GET['staff_id'] ?? null;
    $codeFilter = trim($_GET['code'] ?? ($_GET['request_code'] ?? ''));
    $limit = (int)($_GET['limit'] ?? 100);

    try {
        $pdo->query("SELECT 1 FROM `bulk_price_requests` LIMIT 1");
    } catch (Exception $e) {
        echo json_encode(["status" => "success", "requests" => []]);
        exit;
    }

    $sql = "SELECT * FROM `bulk_price_requests` WHERE 1=1";
    $params = [];

    if (!empty($codeFilter)) {
        $sql .= " AND `request_code` = ?";
        $params[] = $codeFilter;
    }
    if (!empty($statusFilter) && $statusFilter !== 'ALL') {
        $sql .= " AND `status` = ?";
        $params[] = $statusFilter;
    }
    if (!empty($customerPhone)) {
        $cleanPhoneDigits = preg_replace('/\D/', '', $customerPhone);
        $clean10 = substr($cleanPhoneDigits, -10);
        if (strlen($clean10) === 10) {
            $sql .= " AND (RIGHT(REGEXP_REPLACE(`customer_phone`, '[^0-9]', ''), 10) = ? OR `customer_phone` = ?)";
            $params[] = $clean10;
            $params[] = $customerPhone;
        } else {
            $sql .= " AND `customer_phone` = ?";
            $params[] = $customerPhone;
        }
    }
    if (!empty($staffId)) {
        $sql .= " AND `staff_id` = ?";
        $params[] = $staffId;
    }

    $sql .= " ORDER BY `created_at` DESC LIMIT " . $limit;

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            "status" => "success",
            "count" => count($requests),
            "requests" => $requests
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'create_bulk_price_request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }

    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true) ?: $_POST;

    $customerName = trim($data['customer_name'] ?? '');
    $customerPhone = trim($data['customer_phone'] ?? '');
    $productName = trim($data['product_name'] ?? '');
    $size = trim($data['size'] ?? '');
    $quantity = (int)($data['quantity'] ?? 1);
    $sellingPrice = (float)($data['selling_price'] ?? 0);
    $requestedPrice = (float)($data['requested_price'] ?? 0);
    $staffId = trim($data['staff_id'] ?? 'admin');
    $staffName = trim($data['staff_name'] ?? 'Super Admin');
    $staffPhone = trim($data['staff_phone'] ?? '');
    if (empty($staffPhone) && !empty($staffId)) {
        try {
            $uStmt = $pdo->prepare("SELECT phone FROM users WHERE id = ? OR username = ? OR name = ? LIMIT 1");
            $uStmt->execute([$staffId, $staffId, $staffName]);
            $staffPhone = (string)$uStmt->fetchColumn();
        } catch (Exception $e) {}
    }
    $adminPhone = trim($data['admin_phone'] ?? '');
    if (empty($adminPhone)) {
        try {
            $adminUserStmt = $pdo->prepare("SELECT `phone` FROM `users` WHERE `role` IN ('Super Admin', 'admin') AND `phone` IS NOT NULL AND `phone` != '' ORDER BY id ASC LIMIT 1");
            $adminUserStmt->execute();
            $adminRow = $adminUserStmt->fetch(PDO::FETCH_ASSOC);
            if (!empty($adminRow['phone'])) {
                $adminPhone = $adminRow['phone'];
            }
        } catch (Exception $e) {}
    }
    if (empty($adminPhone)) {
        $adminPhone = '';
    }

    // Strict RBAC check: Staff in view-only mode cannot create bulk price requests
    if (isset($data['is_view_only']) && $data['is_view_only']) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Permission Denied: Staff in view-only mode cannot submit bulk price requests."]);
        exit;
    }

    if (empty($customerName) || empty($productName) || $requestedPrice <= 0 || $quantity <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Customer name, product name, quantity and requested price are required."]);
        exit;
    }

    $count = (int)$pdo->query("SELECT COUNT(*) FROM `bulk_price_requests`")->fetchColumn();
    $requestCode = 'BPR-' . str_pad($count + 1, 4, '0', STR_PAD_LEFT);
    $totalRequestedAmount = $quantity * $requestedPrice;

    try {
        $linkToken = bin2hex(random_bytes(16));
        try {
            $bCols = $pdo->query("SHOW COLUMNS FROM `bulk_price_requests`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('link_token', $bCols, true)) {
                $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `link_token` VARCHAR(64) NULL");
            }
            if (!in_array('send_count', $bCols, true)) {
                $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `send_count` INT NOT NULL DEFAULT 1");
            }
            if (!in_array('link_click_count', $bCols, true)) {
                $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `link_click_count` INT NOT NULL DEFAULT 0");
            }
            if (!in_array('max_sends', $bCols, true)) {
                $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `max_sends` INT NOT NULL DEFAULT 3");
            }
        } catch (Exception $colEx) {}
        try {
            $stmt = $pdo->prepare("
                INSERT INTO `bulk_price_requests`
                (`request_code`, `customer_name`, `customer_phone`, `product_name`, `size`, `quantity`, `selling_price`, `requested_price`, `total_requested_amount`, `staff_id`, `staff_name`, `staff_phone`, `admin_phone`, `link_token`, `send_count`, `link_click_count`, `max_sends`, `status`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, 3, 'PENDING', NOW())
            ");
            $stmt->execute([
                $requestCode, $customerName, $customerPhone, $productName, $size, $quantity, $sellingPrice, $requestedPrice, $totalRequestedAmount, $staffId, $staffName, $staffPhone, $adminPhone, $linkToken
            ]);
        } catch (Exception $eIns) {
            // Auto-heal missing staff_phone column if database was not migrated
            if (strpos($eIns->getMessage(), 'staff_phone') !== false || strpos($eIns->getMessage(), '1054') !== false) {
                try {
                    $pdo->exec("ALTER TABLE `bulk_price_requests` ADD COLUMN `staff_phone` VARCHAR(50) NULL AFTER `staff_name`");
                    $stmtRetry = $pdo->prepare("
                        INSERT INTO `bulk_price_requests`
                        (`request_code`, `customer_name`, `customer_phone`, `product_name`, `size`, `quantity`, `selling_price`, `requested_price`, `total_requested_amount`, `staff_id`, `staff_name`, `staff_phone`, `admin_phone`, `link_token`, `send_count`, `link_click_count`, `max_sends`, `status`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, 3, 'PENDING', NOW())
                    ");
                    $stmtRetry->execute([
                        $requestCode, $customerName, $customerPhone, $productName, $size, $quantity, $sellingPrice, $requestedPrice, $totalRequestedAmount, $staffId, $staffName, $staffPhone, $adminPhone, $linkToken
                    ]);
                } catch (Exception $eRetry) {
                    $stmtFallback = $pdo->prepare("
                        INSERT INTO `bulk_price_requests`
                        (`request_code`, `customer_name`, `customer_phone`, `product_name`, `size`, `quantity`, `selling_price`, `requested_price`, `total_requested_amount`, `staff_id`, `staff_name`, `admin_phone`, `link_token`, `send_count`, `link_click_count`, `max_sends`, `status`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0, 3, 'PENDING', NOW())
                    ");
                    $stmtFallback->execute([
                        $requestCode, $customerName, $customerPhone, $productName, $size, $quantity, $sellingPrice, $requestedPrice, $totalRequestedAmount, $staffId, $staffName, $adminPhone, $linkToken
                    ]);
                }
            } else {
                throw $eIns;
            }
        }
        $newId = (int)$pdo->lastInsertId();

        $fetchStmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `id` = ?");
        $fetchStmt->execute([$newId]);
        $createdRecord = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `details`) VALUES ('BULK_PRICE_REQUEST', 'PRICING', ?, ?)")
                ->execute([$staffName, "Created bulk price request $requestCode for $customerName ($productName x $quantity at Rs.$requestedPrice)"]);
        } catch (Exception $e) {}

        try {
            $pdo->prepare("INSERT INTO `app_notifications` (`user_id`, `role`, `title`, `message`, `type`, `reference_id`, `is_read`, `created_at`) VALUES ('admin', 'ADMIN', ?, ?, 'BULK_PENDING', ?, 0, NOW())")
                ->execute([
                    "New Bulk Price Request: $requestCode",
                    "Staff $staffName requested Rs.$requestedPrice/pc for $productName x $quantity pcs ($customerName).",
                    $requestCode
                ]);
        } catch (Exception $e) {}

        $waNotifyStatus = 'NOT_SENT';
        $bridgeResponse = null;
        if (!empty($adminPhone)) {
            $cleanAdminPhone = preg_replace('/[^0-9]/', '', $adminPhone);
            if (strlen($cleanAdminPhone) === 10) {
                $cleanAdminPhone = '91' . $cleanAdminPhone;
            }
            // Determine public base URL for mobile WhatsApp links
            $publicBaseUrl = defined('PHP_API_BASE') ? rtrim(PHP_API_BASE, '/') : (defined('APP_URL') ? rtrim(APP_URL, '/') : 'http://localhost:8000');
            if (!empty($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'localhost') === false && strpos($_SERVER['HTTP_HOST'], '127.0.0.1') === false) {
                $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $publicBaseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
            }

            // Connected WhatsApp line phone number for in-chat Action links
            $crmPhone = '';
            if (file_exists(__DIR__ . '/whatsapp_account_config.json')) {
                $cfgData = json_decode(file_get_contents(__DIR__ . '/whatsapp_account_config.json'), true);
                if (!empty($cfgData['phone_number']) && $cfgData['phone_number'] !== 'Awaiting Link') {
                    $cleanCfgNum = preg_replace('/[^0-9]/', '', $cfgData['phone_number']);
                    if (strlen($cleanCfgNum) >= 10) $crmPhone = (strlen($cleanCfgNum) === 10) ? ('91' . $cleanCfgNum) : $cleanCfgNum;
                }
                if (empty($crmPhone) && !empty($cfgData['connected_lines']) && is_array($cfgData['connected_lines'])) {
                    foreach ($cfgData['connected_lines'] as $line) {
                        if (!empty($line['phone_number']) && $line['phone_number'] !== 'Awaiting Link') {
                            $cleanLineNum = preg_replace('/[^0-9]/', '', $line['phone_number']);
                            if (strlen($cleanLineNum) >= 10) {
                                $crmPhone = (strlen($cleanLineNum) === 10) ? ('91' . $cleanLineNum) : $cleanLineNum;
                                break;
                            }
                        }
                    }
                }
            }

            if (empty($crmPhone) && $pdo) {
                try {
                    $waStmt = $pdo->query("SELECT `phone_number` FROM `whatsapp_accounts` WHERE `phone_number` IS NOT NULL AND `phone_number` != '' AND `phone_number` != 'Awaiting Link' ORDER BY (`status` = 'CONNECTED') DESC, `id` ASC LIMIT 1");
                    $dbNum = (string)$waStmt->fetchColumn();
                    $dbDigits = preg_replace('/[^0-9]/', '', $dbNum);
                    if (strlen($dbDigits) >= 10) {
                        $crmPhone = (strlen($dbDigits) === 10) ? ('91' . $dbDigits) : $dbDigits;
                    }
                } catch (Exception $e) {}
            }

            if (empty($crmPhone)) {
                $crmPhone = '918925972476';
            }

            // In-WhatsApp Zero-Navigation Action Links (Never leaves WhatsApp, stays in same screen)
            $waApproveUrl = "https://wa.me/{$crmPhone}?text=" . rawurlencode("APPROVE {$requestCode}");
            $waRejectUrl = "https://wa.me/{$crmPhone}?text=" . rawurlencode("REJECT {$requestCode} Price too low for this bulk order quantity.");

            $alertMsg = "🔔 *NEW BULK PRICE REQUEST*\n\n" .
                        "Request Code: *{$requestCode}*\n" .
                        "Status: *PENDING APPROVAL* by *{$staffName}*\n" .
                        "Customer: *{$customerName}* ({$customerPhone})\n" .
                        "Product: *{$productName}* ({$size}) × *{$quantity} pcs*\n" .
                        "Standard Price: ₹{$sellingPrice}/pc → Requested Price: *₹{$requestedPrice}/pc*\n" .
                        "Total Value: *₹{$totalRequestedAmount}*\n\n" .
                        "━━━━━━━━━━━━━━━━━━━━\n" .
                        "👉 *Quick Actions:*\n" .
                        "✅ Reply *1* or *APPROVE {$requestCode}* to APPROVE\n" .
                        "❌ Reply *2* or *REJECT {$requestCode} <reason>* to REJECT\n\n" .
                        "🔗 *One-Click Decision Links (Message 1 of 3):*\n" .
                        "✅ *Approve Link:*\n" .
                        "{$waApproveUrl}\n\n" .
                        "❌ *Reject Link:*\n" .
                        "{$waRejectUrl}\n" .
                        "━━━━━━━━━━━━━━━━━━━━\n" .
                        "⚠️ *Notice:* Valid up to 3 message sends. After the 3rd send, links will automatically expire.";
            try {
                $bRes = curlBridgePost('/api/send', [
                    'phone' => $cleanAdminPhone,
                    'text' => $alertMsg
                ], 7);
                if ($bRes['http_code'] >= 200 && $bRes['http_code'] < 300) {
                    $waNotifyStatus = 'SENT';
                    $bridgeResponse = json_decode($bRes['response'], true);
                } else {
                    $waNotifyStatus = 'FAILED';
                    $bridgeResponse = $bRes;
                }
            } catch (Exception $e) {
                error_log("Bridge notification error: " . $e->getMessage());
                $waNotifyStatus = 'ERROR';
                $bridgeResponse = ['error' => $e->getMessage()];
            }
        }

        $directAdminWaUrl = '';

        echo json_encode([
            "status" => "success",
            "message" => "Bulk price request submitted successfully and sent to Admin for approval",
            "request" => $createdRecord,
            "alert_message" => $alertMsg,
            "admin_phone" => $cleanAdminPhone ?? '',
            "direct_whatsapp_url" => null,
            "approve_url" => $waApproveUrl ?? '',
            "reject_url" => $waRejectUrl ?? '',
            "wa_notify" => $waNotifyStatus,
            "whatsapp_notification" => $waNotifyStatus,
            "bridge_response" => $bridgeResponse
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'approve_bulk_price_request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }

    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true) ?: $_POST;
    $id = (int)($data['id'] ?? 0);
    $requestCode = trim($data['request_code'] ?? ($data['request_id_or_code'] ?? ''));
    if ($id <= 0 && !empty($requestCode)) {
        $cStmt = $pdo->prepare("SELECT `id` FROM `bulk_price_requests` WHERE `request_code` = ? LIMIT 1");
        $cStmt->execute([$requestCode]);
        $id = (int)$cStmt->fetchColumn();
    }
    if ($id <= 0) {
        $latest = $pdo->query("SELECT `id` FROM `bulk_price_requests` WHERE `status` = 'PENDING' ORDER BY `id` DESC LIMIT 1")->fetchColumn();
        $id = (int)$latest;
    }
    $approvedBy = trim($data['approved_by'] ?? 'Super Admin');
    $adminNotes = trim($data['admin_notes'] ?? '');

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "No pending bulk price request found to approve."]);
        exit;
    }

    // Fetch current request and enforce 3-time validity limit
    $cCheck = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `id` = ? LIMIT 1");
    $cCheck->execute([$id]);
    $currReq = $cCheck->fetch(PDO::FETCH_ASSOC);

    if (!$currReq) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "Bulk price request not found."]);
        exit;
    }

    // Security check: Customer cannot approve their own discount request!
    $senderPhone = trim($data['sender_phone'] ?? '');
    if (!empty($senderPhone) && !empty($currReq['customer_phone'])) {
        $cleanSender = substr(preg_replace('/\D/', '', $senderPhone), -10);
        $cleanCustomer = substr(preg_replace('/\D/', '', $currReq['customer_phone']), -10);
        if ($cleanSender === $cleanCustomer && strlen($cleanSender) === 10) {
            http_response_code(403);
            echo json_encode(["status" => "error", "message" => "Security violation: Customer cannot approve their own discount request."]);
            exit;
        }
    }
    $fromChannel = trim($data['source'] ?? ($data['channel'] ?? 'web'));
    $skipWhatsApp = ($fromChannel === 'whatsapp_cmd');

    if ($currReq['status'] === 'APPROVED') {
        $waDispatch = dispatchBulkDecisionWhatsAppNotifications($pdo, $currReq, 'APPROVED', '', $approvedBy, false, $skipWhatsApp);
        echo json_encode([
            "status" => "success",
            "message" => "Request {$currReq['request_code']} is already approved.",
            "request" => $currReq,
            "wa_dispatch" => $waDispatch
        ]);
        exit;
    }
    $sendCount = (int)($currReq['send_count'] ?? 1);
    if ($sendCount > 3) {
        $pdo->prepare("UPDATE `bulk_price_requests` SET `status` = 'EXPIRED' WHERE `id` = ? AND `status` = 'PENDING'")->execute([$id]);
        echo json_encode([
            "status" => "error",
            "expired" => true,
            "message" => "This bulk price request ({$currReq['request_code']}) has expired. Valid up to 3 message sends only.",
            "request" => $currReq
        ]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE `bulk_price_requests` 
            SET `status` = 'APPROVED', 
                `approved_by` = ?, 
                `admin_notes` = ?, 
                `approved_at` = NOW(),
                `updated_at` = NOW() 
            WHERE `id` = ?
        ");
        $stmt->execute([$approvedBy, $adminNotes, $id]);

        $fetchStmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `id` = ?");
        $fetchStmt->execute([$id]);
        $record = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `details`) VALUES ('BULK_PRICE_APPROVED', 'PRICING', ?, ?)")
                ->execute([$approvedBy, "Approved bulk request {$record['request_code']} for {$record['customer_name']}"]);
        } catch (Exception $e) {}

        // Dispatch WhatsApp notification to Admin & Staff and broadcast to Web UI
        // If from WhatsApp command, skip extra /api/send call since Baileys sends confirmation directly
        $waDispatch = dispatchBulkDecisionWhatsAppNotifications($pdo, $record, 'APPROVED', '', $approvedBy, false, $skipWhatsApp);

        echo json_encode([
            "status" => "success",
            "message" => "Bulk price request approved successfully! Staff can now take order at the approved price.",
            "request" => $record,
            "wa_dispatch" => $waDispatch
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'reject_bulk_price_request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }

    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true) ?: $_POST;
    $id = (int)($data['id'] ?? 0);
    $requestCode = trim($data['request_code'] ?? ($data['request_id_or_code'] ?? ''));
    if ($id <= 0 && !empty($requestCode)) {
        $cStmt = $pdo->prepare("SELECT `id` FROM `bulk_price_requests` WHERE `request_code` = ? LIMIT 1");
        $cStmt->execute([$requestCode]);
        $id = (int)$cStmt->fetchColumn();
    }
    if ($id <= 0) {
        $latest = $pdo->query("SELECT `id` FROM `bulk_price_requests` WHERE `status` = 'PENDING' ORDER BY `id` DESC LIMIT 1")->fetchColumn();
        $id = (int)$latest;
    }
    $rejectionReason = trim($data['rejection_reason'] ?? '');
    $rejectedBy = trim($data['rejected_by'] ?? 'Super Admin');

    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "No pending bulk price request found to reject."]);
        exit;
    }

    // Fetch current request and enforce 3-time validity limit
    $cCheck = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `id` = ? LIMIT 1");
    $cCheck->execute([$id]);
    $currReq = $cCheck->fetch(PDO::FETCH_ASSOC);

    if (!$currReq) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "Bulk price request not found."]);
        exit;
    }

    // Security check: Customer cannot approve their own discount request!
    $senderPhone = trim($data['sender_phone'] ?? '');
    if (!empty($senderPhone) && !empty($currReq['customer_phone'])) {
        $cleanSender = substr(preg_replace('/\D/', '', $senderPhone), -10);
        $cleanCustomer = substr(preg_replace('/\D/', '', $currReq['customer_phone']), -10);
        if ($cleanSender === $cleanCustomer && strlen($cleanSender) === 10) {
            http_response_code(403);
            echo json_encode(["status" => "error", "message" => "Security violation: Customer cannot approve their own discount request."]);
            exit;
        }
    }
    $fromChannel = trim($data['source'] ?? ($data['channel'] ?? 'web'));
    $skipWhatsApp = ($fromChannel === 'whatsapp_cmd');

    if ($currReq['status'] === 'REJECTED') {
        $waDispatch = dispatchBulkDecisionWhatsAppNotifications($pdo, $currReq, 'REJECTED', $rejectionReason, $rejectedBy, false, $skipWhatsApp);
        echo json_encode([
            "status" => "success",
            "message" => "Request {$currReq['request_code']} is already rejected.",
            "request" => $currReq,
            "wa_dispatch" => $waDispatch
        ]);
        exit;
    }
    $sendCount = (int)($currReq['send_count'] ?? 1);
    if ($sendCount > 3) {
        $pdo->prepare("UPDATE `bulk_price_requests` SET `status` = 'EXPIRED' WHERE `id` = ? AND `status` = 'PENDING'")->execute([$id]);
        echo json_encode([
            "status" => "error",
            "expired" => true,
            "message" => "This bulk price request ({$currReq['request_code']}) has expired. Valid up to 3 message sends only.",
            "request" => $currReq
        ]);
        exit;
    }

    if (empty($rejectionReason)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Rejection reason / notes are required."]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE `bulk_price_requests` 
            SET `status` = 'REJECTED', 
                `rejection_reason` = ?, 
                `admin_notes` = ?, 
                `approved_by` = ?, 
                `updated_at` = NOW() 
            WHERE `id` = ?
        ");
        $stmt->execute([$rejectionReason, $rejectionReason, $rejectedBy, $id]);

        $fetchStmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `id` = ?");
        $fetchStmt->execute([$id]);
        $record = $fetchStmt->fetch(PDO::FETCH_ASSOC);

        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `details`) VALUES ('BULK_PRICE_REJECTED', 'PRICING', ?, ?)")
                ->execute([$rejectedBy, "Rejected bulk request {$record['request_code']} with reason: $rejectionReason"]);
        } catch (Exception $e) {}

        // Dispatch WhatsApp notification to Admin & Staff and broadcast to Web UI
        // If from WhatsApp command, skip extra /api/send call since Baileys sends confirmation directly
        $waDispatch = dispatchBulkDecisionWhatsAppNotifications($pdo, $record, 'REJECTED', $rejectionReason, $rejectedBy, false, $skipWhatsApp);

        echo json_encode([
            "status" => "success",
            "message" => "Bulk price request rejected with specified reason.",
            "request" => $record,
            "wa_dispatch" => $waDispatch
        ]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// BULK PRICE REQUEST: RESEND NOTIFICATION (Enforce 3-Message Send Limit)
// =========================================================================
if ($action === 'resend_bulk_price_request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }

    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true) ?: $_POST;
    $id = (int)($data['id'] ?? 0);
    $requestCode = trim($data['request_code'] ?? '');

    $req = null;
    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `id` = ? LIMIT 1");
        $stmt->execute([$id]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
    } elseif (!empty($requestCode)) {
        $stmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `request_code` = ? LIMIT 1");
        $stmt->execute([$requestCode]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$req) {
        http_response_code(404);
        echo json_encode(["status" => "error", "message" => "Bulk price request not found."]);
        exit;
    }

    if ($req['status'] !== 'PENDING') {
        echo json_encode(["status" => "error", "message" => "Request {$req['request_code']} is already {$req['status']}."]);
        exit;
    }

    $currentSendCount = (int)($req['send_count'] ?? 1);
    if ($currentSendCount >= 3) {
        echo json_encode([
            "status" => "error",
            "message" => "Maximum limit of 3 messages reached for request {$req['request_code']}. Further sends are blocked and action links are disabled.",
            "send_count" => $currentSendCount,
            "max_reached" => true
        ]);
        exit;
    }

    $newSendCount = $currentSendCount + 1;
    $pdo->prepare("UPDATE `bulk_price_requests` SET `send_count` = ? WHERE `id` = ?")->execute([$newSendCount, $req['id']]);

    // Construct token and public URLs
    $linkToken = $req['link_token'];
    if (empty($linkToken)) {
        $linkToken = bin2hex(random_bytes(16));
        $pdo->prepare("UPDATE `bulk_price_requests` SET `link_token` = ? WHERE `id` = ?")->execute([$linkToken, $req['id']]);
    }

    $publicBaseUrl = defined('PHP_API_BASE') ? rtrim(PHP_API_BASE, '/') : (defined('APP_URL') ? rtrim(APP_URL, '/') : 'http://localhost:8000');
    if (!empty($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'localhost') === false && strpos($_SERVER['HTTP_HOST'], '127.0.0.1') === false) {
        $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $publicBaseUrl = $proto . '://' . $_SERVER['HTTP_HOST'];
    }

    $approveUrl = "{$publicBaseUrl}/api.php?action=bulk_link_action&token={$linkToken}&code={$req['request_code']}&decision=approve";
    $rejectUrl = "{$publicBaseUrl}/api.php?action=bulk_link_action&token={$linkToken}&code={$req['request_code']}&decision=reject";

    // Connected WhatsApp line phone number
    $crmPhone = '';
    if (file_exists(__DIR__ . '/whatsapp_account_config.json')) {
        $cfgData = json_decode(file_get_contents(__DIR__ . '/whatsapp_account_config.json'), true);
        if (!empty($cfgData['phone_number'])) {
            $cleanCfgNum = preg_replace('/[^0-9]/', '', $cfgData['phone_number']);
            if (strlen($cleanCfgNum) >= 10) $crmPhone = $cleanCfgNum;
        }
    }
    $waApproveUrl = "https://wa.me/{$crmPhone}?text=" . rawurlencode("APPROVE {$req['request_code']}");
    $waRejectUrl = "https://wa.me/{$crmPhone}?text=" . rawurlencode("REJECT {$req['request_code']} Price too low for this bulk order quantity.");

    $alertMsg = "🔔 *NEW BULK PRICE REQUEST (REMINDER)*\n\n" .
                "Request Code: *{$req['request_code']}*\n" .
                "Status: *PENDING APPROVAL* by *{$req['staff_name']}*\n" .
                "Customer: *{$req['customer_name']}* ({$req['customer_phone']})\n" .
                "Product: *{$req['product_name']}* ({$req['size']}) × *{$req['quantity']} pcs*\n" .
                "Standard Price: ₹{$req['selling_price']}/pc → Requested Price: *₹{$req['requested_price']}/pc*\n" .
                "Total Value: *₹{$req['total_requested_amount']}*\n\n" .
                "━━━━━━━━━━━━━━━━━━━━\n" .
                "👉 *Quick Actions:*\n" .
                "✅ Reply *1* or *APPROVE {$req['request_code']}* to APPROVE\n" .
                "❌ Reply *2* or *REJECT {$req['request_code']} <reason>* to REJECT\n\n" .
                "🔗 *One-Click Decision Links (Message {$newSendCount} of 3):*\n" .
                "✅ *Approve Link:*\n" .
                "{$waApproveUrl}\n\n" .
                "❌ *Reject Link:*\n" .
                "{$waRejectUrl}\n" .
                "━━━━━━━━━━━━━━━━━━━━\n" .
                ($newSendCount >= 3 ? "⚠️ *FINAL NOTICE (3 of 3):* After this message, one-click links will expire." : "⚠️ *Notice:* Valid up to 3 message sends.");

    // Send via bridge
    $waSent = false;
    if (!empty($req['admin_phone'])) {
        $cleanPhone = preg_replace('/[^0-9]/', '', $req['admin_phone']);
        if (strlen($cleanPhone) === 10) $cleanPhone = '91' . $cleanPhone;
        try {
            $bRes = curlBridgePost('/api/send', ['phone' => $cleanPhone, 'text' => $alertMsg], 7);
            if ($bRes['http_code'] >= 200 && $bRes['http_code'] < 300) {
                $waSent = true;
            }
        } catch (Exception $e) {}
    }

    $directAdminWaUrl = '';

    echo json_encode([
        "status" => "success",
        "message" => "Reminder sent to Admin WhatsApp (Message {$newSendCount} of 3)",
        "send_count" => $newSendCount,
        "alert_message" => $alertMsg,
        "admin_phone" => $cleanPhone ?? '',
        "direct_whatsapp_url" => null,
        "wa_sent" => $waSent
    ]);
    exit;
}

// =========================================================================
// IN-APP NOTIFICATIONS API (Live notifications for Admin & Staff decisions)
// =========================================================================
if ($action === 'get_notifications') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    $userId = $_GET['user_id'] ?? null;
    $limit = (int)($_GET['limit'] ?? 50);
    $unreadOnly = isset($_GET['unread']) && $_GET['unread'] === '1';

    $sql = "SELECT * FROM `app_notifications` WHERE 1=1";
    $params = [];
    if (!empty($userId)) {
        $sql .= " AND (`user_id` = ? OR `user_id` = 'all' OR `user_id` IS NULL)";
        $params[] = $userId;
    }
    if ($unreadOnly) {
        $sql .= " AND `is_read` = 0";
    }
    $sql .= " ORDER BY `id` DESC LIMIT " . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $unreadCountStmt = $pdo->query("SELECT COUNT(*) FROM `app_notifications` WHERE `is_read` = 0");
    $unreadCount = $unreadCountStmt ? (int)$unreadCountStmt->fetchColumn() : 0;

    echo json_encode([
        "status" => "success",
        "notifications" => $notifs,
        "unread_count" => $unreadCount
    ]);
    exit;
}

if ($action === 'mark_notification_read' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$pdo) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database connection unavailable"]);
        exit;
    }
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true) ?: $_POST;
    $id = (int)($data['id'] ?? 0);
    $markAll = !empty($data['all']);

    if ($markAll) {
        $pdo->exec("UPDATE `app_notifications` SET `is_read` = 1 WHERE `is_read` = 0");
    } elseif ($id > 0) {
        $pdo->prepare("UPDATE `app_notifications` SET `is_read` = 1 WHERE `id` = ?")->execute([$id]);
    }
    echo json_encode(["status" => "success"]);
    exit;
}

// =========================================================================
// BULK PRICE REQUEST: ONE-CLICK DECISION WEB PORTAL (Approve / Reject Links)
// Enforces: Max 3 sends / 3 clicks limit rule ("more than third link not working")
// =========================================================================
if ($action === 'bulk_link_action') {
    if (!headers_sent()) {
        header("Content-Type: text/html; charset=UTF-8");
    }

    if (!$pdo) {
        echo "<!DOCTYPE html><html><body style='font-family:sans-serif;padding:30px;text-align:center;'><h2>Database connection unavailable. Please try again.</h2></body></html>";
        exit;
    }

    $token = trim($_GET['token'] ?? ($_POST['token'] ?? ''));
    $code = trim($_GET['code'] ?? ($_POST['code'] ?? ''));
    $decision = strtolower(trim($_GET['decision'] ?? ($_POST['decision'] ?? '')));
    $confirm = trim($_GET['confirm'] ?? ($_POST['confirm'] ?? ''));
    $reason = trim($_POST['rejection_reason'] ?? ($_GET['rejection_reason'] ?? ''));

    $req = null;
    if (!empty($token)) {
        $stmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `link_token` = ? LIMIT 1");
        $stmt->execute([$token]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$req && !empty($code)) {
        $stmt = $pdo->prepare("SELECT * FROM `bulk_price_requests` WHERE `request_code` = ? LIMIT 1");
        $stmt->execute([$code]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Helper to render HTML shell
    $renderShell = function($title, $contentHtml) {
        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
  <title>{$title} — GRM CRM</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, sans-serif;
      background: #0f172a;
      color: #0f172a;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      padding: 16px;
    }
    .wrapper {
      width: 100%;
      max-width: 460px;
      background: #ffffff;
      border-radius: 24px;
      box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.45);
      overflow: hidden;
    }
    .header {
      background: linear-gradient(135deg, #064e3b 0%, #065f46 50%, #047857 100%);
      color: #ffffff;
      padding: 24px 20px;
      text-align: center;
      position: relative;
    }
    .brand-pill {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      background: rgba(255, 255, 255, 0.15);
      backdrop-filter: blur(8px);
      padding: 4px 12px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 700;
      letter-spacing: 0.5px;
      text-transform: uppercase;
      margin-bottom: 8px;
    }
    .header h1 {
      font-size: 20px;
      font-weight: 800;
      letter-spacing: -0.3px;
    }
    .content {
      padding: 24px 20px;
    }
    .card-box {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 16px;
      padding: 16px;
      margin-bottom: 20px;
    }
    .detail-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      padding: 8px 0;
      border-bottom: 1px dashed #e2e8f0;
      font-size: 13px;
    }
    .detail-row:last-child { border-bottom: none; }
    .detail-label { color: #64748b; font-weight: 600; }
    .detail-value { color: #0f172a; font-weight: 700; text-align: right; }
    .badge {
      display: inline-block;
      padding: 4px 10px;
      border-radius: 8px;
      font-size: 11px;
      font-weight: 800;
    }
    .badge-pending { background: #fef3c7; color: #92400e; }
    .badge-approved { background: #d1fae5; color: #065f46; }
    .badge-rejected { background: #ffe4e6; color: #9f1239; }
    .btn {
      display: block;
      width: 100%;
      padding: 14px 20px;
      border-radius: 14px;
      font-size: 14px;
      font-weight: 700;
      text-align: center;
      text-decoration: none;
      cursor: pointer;
      border: none;
      transition: all 0.2s;
    }
    .btn-approve { background: #059669; color: white; }
    .btn-approve:hover { background: #047857; }
    .btn-reject { background: #e11d48; color: white; }
    .btn-reject:hover { background: #be123c; }
    .btn-secondary { background: #e2e8f0; color: #334155; margin-top: 10px; }
    .status-icon {
      width: 68px;
      height: 68px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 34px;
      margin: 0 auto 16px;
    }
    .icon-success { background: #d1fae5; color: #059669; }
    .icon-danger { background: #ffe4e6; color: #e11d48; }
    .icon-warning { background: #fef3c7; color: #d97706; }
    .footer-note {
      text-align: center;
      font-size: 11px;
      color: #94a3b8;
      margin-top: 16px;
    }
    .chip {
      display: inline-block;
      padding: 7px 12px;
      border-radius: 20px;
      background: #f1f5f9;
      color: #475569;
      font-size: 12px;
      font-weight: 600;
      margin: 4px 2px;
      cursor: pointer;
      border: 1px solid #cbd5e1;
      transition: all 0.15s;
    }
    .chip.active, .chip:hover {
      background: #ffe4e6;
      color: #9f1239;
      border-color: #f43f5e;
    }
    textarea {
      width: 100%;
      border: 1px solid #cbd5e1;
      border-radius: 12px;
      padding: 12px;
      font-family: inherit;
      font-size: 13px;
      resize: vertical;
      margin: 12px 0;
    }
  </style>
</head>
<body>
  <div class="wrapper">
    <div class="header">
      <div class="brand-pill">GRM Business CRM</div>
      <h1>Bulk Price Decision</h1>
    </div>
    <div class="content">
      {$contentHtml}
    </div>
  </div>
</body>
</html>
HTML;
    };

    if (!$req) {
        $renderShell("Request Not Found", "
            <div class='status-icon icon-danger'>✕</div>
            <h2 style='text-align:center;font-size:18px;margin-bottom:8px;'>Request Not Found</h2>
            <p style='text-align:center;color:#64748b;font-size:13px;margin-bottom:20px;'>The requested bulk price approval could not be found. Please check your link or open the CRM directly.</p>
        ");
        exit;
    }

    // Increment click counter
    $pdo->prepare("UPDATE `bulk_price_requests` SET `link_click_count` = `link_click_count` + 1 WHERE `id` = ?")->execute([$req['id']]);

    // RULE: "so one reqest can message send three time more than third link not working there"
    $sendCount = (int)($req['send_count'] ?? 1);
    if ($sendCount > 3) {
        $renderShell("Link Expired", "
            <div class='status-icon icon-warning'>⚠️</div>
            <h2 style='text-align:center;font-size:18px;margin-bottom:8px;color:#92400e;'>Link Inactive & Expired</h2>
            <p style='text-align:center;color:#64748b;font-size:13px;margin-bottom:16px;'>
                This bulk price request notification has been sent <b>{$sendCount} times</b>, which exceeds the maximum allowed limit of 3 messages.
            </p>
            <div class='card-box' style='background:#fffbeb;border-color:#fde68a;'>
                <div class='detail-row'>
                    <span class='detail-label'>Request Code</span>
                    <span class='detail-value'>{$req['request_code']}</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Customer</span>
                    <span class='detail-value'>{$req['customer_name']}</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Status</span>
                    <span class='detail-value' style='color:#b45309;'>LINK DISABLED (Exceeded 3 Sends)</span>
                </div>
            </div>
            <p style='font-size:12px;color:#94a3b8;text-align:center;margin-bottom:16px;'>
                For data protection, one-click WhatsApp action links are automatically deactivated after the 3rd message. Please log in directly to your CRM workstation to review and process this order.
            </p>
        ");
        exit;
    }

    // Check if already approved
    if ($req['status'] === 'APPROVED') {
        $renderShell("Already Approved", "
            <div class='status-icon icon-success'>✓</div>
            <h2 style='text-align:center;font-size:18px;margin-bottom:6px;color:#065f46;'>Already Approved</h2>
            <p style='text-align:center;color:#64748b;font-size:12px;margin-bottom:16px;'>This bulk request is already active in CRM.</p>
            <div class='card-box'>
                <div class='detail-row'>
                    <span class='detail-label'>Request Code</span>
                    <span class='detail-value'><span class='badge badge-approved'>{$req['request_code']}</span></span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Customer</span>
                    <span class='detail-value'>{$req['customer_name']}</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Product</span>
                    <span class='detail-value'>{$req['product_name']} ({$req['size']})</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Approved Price</span>
                    <span class='detail-value' style='color:#059669;font-weight:800;'>₹{$req['requested_price']}/pc</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Total Amount</span>
                    <span class='detail-value'>₹{$req['total_requested_amount']} ({$req['quantity']} pcs)</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Approved By</span>
                    <span class='detail-value'>{$req['approved_by']}</span>
                </div>
            </div>
            <div class='footer-note'>Special price active &bull; Staff can process order</div>
        ");
        exit;
    }

    // Check if already rejected
    if ($req['status'] === 'REJECTED') {
        $safeRejReason = htmlspecialchars($req['rejection_reason'] ?: 'Price declined');
        $renderShell("Already Rejected", "
            <div class='status-icon icon-danger'>✕</div>
            <h2 style='text-align:center;font-size:18px;margin-bottom:6px;color:#9f1239;'>Request Declined</h2>
            <p style='text-align:center;color:#64748b;font-size:12px;margin-bottom:16px;'>This bulk request has already been rejected.</p>
            <div class='card-box'>
                <div class='detail-row'>
                    <span class='detail-label'>Request Code</span>
                    <span class='detail-value'><span class='badge badge-rejected'>{$req['request_code']}</span></span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Customer</span>
                    <span class='detail-value'>{$req['customer_name']}</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Reason</span>
                    <span class='detail-value' style='color:#e11d48;'>{$safeRejReason}</span>
                </div>
            </div>
            <div class='footer-note'>Decision recorded in CRM</div>
        ");
        exit;
    }

    // Process Action if PENDING
    if ($decision === 'approve') {
        $approvedBy = 'Super Admin (via WhatsApp Link)';
        $pdo->prepare("
            UPDATE `bulk_price_requests`
            SET `status` = 'APPROVED',
                `approved_by` = ?,
                `approved_at` = NOW(),
                `updated_at` = NOW()
            WHERE `id` = ?
        ")->execute([$approvedBy, $req['id']]);

        // Audit log
        try {
            $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `details`) VALUES ('BULK_PRICE_APPROVED', 'PRICING', ?, ?)")
                ->execute([$approvedBy, "Approved bulk request {$req['request_code']} for {$req['customer_name']} via WhatsApp One-Click Link"]);
        } catch (Exception $e) {}

        // Broadcast to bridge & dispatch WhatsApp confirmation to Admin AND Staff
        $updatedReq = array_merge($req, [
            'status' => 'APPROVED',
            'approved_by' => $approvedBy,
            'approved_at' => date('Y-m-d H:i:s')
        ]);
        dispatchBulkDecisionWhatsAppNotifications($pdo, $updatedReq, 'APPROVED', '', $approvedBy);

        $renderShell("Approved Successfully", "
            <div class='status-icon icon-success'>✓</div>
            <h2 style='text-align:center;font-size:20px;font-weight:800;color:#065f46;margin-bottom:4px;'>Approved Successfully!</h2>
            <p style='text-align:center;color:#64748b;font-size:12px;margin-bottom:16px;'>Bulk special price is now active in CRM</p>
            <div class='card-box' style='background:#f0fdf4;border-color:#bbf7d0;'>
                <div class='detail-row'>
                    <span class='detail-label'>Request Code</span>
                    <span class='detail-value'><span class='badge badge-approved'>{$req['request_code']}</span></span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Customer</span>
                    <span class='detail-value'>{$req['customer_name']} ({$req['customer_phone']})</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Product</span>
                    <span class='detail-value'>{$req['product_name']} ({$req['size']})</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Standard Price</span>
                    <span class='detail-value' style='text-decoration:line-through;color:#94a3b8;'>₹{$req['selling_price']}/pc</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Approved Price</span>
                    <span class='detail-value' style='color:#059669;font-size:16px;font-weight:800;'>₹{$req['requested_price']}/pc</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Total Order Value</span>
                    <span class='detail-value' style='color:#065f46;'>₹{$req['total_requested_amount']} ({$req['quantity']} pcs)</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Requested By</span>
                    <span class='detail-value'>{$req['staff_name']}</span>
                </div>
            </div>
            <div style='background:#ecfdf5;border:1px solid #a7f3d0;border-radius:12px;padding:12px;text-align:center;font-size:12px;color:#047857;font-weight:600;'>
                Staff workstation updated in real-time. Staff can now take this order with the special approved price.
            </div>
        ");
        exit;
    } elseif ($decision === 'reject') {
        // If confirmed or POST
        if ($confirm === '1' || $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (empty($reason)) {
                $reason = "Price too low for requested bulk quantity.";
            }
            $rejectedBy = 'Super Admin (via WhatsApp Link)';
            $pdo->prepare("
                UPDATE `bulk_price_requests`
                SET `status` = 'REJECTED',
                    `rejection_reason` = ?,
                    `admin_notes` = ?,
                    `approved_by` = ?,
                    `updated_at` = NOW()
                WHERE `id` = ?
            ")->execute([$reason, $reason, $rejectedBy, $req['id']]);

            // Audit log
            try {
                $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `details`) VALUES ('BULK_PRICE_REJECTED', 'PRICING', ?, ?)")
                    ->execute([$rejectedBy, "Rejected bulk request {$req['request_code']} with reason: $reason via WhatsApp Link"]);
            } catch (Exception $e) {}

            // Broadcast to bridge & dispatch WhatsApp confirmation to Admin AND Staff
            $updatedReq = array_merge($req, [
                'status' => 'REJECTED',
                'rejection_reason' => $reason,
                'approved_by' => $rejectedBy
            ]);
            dispatchBulkDecisionWhatsAppNotifications($pdo, $updatedReq, 'REJECTED', $reason, $rejectedBy);

            $safeSubReason = htmlspecialchars($reason);
            $renderShell("Request Rejected", "
                <div class='status-icon icon-danger'>✕</div>
                <h2 style='text-align:center;font-size:20px;font-weight:800;color:#9f1239;margin-bottom:4px;'>Request Rejected</h2>
                <p style='text-align:center;color:#64748b;font-size:12px;margin-bottom:16px;'>Bulk price request has been declined</p>
                <div class='card-box' style='background:#fff1f2;border-color:#fecdd3;'>
                    <div class='detail-row'>
                        <span class='detail-label'>Request Code</span>
                        <span class='detail-value'><span class='badge badge-rejected'>{$req['request_code']}</span></span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Customer</span>
                        <span class='detail-value'>{$req['customer_name']}</span>
                    </div>
                    <div class='detail-row'>
                        <span class='detail-label'>Reason</span>
                        <span class='detail-value' style='color:#e11d48;'>{$safeSubReason}</span>
                    </div>
                </div>
                <div style='background:#fef2f2;border:1px solid #fecaca;border-radius:12px;padding:12px;text-align:center;font-size:12px;color:#991b1b;font-weight:600;'>
                    Staff workstation notified in real-time.
                </div>
            ");
            exit;
        }

        // Show Rejection reason selection page
        $renderShell("Decline Request", "
            <h2 style='font-size:18px;font-weight:800;color:#0f172a;margin-bottom:4px;'>Decline Bulk Price</h2>
            <p style='color:#64748b;font-size:12px;margin-bottom:16px;'>Select or enter a reason for rejecting request <b>{$req['request_code']}</b>.</p>
            <div class='card-box'>
                <div class='detail-row'>
                    <span class='detail-label'>Customer</span>
                    <span class='detail-value'>{$req['customer_name']}</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Product</span>
                    <span class='detail-value'>{$req['product_name']} ({$req['quantity']} pcs)</span>
                </div>
                <div class='detail-row'>
                    <span class='detail-label'>Requested Price</span>
                    <span class='detail-value' style='color:#e11d48;font-weight:800;'>₹{$req['requested_price']}/pc</span>
                </div>
            </div>
            <form method='POST' action='api.php?action=bulk_link_action'>
                <input type='hidden' name='token' value='{$token}'>
                <input type='hidden' name='code' value='{$req['request_code']}'>
                <input type='hidden' name='decision' value='reject'>
                <input type='hidden' name='confirm' value='1'>
                <div style='margin-bottom:8px;'>
                    <span style='font-size:12px;font-weight:700;color:#475569;'>Quick Reasons:</span>
                    <div style='margin-top:6px;'>
                        <span class='chip' onclick='setReason(&quot;Price too low for this bulk order quantity&quot;)'>Price too low</span>
                        <span class='chip' onclick='setReason(&quot;Insufficient stock for bulk quantity&quot;)'>Low stock</span>
                        <span class='chip' onclick='setReason(&quot;Margin below cost / minimum price&quot;)'>Low margin</span>
                        <span class='chip' onclick='setReason(&quot;Cannot offer discount on this collection&quot;)'>No discount</span>
                    </div>
                </div>
                <textarea id='rejection_reason' name='rejection_reason' rows='3' placeholder='Enter reason for staff...' required>Price too low for this bulk order quantity.</textarea>
                <button type='submit' class='btn btn-reject'>Confirm Rejection</button>
            </form>
            <script>
                function setReason(txt) {
                    document.getElementById('rejection_reason').value = txt;
                }
            </script>
        ");
        exit;
    }

    $renderShell("Bulk Price Request", "
        <h2 style='text-align:center;font-size:18px;'>Pending Decision</h2>
        <div class='card-box' style='margin-top:16px;'>
            <div class='detail-row'><span class='detail-label'>Request</span><span class='detail-value'>{$req['request_code']}</span></div>
            <div class='detail-row'><span class='detail-label'>Customer</span><span class='detail-value'>{$req['customer_name']}</span></div>
            <div class='detail-row'><span class='detail-label'>Product</span><span class='detail-value'>{$req['product_name']}</span></div>
            <div class='detail-row'><span class='detail-label'>Requested</span><span class='detail-value'>₹{$req['requested_price']}/pc (Total: ₹{$req['total_requested_amount']})</span></div>
        </div>
        <a href='api.php?action=bulk_link_action&token=".urlencode($token)."&code=".urlencode($req['request_code'])."&decision=approve' class='btn btn-approve' style='margin-bottom:10px;'>✓ Approve Request</a>
        <a href='api.php?action=bulk_link_action&token=".urlencode($token)."&code=".urlencode($req['request_code'])."&decision=reject' class='btn btn-reject'>✕ Reject Request</a>
    ");
    exit;
}

// =========================================================================
// 4. SEND OUTBOUND WHATSAPP MESSAGE TO CUSTOMER (Via Baileys Bridge)
// =========================================================================
if ($action === 'edit_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $msgId = trim((string)($data['message_id'] ?? $data['id'] ?? ''));
    $newText = trim((string)($data['new_text'] ?? $data['text'] ?? ''));
    $phone = trim((string)($data['phone'] ?? ''));
    $jid = trim((string)($data['jid'] ?? ''));
    $opUid = trim((string)($data['operation_uid'] ?? ('op_edit_' . $msgId . '_' . md5($newText))));
    $actor = $_SESSION['user']['username'] ?? $_SESSION['user']['id'] ?? 'staff';

    if (empty($_SESSION['user']['id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }

    if ($msgId === '' || $newText === '') {
        echo json_encode(['status' => 'error', 'message' => 'message_id and new_text are required']);
        exit;
    }

    try {
        if (shouldRunRuntimeDDL()) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `message_edit_history` (`id` INT AUTO_INCREMENT PRIMARY KEY, `message_id` INT NOT NULL, `message_uid` VARCHAR(100) NULL, `old_text` TEXT NULL, `new_text` TEXT NOT NULL, `edited_by` VARCHAR(50) NULL, `operation_uid` VARCHAR(100) NULL, `edited_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(`message_id`), INDEX(`message_uid`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `message_operations` (`id` INT AUTO_INCREMENT PRIMARY KEY, `operation_uid` VARCHAR(100) NOT NULL UNIQUE, `message_id` INT NOT NULL, `message_uid` VARCHAR(100) NULL, `operation_type` ENUM('edit', 'delete') NOT NULL, `status` ENUM('pending', 'processing', 'confirmed', 'failed', 'unknown') NOT NULL DEFAULT 'pending', `account_id` VARCHAR(50) NULL, `remote_jid` VARCHAR(150) NULL, `error_message` TEXT NULL, `requested_by` VARCHAR(50) NULL, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, `completed_at` DATETIME NULL, INDEX(`message_id`), INDEX(`status`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            try { $pdo->exec("ALTER TABLE `message_operations` ADD COLUMN `completed_at` DATETIME NULL"); } catch (Exception $e) {}
            foreach (['is_edited' => 'TINYINT(1) NOT NULL DEFAULT 0', 'edited_at' => 'DATETIME NULL', 'edited_by' => 'VARCHAR(50) NULL', 'is_deleted' => 'TINYINT(1) NOT NULL DEFAULT 0', 'deleted_at' => 'DATETIME NULL', 'deleted_by' => 'VARCHAR(50) NULL', 'whatsapp_msg_id' => 'VARCHAR(128) NULL', 'whatsapp_key_json' => 'TEXT NULL', 'remote_jid' => 'VARCHAR(150) NULL', 'temp_client_id' => 'VARCHAR(100) NULL'] as $col => $def) {
                if (!$pdo->query("SHOW COLUMNS FROM `messages` LIKE '$col'")->fetch()) {
                    $pdo->exec("ALTER TABLE `messages` ADD COLUMN `$col` $def");
                }
            }
        }
        $altUid = trim((string)($data['message_uid'] ?? ''));
        $altWaId = trim((string)($data['whatsapp_msg_id'] ?? ''));
        $sql = "SELECT id, message_uid, whatsapp_msg_id, whatsapp_key_json, remote_jid, customer_id, account_id, sender_jid, direction, text, timestamp_epoch FROM messages WHERE id = ? OR message_uid = ? OR whatsapp_msg_id = ? OR temp_client_id = ?";
        $params = [$msgId, $msgId, $msgId, $msgId];
        if ($altUid !== '') {
            $sql .= " OR message_uid = ?";
            $params[] = $altUid;
        }
        if ($altWaId !== '') {
            $sql .= " OR whatsapp_msg_id = ?";
            $params[] = $altWaId;
        }
        $sql .= " LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $msgRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$msgRow) {
            echo json_encode(['status' => 'error', 'message' => 'Message not found']);
            exit;
        }
        if (!empty($msgRow['timestamp_epoch']) && (time() - (int)$msgRow['timestamp_epoch']) > 600) {
            echo json_encode(['status' => 'error', 'message' => 'Delete time limit (10 minutes) has expired']);
            exit;
        }
        if (($msgRow['direction'] ?? '') !== 'outbound') {
            echo json_encode(['status' => 'error', 'message' => 'Only outbound messages can be edited']);
            exit;
        }
        if (!empty($msgRow['is_deleted'])) {
            echo json_encode(['status' => 'error', 'message' => 'Deleted messages cannot be edited']);
            exit;
        }
        if (!empty($msgRow['timestamp_epoch']) && (time() - (int)$msgRow['timestamp_epoch']) > 300) {
            echo json_encode(['status' => 'error', 'message' => 'Edit time limit (5 minutes) has expired']);
            exit;
        }

        $waKey = !empty($msgRow['whatsapp_key_json']) ? json_decode($msgRow['whatsapp_key_json'], true) : null;
        if (!is_array($waKey) && !empty($data['whatsapp_key'])) {
            $waKey = is_string($data['whatsapp_key']) ? json_decode($data['whatsapp_key'], true) : $data['whatsapp_key'];
        }
        $waMsgId = (is_array($waKey) && !empty($waKey['id'])) ? $waKey['id'] : ($msgRow['whatsapp_msg_id'] ?: ($data['whatsapp_msg_id'] ?? null));
        if (empty($waMsgId) || preg_match('/^\d{13}$/', (string)$waMsgId) || strpos((string)$waMsgId, 'wamid_') === 0 || strpos((string)$waMsgId, 'msg_') === 0) {
            $pdo->prepare("UPDATE messages SET text = ?, message_text = ?, is_edited = 1, edited_at = NOW(), edited_by = ? WHERE id = ?")
                ->execute([$newText, $newText, $actor, $msgRow['id']]);
            echo json_encode(['status' => 'success', 'message' => 'Message edited in CRM', 'message_id' => $msgRow['id'], 'new_text' => $newText]);
            exit;
        }

        $resolvedAccountId = $msgRow['account_id'] ?: trim((string)($data['account_id'] ?? 'account_1'));
        $resolvedJid = ($waKey['remoteJid'] ?? null) ?: ($msgRow['remote_jid'] ?? null) ?: $msgRow['sender_jid'] ?: $jid;
        if ($resolvedJid === '' && $phone === '' && !empty($msgRow['customer_id'])) {
            $cStmt = $pdo->prepare("SELECT phone FROM customers WHERE id = ? LIMIT 1");
            $cStmt->execute([$msgRow['customer_id']]);
            $phone = trim((string)($cStmt->fetchColumn() ?: ''));
        }

        // Record pending operation (idempotent)
        @$pdo->prepare("INSERT IGNORE INTO message_operations (operation_uid, message_id, message_uid, operation_type, status, account_id, remote_jid, requested_by) VALUES (?, ?, ?, 'edit', 'pending', ?, ?, ?)")
            ->execute([$opUid, $msgRow['id'], $waMsgId, $resolvedAccountId, $resolvedJid ?: $phone, $actor]);

        // Call Bridge FIRST — only update MySQL after Bridge confirms
        $bridgeBase = function_exists('getEffectiveBridgeUrl') ? rtrim(getEffectiveBridgeUrl(), '/') : (defined('BRIDGE_URL') ? rtrim(BRIDGE_URL, '/') : '');
        $ch = curl_init($bridgeBase . '/api/messages/edit');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => getBridgeAuthHeaders(),
            CURLOPT_POSTFIELDS => json_encode([
                'whatsapp_msg_id' => $waMsgId,
                'whatsapp_key' => $waKey,
                'phone' => $phone,
                'jid' => $resolvedJid,
                'new_text' => $newText,
                'accountId' => $resolvedAccountId,
                'operation_uid' => $opUid
            ]),
            CURLOPT_TIMEOUT => 10
        ]);
        $bridgeResp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $bridgeJson = json_decode((string)$bridgeResp, true);
        if ($curlErr || $httpCode < 200 || $httpCode >= 300 || ($bridgeJson['status'] ?? '') !== 'success') {
            $errMsg = $curlErr ?: ($bridgeJson['message'] ?? "Bridge ($bridgeBase) returned HTTP $httpCode");
            @$pdo->prepare("UPDATE message_operations SET status = 'failed', error_message = ? WHERE operation_uid = ?")
                ->execute([$errMsg, $opUid]);
            echo json_encode(['status' => 'error', 'message' => 'WhatsApp edit failed: ' . $errMsg]);
            exit;
        }

        // Bridge confirmed — update MySQL in transaction
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE messages SET text = ?, message_text = ?, is_edited = 1, edited_at = NOW(), edited_by = ? WHERE id = ? OR (whatsapp_msg_id IS NOT NULL AND whatsapp_msg_id = ?) OR (customer_id = ? AND direction = 'outbound' AND whatsapp_msg_id IS NULL AND text = ? AND ABS(COALESCE(timestamp_epoch, 0) - ?) <= 15)")
            ->execute([$newText, $newText, $actor, $msgRow['id'], $waMsgId, $msgRow['customer_id'], $msgRow['text'], (int)($msgRow['timestamp_epoch'] ?? 0)]);
        @$pdo->prepare("INSERT INTO message_edit_history (message_id, message_uid, old_text, new_text, edited_by) VALUES (?, ?, ?, ?, ?)")
            ->execute([$msgRow['id'], $waMsgId, $msgRow['text'], $newText, $actor]);
        @$pdo->prepare("UPDATE message_operations SET status = 'confirmed' WHERE operation_uid = ?")
            ->execute([$opUid]);
        $pdo->commit();

        echo json_encode([
            'status' => 'success',
            'message_id' => $msgRow['id'],
            'whatsapp_msg_id' => $waMsgId,
            'new_text' => $newText,
            'operation_uid' => $opUid
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'update_outbound_whatsapp_id' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $tempId = trim((string)($data['temp_client_id'] ?? ''));
    $msgUid = trim((string)($data['message_uid'] ?? ''));
    $waId = trim((string)($data['whatsapp_msg_id'] ?? ''));
    $waKey = !empty($data['whatsapp_key']) ? (is_string($data['whatsapp_key']) ? $data['whatsapp_key'] : json_encode($data['whatsapp_key'])) : null;
    $remoteJid = trim((string)($data['remote_jid'] ?? ''));
    $accountId = trim((string)($data['account_id'] ?? 'account_1'));
    $resultCode = 'unmatched';
    if ($waId !== '' && $accountId !== '' && ($tempId !== '' || $msgUid !== '')) {
        $stmt = $pdo->prepare("
            UPDATE `messages`
            SET `whatsapp_msg_id` = ?,
                `whatsapp_key_json` = COALESCE(?, `whatsapp_key_json`),
                `remote_jid` = COALESCE(NULLIF(?, ''), `remote_jid`),
                `status` = CASE
                    WHEN UPPER(COALESCE(`status`, '')) IN ('DELIVERED', 'READ', 'PLAYED') THEN `status`
                    ELSE 'SENT'
                END
            WHERE `direction` = 'outbound'
              AND `account_id` = ?
              AND ((`temp_client_id` != '' AND `temp_client_id` = ?) OR (`message_uid` != '' AND `message_uid` = ?))
            ORDER BY `id` DESC
            LIMIT 1
        ");
        $stmt->execute([$waId, $waKey, $remoteJid, $accountId, $tempId, $msgUid]);
        $resultCode = $stmt->rowCount() > 0 ? 'updated' : 'unmatched';
        // Fallback: if account_id didn't match existing row, match by exact temp_client_id/message_uid
        if ($resultCode === 'unmatched' && ($tempId !== '' || $msgUid !== '')) {
            $fbStmt = $pdo->prepare("
                UPDATE `messages`
                SET `whatsapp_msg_id` = ?,
                    `whatsapp_key_json` = COALESCE(?, `whatsapp_key_json`),
                    `remote_jid` = COALESCE(NULLIF(?, ''), `remote_jid`),
                    `account_id` = COALESCE(NULLIF(`account_id`, ''), ?),
                    `status` = CASE
                        WHEN UPPER(COALESCE(`status`, '')) IN ('DELIVERED', 'READ', 'PLAYED') THEN `status`
                        ELSE 'SENT'
                    END
                WHERE `direction` = 'outbound'
                  AND ((`temp_client_id` != '' AND `temp_client_id` = ?) OR (`message_uid` != '' AND `message_uid` = ?))
                ORDER BY `id` DESC
                LIMIT 1
            ");
            $fbStmt->execute([$waId, $waKey, $remoteJid, $accountId, $tempId, $msgUid]);
            $resultCode = $fbStmt->rowCount() > 0 ? 'updated' : 'unmatched';
        }
    }
    echo json_encode(['status' => 'success', 'result' => $resultCode, 'whatsapp_msg_id' => $waId, 'account_id' => $accountId]);
    exit;
}

if ($action === 'register_bulk_child_id' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $childWaId = trim((string)($data['child_wa_msg_id'] ?? ''));
    $parentWaId = trim((string)($data['parent_wa_msg_id'] ?? ''));
    $msgUid = trim((string)($data['message_uid'] ?? ''));
    $tempId = trim((string)($data['temp_client_id'] ?? ''));
    $accountId = trim((string)($data['account_id'] ?? 'account_1'));
    $photoIndex = isset($data['photo_index']) ? max(1, (int)$data['photo_index']) : 2;
    $initStatus = strtoupper(trim((string)($data['status'] ?? 'SENT')));
    if (!in_array($initStatus, ['SENDING', 'SENT', 'DELIVERED', 'READ', 'PLAYED', 'FAILED'], true)) {
        $initStatus = 'SENT';
    }
    if ($childWaId === '' || !$pdo) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'result' => 'rejected', 'message' => 'child_wa_msg_id and DB required']);
        exit;
    }
    try {
        static $bulkChildTableReady = false;
        if (!$bulkChildTableReady) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `message_bulk_children` (
                    `child_wa_msg_id` VARCHAR(128) NOT NULL,
                    `parent_message_id` INT NOT NULL,
                    `parent_wa_msg_id` VARCHAR(128) NULL,
                    `account_id` VARCHAR(64) NOT NULL,
                    `photo_index` SMALLINT NOT NULL DEFAULT 2,
                    `status` VARCHAR(20) NOT NULL DEFAULT 'SENT',
                    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`child_wa_msg_id`),
                    KEY `idx_mbc_parent` (`parent_message_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $bulkChildTableReady = true;
        }
        $parentRow = null;
        if ($parentWaId !== '') {
            $ps = $pdo->prepare("SELECT `id`, `whatsapp_msg_id` FROM `messages` WHERE `whatsapp_msg_id` = ? AND `direction` = 'outbound' ORDER BY `id` DESC LIMIT 1");
            $ps->execute([$parentWaId]);
            $parentRow = $ps->fetch(PDO::FETCH_ASSOC);
        }
        if (!$parentRow && $msgUid !== '') {
            $ps = $pdo->prepare("SELECT `id`, `whatsapp_msg_id` FROM `messages` WHERE `message_uid` = ? AND `direction` = 'outbound' ORDER BY `id` DESC LIMIT 1");
            $ps->execute([$msgUid]);
            $parentRow = $ps->fetch(PDO::FETCH_ASSOC);
        }
        if (!$parentRow && $tempId !== '') {
            try {
                $ps = $pdo->prepare("SELECT `id`, `whatsapp_msg_id` FROM `messages` WHERE `temp_client_id` = ? AND `direction` = 'outbound' ORDER BY `id` DESC LIMIT 1");
                $ps->execute([$tempId]);
                $parentRow = $ps->fetch(PDO::FETCH_ASSOC);
            } catch (Exception $eTmp) {}
        }
        if (!$parentRow) {
            echo json_encode(['status' => 'success', 'result' => 'parent_not_found', 'child_wa_msg_id' => $childWaId]);
            exit;
        }
        $parentId = (int)$parentRow['id'];
        $resolvedParentWaId = $parentWaId !== '' ? $parentWaId : ($parentRow['whatsapp_msg_id'] ?? null);
        $ins = $pdo->prepare("
            INSERT INTO `message_bulk_children` (`child_wa_msg_id`, `parent_message_id`, `parent_wa_msg_id`, `account_id`, `photo_index`, `status`)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `parent_message_id` = VALUES(`parent_message_id`),
                `parent_wa_msg_id` = COALESCE(VALUES(`parent_wa_msg_id`), `parent_wa_msg_id`)
        ");
        $ins->execute([$childWaId, $parentId, $resolvedParentWaId, $accountId, $photoIndex, $initStatus]);
        echo json_encode([
            'status' => 'success',
            'result' => 'registered',
            'parent_message_id' => $parentId,
            'parent_wa_msg_id' => $resolvedParentWaId,
            'child_wa_msg_id' => $childWaId
        ]);
    } catch (Exception $e) {
        error_log('[register_bulk_child_id] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'error', 'result' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'auto_assign_settings') {
    $existing = getAutoAssignSettings($pdo);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $reqData = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $enabled = false; // Auto-Assign completely disabled
        $lowThreshold = array_key_exists('low_threshold', $reqData) ? max(0, (int)$reqData['low_threshold']) : (int)$existing['low_threshold'];
        $updatedBy = $_SESSION['user']['id'] ?? ($_SESSION['user']['username'] ?? 'admin');
        $saved = saveAutoAssignSettings($pdo, $enabled, $lowThreshold, $updatedBy);
        echo json_encode(['status' => 'success', 'enabled' => false, 'low_threshold' => $saved['low_threshold']]);
        exit;
    }
    echo json_encode(['status' => 'success', 'enabled' => false, 'low_threshold' => (int)$existing['low_threshold']]);
    exit;
}

if ($action === 'audit_assignment_conflicts') {
    if (empty($_SESSION['user']['id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }
    try {
        $conflicts = [];
        if ($pdo) {
            $cStmt = $pdo->query("
                SELECT c.id AS customer_id, c.name AS customer_name, c.phone, c.account_id,
                       c.assigned_to AS customer_owner, q.id AS query_id, q.assigned_to AS query_owner
                FROM `customers` c
                JOIN `queries` q ON q.customer_id = c.id
                WHERE c.assigned_to IS NOT NULL AND c.assigned_to != '' AND UPPER(c.assigned_to) != 'UNASSIGNED'
                  AND q.assigned_to IS NOT NULL AND q.assigned_to != '' AND UPPER(q.assigned_to) != 'UNASSIGNED'
                  AND c.assigned_to != q.assigned_to
                LIMIT 200
            ");
            $conflicts = $cStmt ? $cStmt->fetchAll(PDO::FETCH_ASSOC) : [];

            $dupStmt = $pdo->query("
                SELECT COALESCE(NULLIF(account_id, ''), 'account_1') AS account_id,
                       RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10) AS phone10,
                       COUNT(*) AS cnt,
                       GROUP_CONCAT(CONCAT(id, ':', COALESCE(NULLIF(assigned_to, ''), 'UNASSIGNED')) SEPARATOR ', ') AS records
                FROM `customers`
                WHERE phone IS NOT NULL AND phone != '' AND LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', ''), '(', '')) >= 10
                GROUP BY account_id, phone10
                HAVING cnt > 1
                LIMIT 200
            ");
            $duplicates = $dupStmt ? $dupStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } else {
            $duplicates = [];
        }
        echo json_encode([
            'status' => 'success',
            'conflict_count' => count($conflicts),
            'conflicts' => $conflicts,
            'duplicate_count' => count($duplicates),
            'duplicates' => $duplicates
        ]);
        exit;
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

if ($action === 'auto_assign_least_loaded' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['user']['id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }
    echo json_encode(['status' => 'success', 'auto_enabled' => false, 'disabled' => true, 'low_threshold' => 0, 'assigned_count' => 0, 'message' => 'Auto-assign is disabled.']);
    exit;
    try {
        ensureAutoAssignSchema($pdo);
        $reqData = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        $isPreview = !empty($reqData['preview']);
        $isAutoCheck = !empty($reqData['auto_check']);
        $limit = isset($reqData['limit']) && is_numeric($reqData['limit']) ? max(0, (int)$reqData['limit']) : 0;

        $cfg = getAutoAssignSettings($pdo);
        $autoEnabled = (bool)$cfg['enabled'];
        $lowThreshold = (int)$cfg['low_threshold'];

        if ($isAutoCheck && !$autoEnabled) {
            echo json_encode(['status' => 'success', 'auto_enabled' => false, 'low_threshold' => $lowThreshold, 'assigned_count' => 0]);
            exit;
        }

        // 1. Fetch active staff workload using distinct customer threads
        $wl = getStaffWorkloadCounts($pdo);
        $loadMap = $wl['loadMap'];
        $nameMap = $wl['nameMap'];
        $roleMap = $wl['roleMap'];
        if (empty($loadMap)) {
            echo json_encode(['status' => 'error', 'message' => 'No active staff members found to assign messages to.']);
            exit;
        }
        $assignedNow = array_fill_keys(array_keys($loadMap), 0);

        // 2. Fetch genuinely unassigned queries (also check authoritative customers.assigned_to)
        $qStmt = $pdo->query("
            SELECT q.id, q.customer_id, q.account_id, c.assigned_to AS customer_owner,
                   COALESCE(NULLIF(c.phone, ''), NULLIF(c.whatsapp, ''), q.customer_phone) AS customer_phone
            FROM `queries` q
            LEFT JOIN `customers` c ON c.id = q.customer_id
            WHERE (q.assigned_to IS NULL OR q.assigned_to = '' OR UPPER(q.assigned_to) = 'UNASSIGNED')
            ORDER BY q.id ASC
        ");
        $allUnassigned = $qStmt ? $qStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $genuinelyUnassignedCount = 0;
        foreach ($allUnassigned as $row) {
            if (isUnassignedValue($row['customer_owner'] ?? '')) {
                $genuinelyUnassignedCount++;
            }
        }

        if ($isPreview) {
            $staffList = [];
            foreach ($nameMap as $sid => $sName) {
                $staffList[] = [
                    'staff_id' => $sid,
                    'staff_name' => $sName,
                    'role' => $roleMap[$sid],
                    'current_active' => $loadMap[$sid]
                ];
            }
            usort($staffList, function ($a, $b) {
                return $a['current_active'] <=> $b['current_active'];
            });
            echo json_encode([
                'status' => 'success',
                'preview' => true,
                'unassigned_count' => $genuinelyUnassignedCount,
                'staff' => $staffList
            ]);
            exit;
        }

        if (empty($allUnassigned)) {
            echo json_encode(['status' => 'success', 'auto_enabled' => $autoEnabled, 'low_threshold' => $lowThreshold, 'assigned_count' => 0, 'message' => 'No unassigned messages found.', 'distribution' => []]);
            exit;
        }

        $unassigned = ($limit > 0 && $limit < count($allUnassigned)) ? array_slice($allUnassigned, 0, $limit) : $allUnassigned;

        // 3. Acquire advisory lock so two admin tabs/inbound requests cannot double-assign the same customer
        $gotLock = (int)$pdo->query("SELECT COALESCE(GET_LOCK('grm_auto_assign_lock', 2), 0)")->fetchColumn();
        if (!$gotLock) {
            echo json_encode(['status' => 'success', 'auto_enabled' => $autoEnabled, 'low_threshold' => $lowThreshold, 'assigned_count' => 0, 'message' => 'Auto-assign already running.']);
            exit;
        }

        $totalAssigned = 0;
        $initiatedBy = $_SESSION['user']['id'] ?? ($_SESSION['user']['username'] ?? 'admin');
        $processedCustomers = [];

        try {
            foreach ($unassigned as $uq) {
                $cid = $uq['customer_id'] ?? '';
                $qid = $uq['id'];
                $custOwner = $uq['customer_owner'] ?? '';
                if (isUnassignedValue($custOwner)) {
                    $custOwner = findExistingPhoneOwner($pdo, $cid, $uq['customer_phone'] ?? '');
                }

                // Protect existing customer owner: if customer (or any matching 10-digit phone row) is already assigned, sync query to that SAME owner!
                if (!empty($custOwner) && !isUnassignedValue($custOwner)) {
                    $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`,'NEW')) IN ('RESOLVED','CONVERTED','DND','CLOSED'), `status`, 'ASSIGNED') WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                        ->execute([$custOwner, $qid]);
                    if (!empty($cid)) {
                        $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                            ->execute([$custOwner, $cid]);
                        $processedCustomers[$cid] = $custOwner;
                    }
                    continue;
                }

                if (!empty($cid) && isset($processedCustomers[$cid])) {
                    // Same customer had multiple unassigned query rows: keep same staff
                    $existingChosen = $processedCustomers[$cid];
                    $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`,'NEW')) IN ('RESOLVED','CONVERTED','DND','CLOSED'), `status`, 'ASSIGNED') WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                        ->execute([$existingChosen, $qid]);
                    continue;
                }

                $bestId = pickLeastLoadedEligibleStaff($pdo, $lowThreshold, $loadMap);
                if ($bestId === null) break; // All eligible staff reached threshold

                if (!empty($cid)) {
                    $resAssign = assignCustomerAtomically(
                        $pdo,
                        $cid,
                        $qid,
                        $uq['account_id'] ?? null,
                        $bestId,
                        $isAutoCheck ? 'AUTO_BACKGROUND' : 'AUTO_MANUAL_TRIGGER',
                        'Least-loaded auto-assign',
                        $initiatedBy,
                        true
                    );
                    if (!empty($resAssign['assigned'])) {
                        $processedCustomers[$cid] = $bestId;
                        $loadMap[$bestId]++;
                        $assignedNow[$bestId]++;
                        $totalAssigned++;
                    } elseif (!empty($resAssign['preserved']) && !empty($resAssign['owner'])) {
                        $processedCustomers[$cid] = $resAssign['owner'];
                    }
                } else {
                    $updQ = $pdo->prepare("UPDATE `queries` SET `assigned_to` = ? WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')");
                    $updQ->execute([$bestId, $qid]);
                    if ($updQ->rowCount() > 0) {
                        $loadMap[$bestId]++;
                        $assignedNow[$bestId]++;
                        $totalAssigned++;
                    }
                }
            }
        } finally {
            @$pdo->query("SELECT RELEASE_LOCK('grm_auto_assign_lock')");
        }

        $distribution = [];
        foreach ($nameMap as $sid => $sName) {
            $distribution[] = [
                'staff_id' => $sid,
                'staff_name' => $sName,
                'role' => $roleMap[$sid],
                'assigned_added' => $assignedNow[$sid],
                'total_active_now' => $loadMap[$sid]
            ];
        }
        usort($distribution, function ($a, $b) {
            return $a['total_active_now'] <=> $b['total_active_now'];
        });

        echo json_encode([
            'status' => 'success',
            'auto_enabled' => $autoEnabled,
            'low_threshold' => $lowThreshold,
            'assigned_count' => $totalAssigned,
            'remaining_unassigned' => max(0, $genuinelyUnassignedCount - $totalAssigned),
            'distribution' => $distribution
        ]);
        exit;
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'Auto-assign failed: ' . $e->getMessage()]);
        exit;
    }
}

if ($action === 'webhook_message_revoke' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $waId = trim((string)($data['whatsapp_msg_id'] ?? ''));
    if ($waId !== '') {
        $deletedPlaceholder = '🚫 This message was deleted';
        $pdo->prepare("UPDATE messages SET text = ?, message_text = ?, media_url = NULL, is_deleted = 1, deleted_at = NOW(), deleted_by = 'whatsapp' WHERE whatsapp_msg_id = ?")
            ->execute([$deletedPlaceholder, $deletedPlaceholder, $waId]);
    }
    echo json_encode(['status' => 'success']);
    exit;
}

if ($action === 'delete_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $msgId = trim((string)($data['message_id'] ?? $data['id'] ?? ''));
    $phone = trim((string)($data['phone'] ?? ''));
    $jid = trim((string)($data['jid'] ?? ''));
    $opUid = trim((string)($data['operation_uid'] ?? ('op_del_' . $msgId)));
    $actor = $_SESSION['user']['username'] ?? $_SESSION['user']['id'] ?? 'staff';

    if (empty($_SESSION['user']['id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }

    if ($msgId === '') {
        echo json_encode(['status' => 'error', 'message' => 'message_id is required']);
        exit;
    }

    try {
        if (shouldRunRuntimeDDL()) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `message_deletion_history` (`id` INT AUTO_INCREMENT PRIMARY KEY, `message_id` INT NOT NULL, `message_uid` VARCHAR(100) NULL, `original_text` TEXT NULL, `deleted_by` VARCHAR(50) NULL, `operation_uid` VARCHAR(100) NULL, `deleted_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(`message_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `message_operations` (`id` INT AUTO_INCREMENT PRIMARY KEY, `operation_uid` VARCHAR(100) NOT NULL UNIQUE, `message_id` INT NOT NULL, `message_uid` VARCHAR(100) NULL, `operation_type` ENUM('edit', 'delete') NOT NULL, `status` ENUM('pending', 'processing', 'confirmed', 'failed', 'unknown') NOT NULL DEFAULT 'pending', `account_id` VARCHAR(50) NULL, `remote_jid` VARCHAR(150) NULL, `error_message` TEXT NULL, `requested_by` VARCHAR(50) NULL, `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, `completed_at` DATETIME NULL, INDEX(`message_id`), INDEX(`status`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            try { $pdo->exec("ALTER TABLE `message_operations` ADD COLUMN `completed_at` DATETIME NULL"); } catch (Exception $e) {}
            foreach (['whatsapp_msg_id' => 'VARCHAR(128) NULL', 'whatsapp_key_json' => 'TEXT NULL', 'remote_jid' => 'VARCHAR(150) NULL', 'temp_client_id' => 'VARCHAR(100) NULL'] as $col => $def) {
                if (!$pdo->query("SHOW COLUMNS FROM `messages` LIKE '$col'")->fetch()) {
                    $pdo->exec("ALTER TABLE `messages` ADD COLUMN `$col` $def");
                }
            }
        }
        $altUid = trim((string)($data['message_uid'] ?? ''));
        $altWaId = trim((string)($data['whatsapp_msg_id'] ?? ''));
        $sql = "SELECT id, message_uid, whatsapp_msg_id, whatsapp_key_json, remote_jid, customer_id, account_id, sender_jid, direction, timestamp_epoch FROM messages WHERE id = ? OR message_uid = ? OR whatsapp_msg_id = ? OR temp_client_id = ?";
        $params = [$msgId, $msgId, $msgId, $msgId];
        if ($altUid !== '') {
            $sql .= " OR message_uid = ?";
            $params[] = $altUid;
        }
        if ($altWaId !== '') {
            $sql .= " OR whatsapp_msg_id = ?";
            $params[] = $altWaId;
        }
        $sql .= " LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $msgRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $deleteForMe = !empty($data['delete_for_me']) || (($data['delete_mode'] ?? '') === 'me');
        if ($deleteForMe) {
            $custIdFallback = trim((string)($data['customer_id'] ?? ($msgRow['customer_id'] ?? '')));
            $textFallback = trim((string)($data['text'] ?? ''));
            if (!$msgRow && $custIdFallback !== '' && $textFallback !== '') {
                $fbStmt = $pdo->prepare("SELECT id, message_uid, whatsapp_msg_id FROM messages WHERE customer_id = ? AND (text = ? OR message_text = ?) ORDER BY id DESC LIMIT 1");
                $fbStmt->execute([$custIdFallback, $textFallback, $textFallback]);
                $msgRow = $fbStmt->fetch(PDO::FETCH_ASSOC);
            }
            if ($msgRow) {
                $delStmt = $pdo->prepare("DELETE FROM `messages` WHERE `id` = ? OR (message_uid IS NOT NULL AND message_uid != '' AND message_uid = ?) OR (whatsapp_msg_id IS NOT NULL AND whatsapp_msg_id != '' AND whatsapp_msg_id = ?)");
                $delStmt->execute([$msgRow['id'], (string)($msgRow['message_uid'] ?? ''), (string)($msgRow['whatsapp_msg_id'] ?? '')]);
            }
            // DB-only deletion (legacy live_messages_queue.json purge removed)
            echo json_encode(['status' => 'success', 'mode' => 'me', 'message' => 'Message deleted for you (CRM only)']);
            exit;
        }
        if (!$msgRow) {
            echo json_encode(['status' => 'error', 'message' => 'Message not found']);
            exit;
        }
        if (!empty($msgRow['timestamp_epoch']) && (time() - (int)$msgRow['timestamp_epoch']) > 600) {
            echo json_encode(['status' => 'error', 'message' => 'Delete time limit (10 minutes) has expired']);
            exit;
        }
        if (($msgRow['direction'] ?? '') !== 'outbound') {
            $delStmt = $pdo->prepare("DELETE FROM `messages` WHERE `id` = ?");
            $delStmt->execute([$msgRow['id']]);
            echo json_encode(['status' => 'success', 'message' => 'Inbound message deleted from CRM']);
            exit;
        }

        $waKey = !empty($msgRow['whatsapp_key_json']) ? json_decode($msgRow['whatsapp_key_json'], true) : null;
        if (!is_array($waKey) && !empty($data['whatsapp_key'])) {
            $waKey = is_string($data['whatsapp_key']) ? json_decode($data['whatsapp_key'], true) : $data['whatsapp_key'];
        }
        $waMsgId = (is_array($waKey) && !empty($waKey['id'])) ? $waKey['id'] : ($msgRow['whatsapp_msg_id'] ?: ($data['whatsapp_msg_id'] ?? null));
        if (empty($waMsgId) || preg_match('/^\d{13}$/', (string)$waMsgId) || strpos((string)$waMsgId, 'wamid_') === 0 || strpos((string)$waMsgId, 'msg_') === 0) {
            $deletedPlaceholder = '🚫 This message was deleted';
            $pdo->prepare("UPDATE messages SET text = ?, message_text = ?, media_url = NULL, is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ?")
                ->execute([$deletedPlaceholder, $deletedPlaceholder, $actor, $msgRow['id']]);
            echo json_encode(['status' => 'success', 'whatsapp_revoked' => false, 'message' => 'Deleted in CRM only — this message has no WhatsApp message ID saved, so it could not be removed from the customer\'s phone.']);
            exit;
        }

        $resolvedAccountId = $msgRow['account_id'] ?: trim((string)($data['account_id'] ?? 'account_1'));
        $resolvedJid = ($waKey['remoteJid'] ?? null) ?: ($msgRow['remote_jid'] ?? null) ?: $msgRow['sender_jid'] ?: $jid;
        if ($resolvedJid === '' && $phone === '' && !empty($msgRow['customer_id'])) {
            $cStmt = $pdo->prepare("SELECT phone FROM customers WHERE id = ? LIMIT 1");
            $cStmt->execute([$msgRow['customer_id']]);
            $phone = trim((string)($cStmt->fetchColumn() ?: ''));
        }

        @$pdo->prepare("INSERT IGNORE INTO message_operations (operation_uid, message_id, message_uid, operation_type, status, account_id, remote_jid, requested_by) VALUES (?, ?, ?, 'delete', 'pending', ?, ?, ?)")
            ->execute([$opUid, $msgRow['id'], $waMsgId, $resolvedAccountId, $resolvedJid ?: $phone, $actor]);

        $bridgeBase = function_exists('getEffectiveBridgeUrl') ? rtrim(getEffectiveBridgeUrl(), '/') : (defined('BRIDGE_URL') ? rtrim(BRIDGE_URL, '/') : '');
        $ch = curl_init($bridgeBase . '/api/messages/delete');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => getBridgeAuthHeaders(),
            CURLOPT_POSTFIELDS => json_encode([
                'whatsapp_msg_id' => $waMsgId,
                'whatsapp_key' => $waKey,
                'phone' => $phone,
                'jid' => $resolvedJid,
                'accountId' => $resolvedAccountId,
                'operation_uid' => $opUid
            ]),
            CURLOPT_TIMEOUT => 10
        ]);
        $bridgeResp = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $bridgeJson = json_decode((string)$bridgeResp, true);
        if ($curlErr || $httpCode < 200 || $httpCode >= 300 || ($bridgeJson['status'] ?? '') !== 'success') {
            $errMsg = $curlErr ?: ($bridgeJson['message'] ?? "Bridge ($bridgeBase) returned HTTP $httpCode");
            if (stripos($errMsg, 'not-acceptable') === false) {
                @$pdo->prepare("UPDATE message_operations SET status = 'failed', error_message = ? WHERE operation_uid = ?")
                    ->execute([$errMsg, $opUid]);
                echo json_encode(['status' => 'error', 'message' => 'WhatsApp delete failed: ' . $errMsg]);
                exit;
            }
        }

        $deletedPlaceholder = '🚫 This message was deleted';
        $pdo->beginTransaction();
        @$pdo->prepare("INSERT INTO message_deletion_history (message_id, message_uid, original_text, deleted_by, operation_uid) SELECT id, message_uid, text, ?, ? FROM messages WHERE id = ?")
            ->execute([$actor, $opUid, $msgRow['id']]);
        $pdo->prepare("UPDATE messages SET text = ?, message_text = ?, media_url = NULL, is_deleted = 1, deleted_at = NOW(), deleted_by = ? WHERE id = ? OR (whatsapp_msg_id IS NOT NULL AND whatsapp_msg_id = ?) OR (customer_id = ? AND direction = 'outbound' AND whatsapp_msg_id IS NULL AND ABS(COALESCE(timestamp_epoch, 0) - ?) <= 15)")
            ->execute([$deletedPlaceholder, $deletedPlaceholder, $actor, $msgRow['id'], $waMsgId, $msgRow['customer_id'], (int)($msgRow['timestamp_epoch'] ?? 0)]);
        @$pdo->prepare("UPDATE message_operations SET status = 'confirmed', completed_at = NOW() WHERE operation_uid = ?")
            ->execute([$opUid]);
        $pdo->commit();

        echo json_encode([
            'status' => 'success',
            'message_id' => $msgRow['id'],
            'whatsapp_msg_id' => $waMsgId,
            'operation_uid' => $opUid
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}

if ($action === 'send_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $postData = json_decode($input, true);

    $phone = $postData['phone'] ?? '';
    $text = $postData['text'] ?? ($postData['message'] ?? '');
    $customerId = $postData['customer_id'] ?? null;
    $mediaUrl = $postData['media_url'] ?? ($postData['mediaUrl'] ?? null);
    $mediaUrls = $postData['media_urls'] ?? ($postData['mediaUrls'] ?? null);
    $mediaData = $postData['media_data'] ?? ($postData['mediaData'] ?? null);
    $mediaDataList = $postData['media_data_list'] ?? ($postData['mediaDataList'] ?? null);
    if (!empty($mediaData) && empty($mediaUrl)) {
        $mediaUrl = $mediaData;
    }
    $resolvedList = extractMediaUrlsList(!empty($mediaUrls) ? $mediaUrls : $mediaUrl);
    if (empty($resolvedList) && !empty($mediaDataList)) {
        $resolvedList = extractMediaUrlsList($mediaDataList);
    }
    $isMultiPhoto = count($resolvedList) > 1;
    if ($isMultiPhoto && empty($mediaUrl)) {
        $mediaUrl = json_encode($resolvedList);
    }
    $mediaType = $postData['type'] ?? ((!empty($mediaUrl) || $isMultiPhoto) ? 'image' : null);

    if (count($resolvedList) > 30) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Maximum 30 images can be sent at once."]);
        exit;
    }
    if (empty($phone) && empty($postData['jid'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Phone or JID is required"]);
        exit;
    }
    if (empty($text) && empty($mediaUrl) && empty($mediaData) && empty($resolvedList)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Text or media is required"]);
        exit;
    }
    if (empty($text) && (!empty($mediaUrl) || !empty($mediaData) || !empty($resolvedList))) {
        $text = ($mediaType === 'audio' || (is_string($mediaUrl) && strpos($mediaUrl, 'voice') !== false)) ? '🎤 Voice Note' : ($isMultiPhoto ? ('[Photo Album (' . count($resolvedList) . ' photos)]') : '[Photo Attachment]');
    }

    $rawBase64Media = (!empty($mediaUrl) && is_string($mediaUrl) && strpos($mediaUrl, 'data:') === 0) ? $mediaUrl : (!empty($mediaData) ? $mediaData : null);
    if ($isMultiPhoto) {
        $mediaUrl = json_encode($resolvedList);
    }
    saveBase64MediaIfPresent($mediaUrl, $mediaType);

    // Build absolute URL(s) for the bridge if relative
    $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $envHost = parse_url(defined('PHP_API_BASE') ? PHP_API_BASE : (defined('APP_URL') ? APP_URL : 'http://localhost:8000'), PHP_URL_HOST);
    $envPort = parse_url(defined('PHP_API_BASE') ? PHP_API_BASE : (defined('APP_URL') ? APP_URL : 'http://localhost:8000'), PHP_URL_PORT);
    $defaultHost = $envHost ? ($envPort ? "{$envHost}:{$envPort}" : $envHost) : 'localhost:8000';
    $host = $_SERVER['HTTP_HOST'] ?? $defaultHost;
    $bridgeMediaUrl = $rawBase64Media ?: $mediaUrl;
    if (!empty($bridgeMediaUrl) && is_string($bridgeMediaUrl) && strpos($bridgeMediaUrl, '[') !== 0 && strpos($bridgeMediaUrl, 'http') !== 0 && strpos($bridgeMediaUrl, 'data:') !== 0) {
        $bridgeMediaUrl = $scheme . '://' . $host . '/' . ltrim($bridgeMediaUrl, '/');
    }
    $bridgeMediaUrls = null;
    if ($isMultiPhoto) {
        // Always prefer non-empty uploaded HTTP URLs from mediaUrls/mediaUrl; never drop slots due to null entries in mediaDataList
        $baseBridgeList = !empty($resolvedList) ? $resolvedList : extractMediaUrlsList($mediaUrl);
        $fallbackList = is_array($mediaDataList) ? $mediaDataList : [];
        $bridgeMediaUrls = [];
        foreach ($baseBridgeList as $idx => $bu) {
            $chosen = (is_string($bu) && trim($bu) !== '') ? trim($bu) : ((isset($fallbackList[$idx]) && is_string($fallbackList[$idx]) && trim($fallbackList[$idx]) !== '') ? trim($fallbackList[$idx]) : '');
            if ($chosen === '') continue;
            if (strpos($chosen, 'http') !== 0 && strpos($chosen, 'data:') !== 0) {
                $chosen = $scheme . '://' . $host . '/' . ltrim($chosen, '/');
            }
            $bridgeMediaUrls[] = $chosen;
        }
    }

    // Sanitize phone and JID
    $phoneInfo = cleanWhatsAppPhone($phone ?: ($postData['jid'] ?? ''));
    $cleanBridgePhone = !empty($phoneInfo['digits']) ? $phoneInfo['digits'] : $phone;
    $rawJid = $postData['jid'] ?? null;
    $cleanBridgeJid = $rawJid;
    if (!empty($cleanBridgeJid) && strpos($cleanBridgeJid, ':') !== false) {
        $parts = explode(':', $cleanBridgeJid);
        $cleanBridgeJid = $parts[0] . (strpos($parts[1], '@') !== false ? ('@' . explode('@', $parts[1])[1]) : '@s.whatsapp.net');
    }
    // Preserve @lid JIDs when known; only synthesize @s.whatsapp.net when JID is empty
    $digitsClean = preg_replace('/[^0-9]/', '', (string)$cleanBridgePhone);
    if (strlen($digitsClean) === 10) {
        $digitsClean = '91' . $digitsClean;
    }
    if (strlen($digitsClean) >= 11 && empty($cleanBridgeJid)) {
        $cleanBridgeJid = $digitsClean . '@s.whatsapp.net';
    }
    $sendAccSlot = (!empty($postData['accountId']) && $postData['accountId'] !== 'all') ? $postData['accountId'] : 'account_1';
    if (empty($sendAccSlot) || strlen(preg_replace('/[^0-9]/', '', $sendAccSlot)) >= 10) {
        $sendAccSlot = 'account_1';
    }

    // Call Node.js Baileys Bridge (dynamic timeout for multi-photo albums up to 30 photos)
    $sendTimeoutSec = $isMultiPhoto ? max(60, min(240, count($resolvedList) * 5)) : 25;
    $bRes = curlBridgePost('/api/send', [
        'phone' => $cleanBridgePhone, 
        'text' => $text,
        'jid' => $cleanBridgeJid,
        'accountId' => $sendAccSlot,
        'message_uid' => $postData['message_uid'] ?? ($postData['id'] ?? null),
        'temp_client_id' => $postData['temp_client_id'] ?? null,
        'mediaUrl' => $bridgeMediaUrl,
        'media_url' => $bridgeMediaUrl,
        'mediaUrls' => $bridgeMediaUrls,
        'media_urls' => $bridgeMediaUrls,
        'mediaData' => $rawBase64Media,
        'media_data' => $rawBase64Media,
        'mediaDataList' => $mediaDataList
    ], $sendTimeoutSec);
    $response = $bRes['response'];
    $httpCode = $bRes['http_code'];
    $decRes = json_decode($response, true);
    $isBridgeSuccess = ($response && $httpCode >= 200 && $httpCode < 300 && $decRes && ($decRes['status'] ?? '') === 'success');

    // ONLY persist/update message in MySQL if bridge succeeded, or update status if message_uid is passed
    $msgUid = $postData['message_uid'] ?? ($postData['id'] ?? null);
    $effectiveCustId = $customerId;
    if ($pdo) {
        try {
            $clean10 = !empty($phone) ? substr(preg_replace('/[^0-9]/', '', $phone), -10) : '';
            if (!empty($clean10)) {
                $foundId = false;
                try {
                    $cStmt = $pdo->prepare("SELECT `id` FROM `customers` WHERE `id` = ? OR `phone10` = ? LIMIT 1");
                    $cStmt->execute([$effectiveCustId ?: '', $clean10]);
                    $foundId = $cStmt->fetchColumn();
                } catch (Exception $ePh10) {
                    $cStmt = $pdo->prepare("SELECT `id` FROM `customers` WHERE `id` = ? OR REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
                    $cStmt->execute([$effectiveCustId ?: '', "%$clean10", "%$clean10"]);
                    $foundId = $cStmt->fetchColumn();
                }
                if (!$foundId) {
                    $cFb = $pdo->prepare("SELECT `id` FROM `customers` WHERE REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
                    $cFb->execute(["%$clean10"]);
                    $foundId = $cFb->fetchColumn();
                }
                if ($foundId) {
                    $effectiveCustId = $foundId;
                }
            }
            if (!empty($effectiveCustId)) {
                $accSlot = $sendAccSlot;
                $deliveryStatus = $isBridgeSuccess ? 'SENT' : (($httpCode === 0) ? 'UNKNOWN' : 'FAILED');
                $staffSenderName = !empty($_SESSION['user']['name']) ? $_SESSION['user']['name'] : (!empty($postData['sender_name']) ? $postData['sender_name'] : 'Staff');

                // Ensure WhatsApp key columns exist (runtime DDL guard skips on normal hot-path requests)
                if (shouldRunRuntimeDDL()) {
                    foreach (['whatsapp_msg_id' => 'VARCHAR(128) NULL', 'whatsapp_key_json' => 'TEXT NULL', 'remote_jid' => 'VARCHAR(150) NULL'] as $col => $def) {
                        if (!$pdo->query("SHOW COLUMNS FROM `messages` LIKE '$col'")->fetch()) {
                            $pdo->exec("ALTER TABLE `messages` ADD COLUMN `$col` $def");
                        }
                    }
                }

                $waKey = $decRes['whatsapp_key'] ?? ($decRes['key'] ?? ($decRes['data']['key'] ?? null));
                $rawWaId = $decRes['whatsapp_msg_id'] ?? ($decRes['message_id'] ?? (is_array($waKey) ? ($waKey['id'] ?? null) : null));
                $isRealWaId = !empty($rawWaId) && !preg_match('/^\d{13}$/', (string)$rawWaId) && strpos((string)$rawWaId, 'wamid_') !== 0 && strpos((string)$rawWaId, 'msg_') !== 0;
                $waMsgId = $isRealWaId ? (string)$rawWaId : null;
                $waKeyJson = (is_array($waKey) && $isRealWaId) ? json_encode($waKey) : null;
                $remoteJid = $decRes['remote_jid'] ?? ($decRes['jid'] ?? $cleanBridgeJid);
                $permanentUid = $msgUid ?: ('msg_out_' . bin2hex(random_bytes(8)));

                // Check if already persisted by record_outbound_message (match message_uid OR temp_client_id) to PREVENT duplicate rows!
                $existingMsgId = null;
                $sendTempClientId = trim((string)($postData['temp_client_id'] ?? ($msgUid ?: '')));
                if (!empty($msgUid) || !empty($sendTempClientId)) {
                    $checkStmt = $pdo->prepare("SELECT `id`, `message_uid` FROM `messages` WHERE `message_uid` = ? OR (`temp_client_id` IS NOT NULL AND `temp_client_id` != '' AND `temp_client_id` = ?) ORDER BY `id` DESC LIMIT 1");
                    $checkStmt->execute([$msgUid ?: $sendTempClientId, $sendTempClientId ?: $msgUid]);
                    $foundExisting = $checkStmt->fetch(PDO::FETCH_ASSOC);
                    $existingMsgId = $foundExisting ? (int)$foundExisting['id'] : null;
                    if ($foundExisting && !empty($foundExisting['message_uid'])) {
                        $permanentUid = $foundExisting['message_uid'];
                    }
                    if (shouldRunRuntimeDDL()) {
                        foreach (['whatsapp_msg_id' => 'VARCHAR(128) NULL', 'whatsapp_key_json' => 'TEXT NULL', 'remote_jid' => 'VARCHAR(150) NULL', 'temp_client_id' => 'VARCHAR(100) NULL'] as $col => $def) {
                            if (!$pdo->query("SHOW COLUMNS FROM `messages` LIKE '$col'")->fetch()) {
                                $pdo->exec("ALTER TABLE `messages` ADD COLUMN `$col` $def");
                            }
                        }
                    }
                }

                if ($existingMsgId) {
                    $pdo->prepare("
                        UPDATE `messages`
                        SET `status` = CASE
                                WHEN UPPER(COALESCE(`status`, '')) = 'PLAYED' THEN `status`
                                WHEN UPPER(COALESCE(`status`, '')) = 'READ' AND UPPER(?) != 'PLAYED' THEN `status`
                                WHEN UPPER(COALESCE(`status`, '')) = 'DELIVERED' AND UPPER(?) NOT IN ('READ', 'PLAYED') THEN `status`
                                WHEN UPPER(COALESCE(`status`, '')) = 'SENT' AND UPPER(?) IN ('SENDING', 'UNKNOWN') THEN `status`
                                ELSE ?
                            END,
                            `whatsapp_msg_id` = COALESCE(?, `whatsapp_msg_id`),
                            `whatsapp_key_json` = COALESCE(?, `whatsapp_key_json`),
                            `remote_jid` = COALESCE(?, `remote_jid`),
                            `media_url` = COALESCE(?, `media_url`),
                            `media_type` = COALESCE(?, `media_type`)
                        WHERE `id` = ?
                    ")->execute([$deliveryStatus, $deliveryStatus, $deliveryStatus, $deliveryStatus, $waMsgId, $waKeyJson, $remoteJid, $mediaUrl, $mediaType, $existingMsgId]);
                    $savedMysqlId = (int)$existingMsgId;
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO `messages` (
                            `message_uid`, `whatsapp_msg_id`, `whatsapp_key_json`, `remote_jid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `sender_jid`,
                            `direction`, `text`, `message_text`, `media_type`, `media_url`,
                            `account_id`, `is_bot`, `source`, `time_str`, `timestamp_epoch`, `status`
                        ) VALUES (?, ?, ?, ?, ?, 'staff', ?, ?, ?, 'outbound', ?, ?, ?, ?, ?, 0, 'CRM_OUTBOUND', ?, ?, ?)
                    ");
                    $stmt->execute([
                        $permanentUid,
                        $waMsgId,
                        $waKeyJson,
                        $remoteJid,
                        $effectiveCustId,
                        $staffSenderName,
                        $phone,
                        $postData['jid'] ?? null,
                        $text,
                        $text,
                        $mediaType,
                        $mediaUrl,
                        $accSlot,
                        date("h:i A"),
                        time(),
                        $deliveryStatus
                    ]);
                    $savedMysqlId = (int)$pdo->lastInsertId();
                }

                if ($isBridgeSuccess) {
                    // Update query & customer last message
                    $pdo->prepare("UPDATE `queries` SET `last_message` = ? WHERE `customer_id` = ?")->execute([$text, $effectiveCustId]);
                    $pdo->prepare("UPDATE `customers` SET `last_message` = ?, `last_message_at` = NOW() WHERE `id` = ?")->execute([$text, $effectiveCustId]);
                }
            }
        } catch (Exception $e) {
            error_log("Error saving outbound message: " . $e->getMessage());
        }
    }

    if ($isBridgeSuccess) {
        $outPayload = is_array($decRes) ? $decRes : ['status' => 'success'];
        $outPayload['id'] = $savedMysqlId ?? null;
        $outPayload['mysql_id'] = $savedMysqlId ?? null;
        $outPayload['message_uid'] = $permanentUid ?? ($msgUid ?: null);
        $outPayload['temp_client_id'] = $postData['temp_client_id'] ?? ($msgUid ?: null);
        $outPayload['whatsapp_msg_id'] = $waMsgId ?? null;
        $outPayload['remote_jid'] = $remoteJid ?? null;
        echo json_encode($outPayload);
        exit;
    } elseif ($response && $httpCode >= 200 && $httpCode < 300) {
        http_response_code($httpCode ?: 400);
        echo json_encode([
            "status" => "error",
            "message" => $decRes['message'] ?? "WhatsApp bridge rejected delivery",
            "http_code" => $httpCode,
            "bridge_response" => $decRes
        ]);
        exit;
    } else {
        $bridgeErrMsg = is_array($decRes) && !empty($decRes['message']) ? $decRes['message'] : ($bRes['error'] ?? '');
        http_response_code(($httpCode >= 400 && $httpCode < 600) ? $httpCode : 502);
        echo json_encode([
            "status" => "error",
            "message" => $bridgeErrMsg ? "Bridge HTTP {$httpCode}: {$bridgeErrMsg}" : ("WhatsApp Bridge unreachable at " . getEffectiveBridgeUrl() . ". Message could not be sent to WhatsApp."),
            "http_code" => $httpCode,
            "curl_error" => $bRes['error'] ?? ''
        ]);
        exit;
    }
    exit;
}

// =========================================================================
// 4.1 RECORD OUTBOUND MESSAGE (Ensures sent messages are 100% persistent in MySQL)
// =========================================================================
if ($action === 'record_outbound_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $payload = json_decode($input, true) ?: [];

    $phone = trim($payload['phone'] ?? '');
    $text = trim($payload['text'] ?? ($payload['message'] ?? ''));
    $customerId = $payload['customer_id'] ?? null;
    $mediaUrl = $payload['media_url'] ?? ($payload['mediaUrl'] ?? null);
    $mediaUrls = $payload['media_urls'] ?? ($payload['mediaUrls'] ?? null);
    if (!empty($mediaUrls)) {
        $mList = extractMediaUrlsList($mediaUrls);
        if (count($mList) > 1) {
            $mediaUrl = json_encode($mList);
        } elseif (count($mList) === 1 && empty($mediaUrl)) {
            $mediaUrl = $mList[0];
        }
    }
    $mediaType = $payload['type'] ?? ($mediaUrl ? 'image' : null);
    $rawIncomingUid = trim((string)($payload['message_uid'] ?? ($payload['id'] ?? '')));
    $tempClientId = trim((string)($payload['temp_client_id'] ?? (preg_match('/^\d{13}$/', $rawIncomingUid) ? $rawIncomingUid : '')));
    $msgUid = ($rawIncomingUid !== '' && !preg_match('/^\d{13}$/', $rawIncomingUid) && strpos($rawIncomingUid, 'tmp_') !== 0)
        ? $rawIncomingUid
        : ('msg_out_' . bin2hex(random_bytes(8)));
    $rawWaId = $payload['whatsapp_msg_id'] ?? null;
    $isRealWaId = !empty($rawWaId) && !preg_match('/^\d{13}$/', (string)$rawWaId) && strpos((string)$rawWaId, 'wamid_') !== 0 && strpos((string)$rawWaId, 'msg_') !== 0;
    $waMsgId = $isRealWaId ? (string)$rawWaId : null;
    $waKeyObj = $payload['whatsapp_key'] ?? null;
    $waKeyJson = (is_array($waKeyObj) && $isRealWaId) ? json_encode($waKeyObj) : (!empty($payload['whatsapp_key_json']) && $isRealWaId ? (string)$payload['whatsapp_key_json'] : null);
    $remoteJid = $payload['remote_jid'] ?? ($payload['jid'] ?? null);
    $accSlot = (!empty($payload['accountId']) && $payload['accountId'] !== 'all') ? $payload['accountId'] : 'account_1';
    if (empty($accSlot) || strlen(preg_replace('/[^0-9]/', '', $accSlot)) >= 10) {
        $accSlot = 'account_1';
    }
    $senderName = !empty($_SESSION['user']['name']) ? $_SESSION['user']['name'] : ($payload['sender_name'] ?? 'Staff');
    $recipientName = trim($payload['recipient_name'] ?? ($payload['customer_name'] ?? ''));
    $jid = trim($payload['jid'] ?? '');
    $lid = trim($payload['lid'] ?? '');

    // Deeply resolve real phone number FIRST; only fall back to Privacy LID when no real phone exists
    $rawCandidate = '';
    $phoneDigitsChk = preg_replace('/[^0-9]/', '', (string)$phone);
    if (!empty($phone) && strpos((string)$phone, '@lid') === false && strlen($phoneDigitsChk) >= 10 && strlen($phoneDigitsChk) <= 13) {
        $rawCandidate = $phone;
    } elseif (!empty($jid) && strpos($jid, '@s.whatsapp.net') !== false) {
        $rawCandidate = $jid;
    } elseif (!empty($phone)) {
        $rawCandidate = $phone;
    } elseif (!empty($lid)) {
        $rawCandidate = $lid;
    } else {
        $rawCandidate = $jid;
    }
    $phoneInfo = cleanWhatsAppPhone($rawCandidate);
    $phone = $phoneInfo['formatted'];
    $clean10 = $phoneInfo['clean10'];

    // Guard against account slot labels or staff/admin sender labels becoming recipient name
    if (preg_match('/^(WhatsApp Business|Primary Line|Primary WhatsApp|Line \d|account_\d|Super Admin|WhatsApp Mobile|Admin Phone|Staff)/i', $recipientName) || stripos($recipientName, 'WhatsApp Mobile') !== false) {
        $recipientName = '';
    }

    // Universal Base64 decoding for outbound images & voice notes
    saveBase64MediaIfPresent($mediaUrl, $mediaType);
    if (!empty($mediaUrl) && empty($mediaType)) {
        $mediaType = (is_string($mediaUrl) && (strpos($mediaUrl, 'voice') !== false || strpos($mediaUrl, '.ogg') !== false || strpos($mediaUrl, '.mp3') !== false)) ? 'audio' : 'image';
    }
    $savedMediaList = extractMediaUrlsList($mediaUrl);

    if (empty($text) && !empty($mediaUrl)) {
        $text = ($mediaType === 'audio') ? '🎙️ Voice Message' : (count($savedMediaList) > 1 ? ('[Photo Album (' . count($savedMediaList) . ' photos)]') : '[Photo Attachment]');
    }

    $effectiveCustId = $customerId;
    if ($pdo && (!empty($phone) || !empty($effectiveCustId))) {
        try {
            if (!empty($clean10)) {
                $foundCust = false;
                try {
                    $cStmt = $pdo->prepare("SELECT `id`, `name` FROM `customers` WHERE `id` = ? OR `phone10` = ? LIMIT 1");
                    $cStmt->execute([$effectiveCustId ?: '', $clean10]);
                    $foundCust = $cStmt->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $ePh10Out) {
                    $cStmt = $pdo->prepare("SELECT `id`, `name` FROM `customers` WHERE `id` = ? OR REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
                    $cStmt->execute([$effectiveCustId ?: '', "%$clean10", "%$clean10"]);
                    $foundCust = $cStmt->fetch(PDO::FETCH_ASSOC);
                }
                if (!$foundCust) {
                    $cFbOut = $pdo->prepare("SELECT `id`, `name` FROM `customers` WHERE REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
                    $cFbOut->execute(["%$clean10"]);
                    $foundCust = $cFbOut->fetch(PDO::FETCH_ASSOC);
                }
                if ($foundCust) {
                    $effectiveCustId = $foundCust['id'];
                    // Auto-sync real contact name if currently generic or placeholder
                    if (!empty($recipientName) && (empty($foundCust['name']) || $foundCust['name'] === 'Customer' || strpos($foundCust['name'], 'Customer (') === 0)) {
                        $pdo->prepare("UPDATE `customers` SET `name` = ? WHERE `id` = ?")->execute([$recipientName, $effectiveCustId]);
                        $pdo->prepare("UPDATE `queries` SET `customer_name` = ? WHERE `customer_id` = ?")->execute([$recipientName, $effectiveCustId]);
                    }
                }
            }
            // CRITICAL: Internal company business numbers MUST NEVER be created as customers or queries!
            $isCompanyLine = false;
            try {
                $activeBizNums = $pdo->query("SELECT `phone_number` FROM `whatsapp_accounts` WHERE `status` = 'CONNECTED' AND `phone_number` != 'Awaiting Link'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                foreach ($activeBizNums as $bp) {
                    $cBp = preg_replace('/[^0-9]/', '', $bp);
                    if (strlen($cBp) >= 10 && !empty($clean10) && str_ends_with($clean10, substr($cBp, -10))) {
                        $isCompanyLine = true;
                        break;
                    }
                }
            } catch (Exception $eBizChk) {}

            if (!$isCompanyLine && empty($effectiveCustId) && !empty($clean10)) {
                $effectiveCustId = 'cust_' . $clean10;
                $initialName = !empty($recipientName) ? $recipientName : ('Customer (' . substr($clean10, -4) . ')');
                try {
                    $pdo->prepare("INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `customer_type`, `avatar`, `account_id`) VALUES (?, ?, ?, ?, ?, 'Live WhatsApp Lead', 'CU', ?)")
                        ->execute([$effectiveCustId, 'CUST-' . date('Y') . '-' . rand(100, 999), $initialName, $phone, $phone, $accSlot]);
                } catch (Exception $eCustIns) {
                    try {
                        $pdo->prepare("INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `customer_type`, `avatar`) VALUES (?, ?, ?, ?, ?, 'Live WhatsApp Lead', 'CU')")
                            ->execute([$effectiveCustId, 'CUST-' . date('Y') . '-' . rand(100, 999), $initialName, $phone, $phone]);
                    } catch (Exception $eCustIns2) {}
                }

                try {
                    $pdo->prepare("INSERT INTO `queries` (`id`, `customer_id`, `customer_name`, `customer_phone`, `last_message`, `status`, `account_id`, `account_slot`, `created_at`) VALUES (?, ?, ?, ?, ?, 'OPEN', ?, ?, NOW()) ON DUPLICATE KEY UPDATE `last_message` = VALUES(`last_message`)")
                        ->execute(['qry_' . $clean10, $effectiveCustId, $initialName, $phone, $text, $accSlot, $accSlot]);
                } catch (Exception $eQIns) {
                    try {
                        $pdo->prepare("INSERT INTO `queries` (`id`, `customer_id`, `assigned_to`, `status`, `last_message`, `created_at`) VALUES (?, ?, 'UNASSIGNED', 'OPEN', ?, NOW()) ON DUPLICATE KEY UPDATE `last_message` = VALUES(`last_message`)")
                            ->execute(['qry_' . $clean10, $effectiveCustId, $text]);
                    } catch (Exception $eQIns2) {}
                }
            }

            // Consolidate any duplicate placeholder customer created under this LID
            if (!empty($lid)) {
                mergeLidPlaceholderCustomer($pdo, $effectiveCustId, $lid);
            }
            if (!empty($jid) && (strpos($jid, '@lid') !== false || strlen(preg_replace('/[^0-9]/', '', $jid)) >= 14)) {
                mergeLidPlaceholderCustomer($pdo, $effectiveCustId, $jid);
            }

            if (!empty($effectiveCustId)) {
                if (shouldRunRuntimeDDL()) {
                    foreach (['whatsapp_msg_id' => 'VARCHAR(128) NULL', 'whatsapp_key_json' => 'TEXT NULL', 'remote_jid' => 'VARCHAR(150) NULL', 'temp_client_id' => 'VARCHAR(100) NULL'] as $col => $def) {
                        if (!$pdo->query("SHOW COLUMNS FROM `messages` LIKE '$col'")->fetch()) {
                            $pdo->exec("ALTER TABLE `messages` ADD COLUMN `$col` $def");
                        }
                    }
                }
                $existingRow = null;
                try {
                    $checkStmt = $pdo->prepare("SELECT `id`, `message_uid` FROM `messages` WHERE `message_uid` = ? OR (`temp_client_id` IS NOT NULL AND `temp_client_id` != '' AND `temp_client_id` = ?) ORDER BY `id` DESC LIMIT 1");
                    $checkStmt->execute([$msgUid, $tempClientId ?: $msgUid]);
                    $existingRow = $checkStmt->fetch(PDO::FETCH_ASSOC);
                } catch (Exception $eChkCol) {
                    $checkStmt = $pdo->prepare("SELECT `id`, `message_uid` FROM `messages` WHERE `message_uid` = ? ORDER BY `id` DESC LIMIT 1");
                    $checkStmt->execute([$msgUid]);
                    $existingRow = $checkStmt->fetch(PDO::FETCH_ASSOC);
                }
                $existingMsgId = $existingRow ? (int)$existingRow['id'] : null;
                if ($existingRow && !empty($existingRow['message_uid'])) {
                    $msgUid = $existingRow['message_uid'];
                }

                $outStatus = !empty($payload['status']) ? $payload['status'] : 'SENDING';

                if (!$existingMsgId) {
                    try {
                        $stmt = $pdo->prepare("
                            INSERT INTO `messages` (
                                `message_uid`, `temp_client_id`, `whatsapp_msg_id`, `whatsapp_key_json`, `remote_jid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `sender_jid`,
                                `direction`, `text`, `message_text`, `media_type`, `media_url`,
                                `account_id`, `is_bot`, `source`, `time_str`, `timestamp_epoch`, `status`
                            ) VALUES (?, ?, ?, ?, ?, ?, 'staff', ?, ?, ?, 'outbound', ?, ?, ?, ?, ?, 0, 'CRM_OUTBOUND', ?, ?, ?)
                        ");
                        $stmt->execute([
                            $msgUid,
                            $tempClientId ?: null,
                            $waMsgId,
                            $waKeyJson,
                            $remoteJid,
                            $effectiveCustId,
                            $senderName,
                            $phone,
                            $payload['jid'] ?? null,
                            $text,
                            $text,
                            $mediaType,
                            $mediaUrl,
                            $accSlot,
                            date("h:i A"),
                            time(),
                            $outStatus
                        ]);
                        $savedMysqlId = (int)$pdo->lastInsertId();
                    } catch (Exception $eRecFull) {
                        error_log("record_outbound_message full INSERT failed, using fallback: " . $eRecFull->getMessage());
                        $stmt = $pdo->prepare("
                            INSERT INTO `messages` (
                                `message_uid`, `whatsapp_msg_id`, `remote_jid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `sender_jid`,
                                `direction`, `text`, `message_text`, `media_type`, `media_url`,
                                `account_id`, `is_bot`, `source`, `time_str`, `timestamp_epoch`, `status`
                            ) VALUES (?, ?, ?, ?, 'staff', ?, ?, ?, 'outbound', ?, ?, ?, ?, ?, 0, 'CRM_OUTBOUND', ?, ?, ?)
                        ");
                        $stmt->execute([
                            $msgUid, $waMsgId, $remoteJid, $effectiveCustId, $senderName, $phone, $payload['jid'] ?? null,
                            $text, $text, $mediaType, $mediaUrl, $accSlot, date("h:i A"), time(), $outStatus
                        ]);
                        $savedMysqlId = (int)$pdo->lastInsertId();
                    }
                } else {
                    $pdo->prepare("
                        UPDATE `messages`
                        SET `status` = CASE
                                WHEN UPPER(COALESCE(`status`, '')) = 'PLAYED' THEN `status`
                                WHEN UPPER(COALESCE(`status`, '')) = 'READ' AND UPPER(?) != 'PLAYED' THEN `status`
                                WHEN UPPER(COALESCE(`status`, '')) = 'DELIVERED' AND UPPER(?) NOT IN ('READ', 'PLAYED') THEN `status`
                                WHEN UPPER(COALESCE(`status`, '')) = 'SENT' AND UPPER(?) IN ('SENDING', 'UNKNOWN') THEN `status`
                                ELSE ?
                            END,
                            `whatsapp_msg_id` = COALESCE(?, `whatsapp_msg_id`),
                            `whatsapp_key_json` = COALESCE(?, `whatsapp_key_json`),
                            `remote_jid` = COALESCE(?, `remote_jid`),
                            `media_url` = COALESCE(?, `media_url`),
                            `media_type` = COALESCE(?, `media_type`)
                        WHERE `id` = ?
                    ")->execute([$outStatus, $outStatus, $outStatus, $outStatus, $waMsgId, $waKeyJson, $remoteJid, $mediaUrl, $mediaType, $existingMsgId]);
                    $savedMysqlId = (int)$existingMsgId;
                }

                // Update customer & query last message (DB-only; legacy live_messages_queue.json append removed)
                $pdo->prepare("UPDATE `customers` SET `last_message` = ?, `last_message_at` = NOW() WHERE `id` = ?")->execute([$text, $effectiveCustId]);
                $pdo->prepare("UPDATE `queries` SET `last_message` = ? WHERE `customer_id` = ?")->execute([$text, $effectiveCustId]);
            }
        } catch (Exception $e) {
            error_log("Error in record_outbound_message: " . $e->getMessage());
        }
    }

    echo json_encode([
        "status" => "success",
        "id" => $savedMysqlId ?? null,
        "mysql_id" => $savedMysqlId ?? null,
        "message_uid" => $msgUid,
        "temp_client_id" => $tempClientId ?: null,
        "whatsapp_msg_id" => $waMsgId,
        "remote_jid" => $remoteJid,
        "customer_id" => $effectiveCustId ?? null
    ]);
    exit;
}

// 4.2 UPDATE OUTBOUND MESSAGE STATUS (Marks message DELIVERED or FAILED based on Baileys receipt)
if ($action === 'delete_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_SESSION['user']['id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Authentication required']);
        exit;
    }
    $data = json_decode(file_get_contents('php://input'), true) ?: $_POST;
    $custId = trim((string)($data['customer_id'] ?? $data['id'] ?? ''));
    if ($custId === '') {
        echo json_encode(['status' => 'error', 'message' => 'customer_id is required']);
        exit;
    }
    try {
        if ($pdo) {
            $pdo->prepare("DELETE FROM `messages` WHERE `customer_id` = ?")->execute([$custId]);
            $pdo->prepare("DELETE FROM `queries` WHERE `customer_id` = ?")->execute([$custId]);
            $pdo->prepare("DELETE FROM `customers` WHERE `id` = ?")->execute([$custId]);
        }
        echo json_encode(['status' => 'success', 'message' => 'Customer deleted', 'customer_id' => $custId]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

// Duplicate update_message_status handler removed; consolidated into the primary authenticated monotonic handler above.

// =========================================================================
// 5. INBOUND WHATSAPP MESSAGE INGESTION & REALTIME SYNC QUEUE
// =========================================================================
if ($action === 'receive_message' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $payload = json_decode($input, true);

    if (empty($payload)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid payload"]);
        exit;
    }

    $senderPhone = $payload['sender_phone'] ?? '';
    $senderName = $payload['sender_name'] ?? 'WhatsApp Customer';
    $messageText = $payload['message_text'] ?? ($payload['text'] ?? '');
    $type = $payload['type'] ?? 'text';
    $mediaUrl = $payload['media_url'] ?? null;
    $duration = $payload['duration'] ?? null;
    $timestampEpoch = $payload['timestamp_epoch'] ?? time();
    $receivedAt = $payload['received_at'] ?? date("h:i A");
    $senderJid = $payload['sender_jid'] ?? '';
    $lid = $payload['lid'] ?? '';

    // Priority Resolution: Prioritize genuine phone numbers; never let an unmapped Privacy LID override a real phone number
    $rawSenderDigits = preg_replace('/[^0-9]/', '', $senderPhone);
    $isRealIndianPhone = (strlen($rawSenderDigits) >= 10 && strlen($rawSenderDigits) <= 13 && preg_match('/^(?:91)?[6-9]\d{9}$/', $rawSenderDigits));
    $isRealIntlPhone = (!str_contains($senderPhone, '@lid') && !str_contains($senderJid, '@lid') && strlen($rawSenderDigits) >= 11 && strlen($rawSenderDigits) <= 13 && preg_match('/^(?:94|60|65|971|966|974|965|968|973|44|1|61|64|49|33)/', $rawSenderDigits));
    $hasRealSenderPhone = (!empty($senderPhone) && !str_contains($senderPhone, '@lid') && ($isRealIndianPhone || $isRealIntlPhone));

    $rawJidDigits = preg_replace('/[^0-9]/', '', $senderJid);
    $isRealIndianJid = (strlen($rawJidDigits) >= 10 && strlen($rawJidDigits) <= 13 && preg_match('/^(?:91)?[6-9]\d{9}$/', $rawJidDigits));
    $isRealIntlJid = (!str_contains($senderJid, '@lid') && strlen($rawJidDigits) >= 11 && strlen($rawJidDigits) <= 13 && preg_match('/^(?:94|60|65|971|966|974|965|968|973|44|1|61|64|49|33)/', $rawJidDigits));
    $hasRealSenderJid = (!empty($senderJid) && !str_contains($senderJid, '@lid') && ($isRealIndianJid || $isRealIntlJid));

    if ($hasRealSenderPhone) {
        $targetPhone = $senderPhone;
    } elseif ($hasRealSenderJid) {
        $targetPhone = $senderJid;
    } elseif (!empty($lid)) {
        $resolved = resolveLidPhone($lid);
        $targetPhone = (!empty($resolved) && $resolved !== $lid) ? $resolved : '';
    } elseif (str_contains($senderJid, '@lid')) {
        // Unmapped 12-15 digit Privacy LID JID: resolve if mapped, NEVER save as a fake +phone number
        $lidOnly = preg_replace('/[^0-9]/', '', explode('@', $senderJid)[0]);
        $resolved = !empty($lidOnly) ? resolveLidPhone($lidOnly) : '';
        $targetPhone = (!empty($resolved) && $resolved !== $lidOnly) ? $resolved : '';
        if (empty($lid) && !empty($lidOnly)) {
            $lid = $lidOnly;
        }
    } else {
        $targetPhone = $senderPhone ?: $senderJid;
    }

    // Deeply resolve Privacy LID and sanitize phone number (strips :0 and device artifacts)
    $phoneInfo = cleanWhatsAppPhone($targetPhone);
    $senderPhone = $phoneInfo['formatted'];
    $clean10 = $phoneInfo['clean10'];
    if ($pdo && !empty($clean10) && (!empty($lid) || str_contains($senderJid, '@lid'))) {
        $lidToSave = !empty($lid) ? $lid : explode('@', $senderJid)[0];
        saveLidMappingToDb($pdo, $lidToSave, $clean10, $payload['account_id'] ?? null);
    }
    // Never treat an unmapped 12-15 digit LID (not starting with 91[6-9]) as a real Indian phone number
    if (!empty($clean10) && (str_contains($senderJid, '@lid') || !empty($lid)) && !preg_match('/^[6-9]\d{9}$/', $clean10)) {
        $clean10 = '';
        $senderPhone = '';
    }

    // Guard against internal WhatsApp Business line labels becoming customer names
    $isLineLabel = preg_match('/^(WhatsApp Business|Primary Line|Primary WhatsApp|Line \d|account_\d)/i', $senderName);
    if ($isLineLabel || empty($senderName) || $senderName === 'WhatsApp Customer') {
        if (!empty($clean10) && preg_match('/^[6-9]\d{9}$/', $clean10)) {
            $senderName = 'Customer (' . substr($clean10, -4) . ')';
        } else {
            $senderName = 'WhatsApp Customer';
        }
    }

    $msgUid = $payload['id'] ?? ("msg_" . uniqid());
    $msgEntry = [
        "id" => $msgUid,
        "message_uid" => $msgUid,
        "sender_name" => $senderName,
        "sender_phone" => $senderPhone,
        "sender_jid" => $payload['sender_jid'] ?? null,
        "message_text" => $messageText,
        "type" => $type,
        "media_url" => $mediaUrl,
        "album_parent_id" => $payload['album_parent_id'] ?? null,
        "duration" => $duration,
        "account_id" => $payload['account_id'] ?? 'account_1',
        "received_on_number" => $payload['received_on_number'] ?? '',
        "priority" => $payload['priority'] ?? 'HIGH',
        "assigned_to" => null,
        "source" => 'REAL_WHATSAPP_LIVE',
        "timestamp_epoch" => (int)$timestampEpoch,
        "received_at" => $receivedAt
    ];

    // Universal resilient media decoding (Images & Audio Voice Notes)
    saveBase64MediaIfPresent($mediaUrl, $type);
    $msgEntry['media_url'] = $mediaUrl;

    // Append to live queue file (capped to last 50 items for ultra-fast polling)
    $queue = [];
    if (file_exists($messagesFile)) {
        $rawQueue = file_get_contents($messagesFile);
        $queue = json_decode($rawQueue, true) ?: [];
    }
    $queue[] = $msgEntry;
    if (count($queue) > 50) {
        $queue = array_slice($queue, -50);
    }
    atomicWriteJson($messagesFile, $queue);

    // Also persist in MySQL if database connection available
    if ($pdo) {
        $cleanPhone = preg_replace('/[^0-9]/', '', $senderPhone);
        $clean10 = !empty($clean10) ? $clean10 : substr($cleanPhone, -10);
        $inboundAccountId = trim((string)($payload['account_id'] ?? 'account_1'));
        if ($inboundAccountId === '') $inboundAccountId = 'account_1';
        $hasValidClean10 = (strlen($clean10) >= 7);
        $canonicalCustId = $hasValidClean10 ? ('cust_' . $clean10) : ('cust_' . substr(uniqid(), -6));
        // Default to canonical cust_{phone10} so one customer never splits across account_1 / account_2
        $custId = $canonicalCustId;
        $altAccountCustId = ($inboundAccountId !== 'account_1' && $hasValidClean10)
            ? ('cust_' . $clean10 . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $inboundAccountId))
            : $canonicalCustId;
        $matchedCustIds = [];

        // 1. Check or insert customer profile (unified across accounts so existing staff owner is ALWAYS preserved)
        $isCompanySender = false;
        try {
            $activeBizNums = $pdo->query("SELECT `phone_number` FROM `whatsapp_accounts` WHERE `status` = 'CONNECTED' AND `phone_number` != 'Awaiting Link'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            foreach ($activeBizNums as $bp) {
                $cBp = preg_replace('/[^0-9]/', '', $bp);
                if (strlen($cBp) >= 10 && !empty($clean10) && str_ends_with($clean10, substr($cBp, -10))) {
                    $isCompanySender = true;
                    break;
                }
            }
        } catch (Exception $eBizChk2) {}

        $existingCustOwner = 'UNASSIGNED';
        if (!$isCompanySender) {
            try {
                // Single unified lookup across accounts (prevents _account_2 duplicates and avoids LIKE '%' when phone is empty)
                $existingCustRows = [];
                if ($hasValidClean10) {
                    try {
                        $checkCust = $pdo->prepare("
                            SELECT `id`, `name`, `phone`, `account_id`, `assigned_to`
                            FROM `customers`
                            WHERE `id` = ? OR `id` = ? OR `phone10` = ?
                            ORDER BY
                                (CASE WHEN `id` = ? THEN 0 WHEN `id` = ? THEN 1 ELSE 2 END),
                                (CASE WHEN `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' THEN 0 ELSE 1 END)
                            LIMIT 5
                        ");
                        $checkCust->execute([$canonicalCustId, $altAccountCustId, $clean10, $canonicalCustId, $altAccountCustId]);
                        $existingCustRows = $checkCust->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    } catch (Exception $ePh10In) {
                        $existingCustRows = [];
                    }
                    if (empty($existingCustRows)) {
                        $checkCust = $pdo->prepare("
                            SELECT `id`, `name`, `phone`, `account_id`, `assigned_to`
                            FROM `customers`
                            WHERE `id` = ?
                               OR `id` = ?
                               OR (REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', ''), ')', '') LIKE ?
                                   OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', ''), ')', '') LIKE ?)
                            ORDER BY
                                (CASE WHEN `id` = ? THEN 0 WHEN `id` = ? THEN 1 ELSE 2 END),
                                (CASE WHEN `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' THEN 0 ELSE 1 END)
                            LIMIT 5
                        ");
                        $checkCust->execute([$canonicalCustId, $altAccountCustId, "%$clean10", "%$clean10", $canonicalCustId, $altAccountCustId]);
                        $existingCustRows = $checkCust->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    }
                } else {
                    $rawLidDigits = preg_replace('/[^0-9]/', '', (string)($lid ?: $senderJid));
                    if (strlen($rawLidDigits) >= 10) {
                        // First check if this @lid is already linked to a real customer via jid or prior message history
                        $lidJidExact = !empty($senderJid) ? $senderJid : ($rawLidDigits . '@lid');
                        try {
                            $jidCustStmt = $pdo->prepare("
                                SELECT `id`, `name`, `phone`, `account_id`, `assigned_to`
                                FROM `customers`
                                WHERE `jid` = ? OR `jid` LIKE ?
                                ORDER BY (CASE WHEN `id` REGEXP '^cust_[6-9][0-9]{9}$' THEN 0 ELSE 1 END),
                                         (CASE WHEN `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' THEN 0 ELSE 1 END)
                                LIMIT 5
                            ");
                            $jidCustStmt->execute([$lidJidExact, $rawLidDigits . '@%']);
                            $existingCustRows = $jidCustStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                        } catch (Exception $eJidCust) {
                            $existingCustRows = [];
                        }
                        if (empty($existingCustRows)) {
                            try {
                                $msgLidStmt = $pdo->prepare("
                                    SELECT c.`id`, c.`name`, c.`phone`, c.`account_id`, c.`assigned_to`
                                    FROM `messages` m
                                    INNER JOIN `customers` c ON c.`id` = m.`customer_id`
                                    WHERE (m.`sender_jid` = ? OR m.`sender_jid` LIKE ?)
                                      AND c.`id` REGEXP '^cust_[6-9][0-9]{9}$'
                                    ORDER BY m.`id` DESC
                                    LIMIT 5
                                ");
                                $msgLidStmt->execute([$lidJidExact, $rawLidDigits . '@%']);
                                $existingCustRows = $msgLidStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                            } catch (Exception $eMsgLid) {}
                        }
                        if (empty($existingCustRows)) {
                            $checkCust = $pdo->prepare("
                                SELECT `id`, `name`, `phone`, `account_id`, `assigned_to`
                                FROM `customers`
                                WHERE `id` = ? OR `id` = ?
                                ORDER BY (CASE WHEN `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' THEN 0 ELSE 1 END)
                                LIMIT 5
                            ");
                            $checkCust->execute(['cust_' . $rawLidDigits, 'cust_' . substr($rawLidDigits, -10)]);
                            $existingCustRows = $checkCust->fetchAll(PDO::FETCH_ASSOC) ?: [];
                        }
                        if (empty($existingCustRows)) {
                            $custId = 'cust_' . $rawLidDigits;
                        }
                    }
                }

                $existingCust = !empty($existingCustRows) ? $existingCustRows[0] : null;
                foreach ($existingCustRows as $rCust) {
                    $matchedCustIds[] = $rCust['id'];
                    if (isUnassignedValue($existingCustOwner) && !isUnassignedValue($rCust['assigned_to'] ?? '')) {
                        $existingCustOwner = trim((string)$rCust['assigned_to']);
                    }
                }

                // Also check if any matched duplicate already has an assigned query owner
                if (isUnassignedValue($existingCustOwner) && !empty($matchedCustIds)) {
                    $phM = implode(',', array_fill(0, count($matchedCustIds), '?'));
                    $qOwnStmt = $pdo->prepare("SELECT `assigned_to` FROM `queries` WHERE `customer_id` IN ($phM) AND `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' LIMIT 1");
                    $qOwnStmt->execute($matchedCustIds);
                    $qOwn = $qOwnStmt->fetchColumn();
                    if (!isUnassignedValue($qOwn)) {
                        $existingCustOwner = trim((string)$qOwn);
                    }
                }

                if (!$existingCust) {
                    try {
                        $pdo->prepare("
                            INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `address`, `city`, `customer_type`, `tags`, `account_id`, `assigned_to`, `avatar`)
                            VALUES (?, ?, ?, ?, ?, 'WhatsApp Customer', 'Online', 'New WhatsApp Customer', '[\"Live Inbound\"]', ?, 'UNASSIGNED', ?)
                        ")->execute([
                            $custId,
                            'CUST-' . date('Y') . '-' . rand(1000, 999999),
                            $senderName,
                            $senderPhone,
                            $senderPhone,
                            $inboundAccountId,
                            strtoupper(substr($senderName, 0, 2))
                        ]);
                    } catch (Exception $eCustFull) {
                        $pdo->prepare("
                            INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `customer_type`)
                            VALUES (?, ?, ?, ?, ?, 'New WhatsApp Customer')
                        ")->execute([
                            $custId,
                            'CUST-' . date('Y') . '-' . rand(1000, 999999),
                            $senderName,
                            $senderPhone,
                            $senderPhone
                        ]);
                    }
                } else {
                    $custId = $existingCust['id'];
                    // Heal any unassigned duplicate customer rows sharing this phone to keep the owner consistent
                    if (!isUnassignedValue($existingCustOwner) && !empty($matchedCustIds)) {
                        try {
                            $phM = implode(',', array_fill(0, count($matchedCustIds), '?'));
                            $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` IN ($phM) AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                                ->execute(array_merge([$existingCustOwner], $matchedCustIds));
                        } catch (Exception $eSyncDupC) {}
                    }
                    $custNeedUpdate = false;
                    $updatedCustName = $existingCust['name'];
                    $updatedCustPhone = $existingCust['phone'];
                    $existingNameTrim = trim((string)($existingCust['name'] ?? ''));
                    $isExistingGenericName = ($existingNameTrim === '' || preg_match('/^(Customer|WhatsApp Customer|Customer \(\d+\)|Customer \d+|WhatsApp Business|Primary Line|Primary WhatsApp|Line \d|account_\d)/i', $existingNameTrim));
                    $isIncomingRealName = (!empty($senderName) && !preg_match('/^(Customer|WhatsApp Customer|Customer \(\d+\)|Customer \d+|WhatsApp Business|Primary Line|Primary WhatsApp|Line \d|account_\d)/i', trim($senderName)));
                    if ($isExistingGenericName && $isIncomingRealName) {
                        $updatedCustName = $senderName;
                        $custNeedUpdate = true;
                    }
                    if (!empty($senderPhone) && (empty($existingCust['phone']) || strlen(preg_replace('/[^0-9]/', '', $existingCust['phone'])) >= 14)) {
                        $updatedCustPhone = $senderPhone;
                        $custNeedUpdate = true;
                    }
                    if ($custNeedUpdate) {
                        try {
                            $pdo->prepare("UPDATE `customers` SET `name` = ?, `phone` = ?, `whatsapp` = ? WHERE `id` = ?")
                                ->execute([$updatedCustName, $updatedCustPhone, $updatedCustPhone, $custId]);
                            $pdo->prepare("UPDATE `queries` SET `customer_name` = ?, `customer_phone` = COALESCE(NULLIF(?, ''), `customer_phone`) WHERE `customer_id` = ?")
                                ->execute([$updatedCustName, $updatedCustPhone, $custId]);
                        } catch (Exception $eUpdC) {
                            error_log('[receive_message] customer/query name sync failed: ' . $eUpdC->getMessage());
                        }
                    }
                }
            } catch (Exception $eCustMaster) {
                error_log('[receive_message] customer lookup/create failed: ' . $eCustMaster->getMessage());
            }

            // Consolidate any duplicate placeholder customer created under this LID
            try {
                if (!empty($lid)) {
                    mergeLidPlaceholderCustomer($pdo, $custId, $lid);
                }
                if (!empty($senderJid) && (strpos($senderJid, '@lid') !== false || strlen(preg_replace('/[^0-9]/', '', $senderJid)) >= 14)) {
                    mergeLidPlaceholderCustomer($pdo, $custId, $senderJid);
                }
            } catch (Exception $eLid) {
                error_log('[receive_message] LID merge failed: ' . $eLid->getMessage());
            }
        }

        $isBot = (!empty($payload['is_outbound']) || ($payload['sender_name'] ?? '') === 'Bot (Auto-Reply)' || ($payload['source'] ?? '') === 'AUTOREPLY_BOT') ? 1 : 0;
        $direction = $isBot ? 'outbound' : 'inbound';
        $sender = $isBot ? 'bot' : 'customer';

        // 2. Check if this message already exists in database (strict deduplication to prevent unread count increment on duplicate requests)
        $isBrandNewMessage = false;
        try {
            $msgCheck = $pdo->prepare("SELECT `id` FROM `messages` WHERE `message_uid` = ? LIMIT 1");
            $msgCheck->execute([$msgUid]);
            if (!$msgCheck->fetch()) {
                $isBrandNewMessage = true;
            }
        } catch (Exception $eMsgEx) {
            $isBrandNewMessage = true;
        }

        // Ensure quoted_message_id and quoted_message_data columns exist (safe auto-migration)
        $quotedMsgId = $payload['quoted_message_id'] ?? null;
        $quotedMsgData = !empty($payload['quoted_message_data'])
            ? (is_string($payload['quoted_message_data']) ? $payload['quoted_message_data'] : json_encode($payload['quoted_message_data']))
            : null;
        if (($quotedMsgId || $quotedMsgData) && shouldRunRuntimeDDL()) {
            try {
                $pdo->exec("ALTER TABLE `messages` ADD COLUMN IF NOT EXISTS `quoted_message_id` VARCHAR(100) NULL AFTER `media_url`");
                $pdo->exec("ALTER TABLE `messages` ADD COLUMN IF NOT EXISTS `quoted_message_data` TEXT NULL AFTER `quoted_message_id`");
            } catch (Exception $eCol) {}
        }

        // Deduplicate outbound fromMe echoes against recent send_message rows (account-scoped, monotonic status)
        $echoAccId = trim((string)($payload['account_id'] ?? 'account_1'));
        if ($direction === 'outbound' && !empty($custId)) {
            $dupStmt = $pdo->prepare("SELECT id FROM `messages` WHERE `customer_id` = ? AND `account_id` = ? AND `direction` = 'outbound' AND (`whatsapp_msg_id` IS NULL OR `whatsapp_msg_id` = '') AND ABS(COALESCE(`timestamp_epoch`, 0) - ?) <= 15 ORDER BY id DESC LIMIT 1");
            $dupStmt->execute([$custId, $echoAccId, (int)$timestampEpoch]);
            $existingOutId = $dupStmt->fetchColumn();
            if ($existingOutId) {
                $pdo->prepare("
                    UPDATE `messages`
                    SET `whatsapp_msg_id` = ?,
                        `status` = CASE
                            WHEN UPPER(COALESCE(`status`, '')) IN ('DELIVERED', 'READ', 'PLAYED') THEN `status`
                            ELSE 'SENT'
                        END
                    WHERE `id` = ?
                ")->execute([$msgUid, $existingOutId]);
                echo json_encode(['status' => 'success', 'deduplicated' => true, 'message_id' => $existingOutId]);
                exit;
            }
        }

        // Insert message (Deduplicated with UNIQUE message_uid, all values stored!)
        $initialEchoStatus = ($direction === 'outbound') ? 'SENT' : 'DELIVERED';
        $messageSavedOk = false;
        try {
            $pdo->prepare("
                INSERT INTO `messages` (
                    `message_uid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `sender_jid`,
                    `direction`, `text`, `message_text`, `media_type`, `media_url`, `quoted_message_id`, `quoted_message_data`, `audio_duration`,
                    `account_id`, `received_on_number`, `is_bot`, `rule_name`, `rule_id`, `source`,
                    `time_str`, `timestamp_epoch`, `status`
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                    `sender_name` = IF(VALUES(`sender_name`) IS NOT NULL, VALUES(`sender_name`), `sender_name`),
                    `account_id` = IF(VALUES(`account_id`) IS NOT NULL, VALUES(`account_id`), `account_id`),
                    `is_bot` = VALUES(`is_bot`),
                    `direction` = VALUES(`direction`),
                    `media_url` = IF(VALUES(`media_url`) IS NOT NULL, VALUES(`media_url`), `media_url`),
                    `quoted_message_id` = IF(VALUES(`quoted_message_id`) IS NOT NULL, VALUES(`quoted_message_id`), `quoted_message_id`),
                    `quoted_message_data` = IF(VALUES(`quoted_message_data`) IS NOT NULL, VALUES(`quoted_message_data`), `quoted_message_data`),
                    `text` = IF(VALUES(`text` ) IS NOT NULL, VALUES(`text`), `text`),
                    `message_text` = IF(VALUES(`message_text`) IS NOT NULL, VALUES(`message_text`), `message_text`)
            ")->execute([
                $msgUid, $custId, $sender, $senderName, $senderPhone, $payload['sender_jid'] ?? null,
                $direction, $messageText, $messageText, $type, $mediaUrl, $quotedMsgId, $quotedMsgData, $duration,
                $echoAccId, $payload['received_on_number'] ?? null,
                $isBot, $payload['rule_name'] ?? null, $payload['rule_id'] ?? null, $payload['source'] ?? 'REAL_WHATSAPP_LIVE',
                $receivedAt, (int)$timestampEpoch, $initialEchoStatus
            ]);
            $messageSavedOk = true;
        } catch (Exception $eMsgFull) {
            error_log("receive_message full INSERT failed (uid={$msgUid}, cust={$custId}): " . $eMsgFull->getMessage());
            try {
                $pdo->prepare("
                    INSERT INTO `messages` (`message_uid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `sender_jid`, `direction`, `text`, `message_text`, `media_type`, `media_url`, `account_id`, `time_str`, `timestamp_epoch`, `status`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE `text` = VALUES(`text`), `message_text` = VALUES(`message_text`), `media_url` = IF(VALUES(`media_url`) IS NOT NULL, VALUES(`media_url`), `media_url`)
                ")->execute([$msgUid, $custId, $sender, $senderName, $senderPhone, $payload['sender_jid'] ?? null, $direction, $messageText, $messageText, $type, $mediaUrl, $echoAccId, $receivedAt, (int)$timestampEpoch, $initialEchoStatus]);
                $messageSavedOk = true;
            } catch (Exception $eMsgMid) {
                error_log("receive_message mid INSERT failed (uid={$msgUid}, cust={$custId}): " . $eMsgMid->getMessage());
                try {
                    $pdo->prepare("
                        INSERT INTO `messages` (`message_uid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `direction`, `text`, `message_text`, `status`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE `text` = VALUES(`text`)
                    ")->execute([$msgUid, $custId, $sender, $senderName, $senderPhone, $direction, $messageText, $messageText, $initialEchoStatus]);
                    $messageSavedOk = true;
                } catch (Exception $eMsgSimple) {
                    error_log("receive_message ALL INSERT attempts failed (uid={$msgUid}, cust={$custId}): " . $eMsgSimple->getMessage());
                }
            }
        }
        if (!$messageSavedOk) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => "Failed to persist inbound message in MySQL", "message_uid" => $msgUid]);
            exit;
        }

        // 3. Update customer last_message and account_id
        try {
            $pdo->prepare("UPDATE `customers` SET `last_message` = ?, `last_message_at` = NOW() WHERE `id` = ?")
                ->execute([$messageText, $custId]);
        } catch (Exception $eCustMsg) {}
        try {
            $pdo->prepare("UPDATE `customers` SET `account_id` = ? WHERE `id` = ? AND (`account_id` IS NULL OR `account_id` = '')")
                ->execute([$payload['account_id'] ?? 'account_1', $custId]);
        } catch (Exception $eCustAcc) {}

        // 4. Update or insert query, preserving authoritative customer owner or running server-side Auto-Assign
        $existingStaff = !isUnassignedValue($existingCustOwner ?? '') ? $existingCustOwner : 'UNASSIGNED';
        $targetQid = null;
        try {
            $checkQ = $pdo->prepare("
                SELECT `id`, `unread_count`, `assigned_to`, `status`
                FROM `queries`
                WHERE `customer_id` = ?
                ORDER BY (CASE WHEN `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' THEN 0 ELSE 1 END), `created_at` DESC
                LIMIT 1
            ");
            $checkQ->execute([$custId]);
            $existingQ = $checkQ->fetch();

            if ($existingQ) {
                $targetQid = $existingQ['id'];
                // ONLY increment unread_count if this is a brand-new genuine inbound message!
                $newUnread = (int)($existingQ['unread_count'] ?? 0);
                if ($isBrandNewMessage && !$isBot && $direction === 'inbound') {
                    $newUnread += 1;
                }
                // Authoritative owner: preserve existing customer owner first, then existing query owner
                if (isUnassignedValue($existingStaff) && !isUnassignedValue($existingQ['assigned_to'] ?? '')) {
                    $existingStaff = $existingQ['assigned_to'];
                }
                $curQStatus = strtoupper(trim((string)($existingQ['status'] ?? '')));
                $preservedStatuses = ['CONVERTED', 'FOLLOW_UP', 'PENDING', 'PAYMENT_PENDING', 'RESOLVED', 'DND', 'CLOSED'];
                if (in_array($curQStatus, $preservedStatuses, true)) {
                    $newStatus = $curQStatus;
                } else {
                    $newStatus = !isUnassignedValue($existingStaff) ? 'IN_PROGRESS' : 'NEW';
                }
                try {
                    $pdo->prepare("
                        UPDATE `queries` 
                        SET `unread_count` = ?, `last_message` = ?, `status` = ?, `assigned_to` = ?,
                            `customer_name` = COALESCE(NULLIF(?, ''), `customer_name`),
                            `customer_phone` = COALESCE(NULLIF(?, ''), `customer_phone`),
                            `account_id` = COALESCE(NULLIF(?, ''), `account_id`)
                        WHERE `id` = ?
                    ")->execute([$newUnread, $messageText, $newStatus, $existingStaff, $senderName, $senderPhone, $inboundAccountId, $existingQ['id']]);
                    // Keep any duplicate unassigned query rows for this customer/phone aligned with the authoritative owner
                    if (!isUnassignedValue($existingStaff)) {
                        $syncQIds = !empty($matchedCustIds) ? $matchedCustIds : [$custId];
                        $phQ = implode(',', array_fill(0, count($syncQIds), '?'));
                        $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`, '')) IN ('', 'NEW', 'OPEN'), 'IN_PROGRESS', `status`) WHERE `customer_id` IN ($phQ) AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                            ->execute(array_merge([$existingStaff], $syncQIds));
                    }
                } catch (Exception $eQUpdFull) {
                    $pdo->prepare("UPDATE `queries` SET `last_message` = ? WHERE `id` = ?")
                        ->execute([$messageText, $existingQ['id']]);
                }
            } else {
                $newQid = 'Q-' . date('Y') . '-' . rand(100000, 999999);
                $targetQid = $newQid;
                $initialUnread = ($isBrandNewMessage && !$isBot && $direction === 'inbound') ? 1 : 0;
                $initStatus = !isUnassignedValue($existingStaff) ? 'ASSIGNED' : 'NEW';
                try {
                    $pdo->prepare("
                        INSERT INTO `queries` (`id`, `customer_id`, `customer_name`, `customer_phone`, `account_id`, `assigned_to`, `status`, `priority`, `query_text`, `unread_count`, `last_message`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'HIGH', ?, ?, ?, NOW())
                    ")->execute([
                        $newQid, 
                        $custId, 
                        $senderName, 
                        $senderPhone, 
                        $inboundAccountId,
                        $existingStaff,
                        $initStatus,
                        $messageText, 
                        $initialUnread,
                        $messageText
                    ]);
                } catch (Exception $eQInsFull) {
                    $pdo->prepare("
                        INSERT INTO `queries` (`id`, `customer_id`, `assigned_to`, `status`, `priority`, `query_text`, `unread_count`, `last_message`, `created_at`)
                        VALUES (?, ?, ?, ?, 'HIGH', ?, ?, ?, NOW())
                    ")->execute([$newQid, $custId, $existingStaff, $initStatus, $messageText, $initialUnread, $messageText]);
                }
            }

            // Server-Side Auto-Assign on genuine new inbound message (DISABLED)
            if (false && $isBrandNewMessage && !$isBot && $direction === 'inbound' && isUnassignedValue($existingStaff)) {
                $aaCfg = getAutoAssignSettings($pdo);
                if (!empty($aaCfg['enabled'])) {
                    $gotLock = (int)$pdo->query("SELECT COALESCE(GET_LOCK('grm_auto_assign_lock', 2), 0)")->fetchColumn();
                    if ($gotLock) {
                        try {
                            $bestStaff = pickLeastLoadedEligibleStaff($pdo, (int)$aaCfg['low_threshold']);
                            if ($bestStaff !== null) {
                                $aaRes = assignCustomerAtomically(
                                    $pdo,
                                    $custId,
                                    $targetQid,
                                    $inboundAccountId,
                                    $bestStaff,
                                    'AUTO_INBOUND',
                                    'Server-side auto-assign on inbound message',
                                    'system',
                                    true
                                );
                                if (!empty($aaRes['owner'])) {
                                    $existingStaff = $aaRes['owner'];
                                }
                            }
                        } finally {
                            @$pdo->query("SELECT RELEASE_LOCK('grm_auto_assign_lock')");
                        }
                    }
                }
            }
        } catch (Exception $eQMaster) {}

        // 5. Atomic Multi-Staff Unread Tracking in chat_read_status (STRICTLY ONLY FOR BRAND NEW INBOUND MESSAGES)
        if ($isBrandNewMessage && !$isBot && $direction === 'inbound') {
            try {
                // A. Super Admin always gets incremented unread count
                $pdo->prepare("
                    INSERT INTO `chat_read_status` (`user_id`, `customer_id`, `unread_count`, `updated_at`)
                    VALUES ('admin', ?, 1, NOW())
                    ON DUPLICATE KEY UPDATE `unread_count` = `unread_count` + 1, `updated_at` = NOW()
                ")->execute([$custId]);

                // B. If query or customer is assigned to a specific staff member, increment their unread count too
                $assignedTarget = $payload['assigned_to'] ?? ($existingStaff ?? null);
                if (empty($assignedTarget) || $assignedTarget === 'UNASSIGNED') {
                    $cAssignedStmt = $pdo->prepare("SELECT `assigned_to` FROM `customers` WHERE `id` = ? LIMIT 1");
                    $cAssignedStmt->execute([$custId]);
                    $assignedTarget = $cAssignedStmt->fetchColumn();
                }
                if (!empty($assignedTarget) && $assignedTarget !== 'UNASSIGNED' && $assignedTarget !== 'admin') {
                    $uStmt = $pdo->prepare("SELECT `id` FROM `users` WHERE `id` = ? OR LOWER(`username`) = LOWER(?) OR LOWER(`name`) = LOWER(?) LIMIT 1");
                    $uStmt->execute([$assignedTarget, $assignedTarget, $assignedTarget]);
                    $staffUserId = $uStmt->fetchColumn() ?: $assignedTarget;
                    if (!empty($staffUserId) && $staffUserId !== 'admin') {
                        $pdo->prepare("
                            INSERT INTO `chat_read_status` (`user_id`, `customer_id`, `unread_count`, `updated_at`)
                            VALUES (?, ?, 1, NOW())
                            ON DUPLICATE KEY UPDATE `unread_count` = `unread_count` + 1, `updated_at` = NOW()
                        ")->execute([$staffUserId, $custId]);
                    }
                }
            } catch (Exception $eCRS) {}
        }
        $msgEntry['customer_id'] = $custId;
        $msgEntry['assigned_to'] = !isUnassignedValue($existingStaff ?? '') ? $existingStaff : null;
        $msgEntry['direction'] = $direction;
        $msgEntry['is_outbound'] = ($direction === 'outbound');
        $msgEntry['sender'] = $sender;
        $msgEntry['status'] = $initialEchoStatus;

        // Publish immediately to indexed MySQL realtime outbox so sse.php fallback delivers in <250ms
        if ($isBrandNewMessage && function_exists('publishRealtimeEvent')) {
            publishRealtimeEvent($pdo, 'new_message', $msgEntry);
        }
    }

    echo json_encode(["status" => "success", "message" => "Message stored in queue and database", "entry" => $msgEntry]);
    exit;
}

if ($action === 'mark_customer_read') {
    $cid = $_POST['customer_id'] ?? ($_GET['customer_id'] ?? '');
    $phone = $_POST['phone'] ?? ($_GET['phone'] ?? '');
    $source = $_POST['source'] ?? ($_GET['source'] ?? '');
    $userId = $_POST['user_id'] ?? ($_GET['user_id'] ?? ($_SESSION['user']['id'] ?? ($_SERVER['HTTP_X_USER_ID'] ?? 'admin')));
    if (empty($userId)) {
        $userId = 'admin';
    }
    $clean10 = substr(preg_replace('/[^0-9]/', '', $phone), -10);
    if ($pdo && (!empty($cid) || !empty($clean10))) {
        try {
            // Resolve canonical customer id
            if (!empty($clean10)) {
                $cStmt = $pdo->prepare("SELECT `id` FROM `customers` WHERE `id` = ? OR RIGHT(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), 10) = ? LIMIT 1");
                $cStmt->execute([$cid ?: 'NOMATCH', $clean10]);
                $foundCid = $cStmt->fetchColumn();
                if ($foundCid) {
                    $cid = $foundCid;
                }
            }

            if (!empty($cid) && !empty($userId)) {
                // Strictly mark as read for THIS specific user in chat_read_status
                $pdo->prepare("
                    INSERT INTO `chat_read_status` (`user_id`, `customer_id`, `unread_count`, `last_read_at`, `updated_at`)
                    VALUES (?, ?, 0, NOW(), NOW())
                    ON DUPLICATE KEY UPDATE `unread_count` = 0, `last_read_at` = NOW(), `updated_at` = NOW()
                ")->execute([$userId, $cid]);

                // If read event originated directly from WhatsApp Business phone, update all recipients for this customer
                if ($source === 'whatsapp_phone' || $userId === 'all') {
                    $pdo->prepare("UPDATE `chat_read_status` SET `unread_count` = 0, `last_read_at` = NOW(), `updated_at` = NOW() WHERE `customer_id` = ?")->execute([$cid]);
                }

                // Also update legacy counters
                $pdo->prepare("UPDATE `customers` SET `unread_count` = 0 WHERE `id` = ?")->execute([$cid]);
                $pdo->prepare("UPDATE `queries` SET `unread_count` = 0 WHERE `customer_id` = ?")->execute([$cid]);

                // Broadcast read status across connected sockets
                try {
                    curlBridgePost('/api/calls/event', [
                        'event' => 'chat:read_status',
                        'data' => [
                            'customer_id' => $cid,
                            'user_id' => $userId,
                            'source' => $source ?: 'crm',
                            'unread_count' => 0
                        ]
                    ], 2);
                } catch (Exception $eBrdg) {}
            }
        } catch (Exception $e) {}
    }
    echo json_encode(["status" => "success", "customer_id" => $cid, "user_id" => $userId]);
    exit;
}

if ($action === 'get_unread_counts') {
    $userId = $_GET['user_id'] ?? ($_SESSION['user']['id'] ?? ($_SERVER['HTTP_X_USER_ID'] ?? 'admin'));
    $unreadMap = [];
    if ($pdo && !empty($userId)) {
        try {
            $stmt = $pdo->prepare("SELECT `customer_id`, `unread_count` FROM `chat_read_status` WHERE `user_id` = ?");
            $stmt->execute([$userId]);
            $unreadMap = $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        } catch (Exception $e) {}
    }
    echo json_encode(["status" => "success", "user_id" => $userId, "unread_counts" => $unreadMap]);
    exit;
}

if ($action === 'get_customer_messages') {
    $cid = $_GET['customer_id'] ?? '';
    if (empty($cid) && !empty($_GET['phone'])) {
        $cPhone = preg_replace('/[^0-9]/', '', $_GET['phone']);
        $cStmt = $pdo->prepare("SELECT id FROM customers WHERE REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
        $cStmt->execute(['%' . substr($cPhone, -10), '%' . substr($cPhone, -10)]);
        $cid = $cStmt->fetchColumn() ?: '';
    }
    $msgs = [];
    if ($pdo && !empty($cid)) {
        $phone10 = '';
        $cStmt = $pdo->prepare("SELECT `phone`, `whatsapp` FROM `customers` WHERE `id` = ? LIMIT 1");
        $cStmt->execute([$cid]);
        $cRow = $cStmt->fetch(PDO::FETCH_ASSOC);
        if ($cRow) {
            $rawP = preg_replace('/[^0-9]/', '', ($cRow['phone'] ?: $cRow['whatsapp']));
            if (strlen($rawP) >= 7) {
                $phone10 = substr($rawP, -10);
            }
        }
        if (empty($phone10)) {
            $rawP = preg_replace('/[^0-9]/', '', $cid);
            if (strlen($rawP) >= 7) {
                $phone10 = substr($rawP, -10);
            }
        }
        if (empty($phone10)) {
            $qStmt = $pdo->prepare("SELECT `customer_phone` FROM `queries` WHERE `customer_id` = ? OR `id` = ? LIMIT 1");
            $qStmt->execute([$cid, $cid]);
            $qPhone = $qStmt->fetchColumn();
            if ($qPhone) {
                $rawP = preg_replace('/[^0-9]/', '', $qPhone);
                if (strlen($rawP) >= 7) {
                    $phone10 = substr($rawP, -10);
                }
            }
        }

        // Auto-consolidate any Privacy LID placeholder messages into this customer
        $mappedLid = null;
        $sharedLidFile = __DIR__ . '/lid_mappings.json';
        if (file_exists($sharedLidFile)) {
            try {
                $lidMap = json_decode(file_get_contents($sharedLidFile), true) ?: [];
                if (!empty($phone10)) {
                    foreach ($lidMap as $lk => $lv) {
                        $c1 = preg_replace('/[^0-9]/', '', (string)$lk);
                        $c2 = preg_replace('/[^0-9]/', '', (string)$lv);
                        if (strlen($c1) >= 14 && (substr($c2, -10) === $phone10)) {
                            $mappedLid = $c1;
                            break;
                        }
                    }
                }
            } catch (Exception $e) {}
        }
        if (!empty($mappedLid)) {
            mergeLidPlaceholderCustomer($pdo, $cid, $mappedLid);
        }

        if (!empty($phone10)) {
            $stmt = $pdo->prepare("
                SELECT * FROM (
                    SELECT * FROM `messages` 
                    WHERE `customer_id` = :cid 
                       OR `customer_id` LIKE :cidLike
                       OR REPLACE(REPLACE(REPLACE(REPLACE(`sender_phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE :phoneLike
                    ORDER BY `id` DESC LIMIT 300
                ) sub ORDER BY `id` ASC
            ");
            $stmt->execute([
                'cid' => $cid,
                'cidLike' => "%$phone10%",
                'phoneLike' => "%$phone10%"
            ]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM (SELECT * FROM `messages` WHERE `customer_id` = ? ORDER BY `id` DESC LIMIT 200) sub ORDER BY `id` ASC");
            $stmt->execute([$cid]);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $msgs[] = [
                'id' => (string)($r['message_uid'] ?: $r['id']),
                'message_uid' => (string)($r['message_uid'] ?: $r['id']),
                'whatsapp_msg_id' => $r['whatsapp_msg_id'] ?? null,
                'temp_client_id' => $r['temp_client_id'] ?? null,
                'remote_jid' => $r['remote_jid'] ?? null,
                'db_id' => (int)$r['id'],
                'sender' => $r['sender'],
                'sender_name' => $r['sender_name'] ?? ($r['sender'] === 'bot' ? 'Bot (Auto-Reply)' : ($r['sender'] === 'staff' ? 'Super Admin' : 'Customer')),
                'sender_phone' => $r['sender_phone'] ?? '',
                'sender_jid' => $r['sender_jid'] ?? '',
                'direction' => $r['direction'] ?? ($r['sender'] === 'customer' ? 'inbound' : 'outbound'),
                'isBot' => (bool)($r['is_bot'] ?? ($r['sender'] === 'bot')),
                'is_bot' => (int)($r['is_bot'] ?? ($r['sender'] === 'bot' ? 1 : 0)),
                'account_id' => $r['account_id'] ?? 'account_1',
                'accountId' => $r['account_id'] ?? 'account_1',
                'received_on_number' => $r['received_on_number'] ?? '',
                'rule_name' => $r['rule_name'] ?? null,
                'source' => $r['source'] ?? 'REAL_WHATSAPP_LIVE',
                'text' => $r['text'],
                'message_text' => $r['message_text'] ?: $r['text'],
                'type' => $r['media_type'] ?: 'text',
                'media_type' => $r['media_type'],
                'mediaType' => $r['media_type'],
                'media_url' => $r['media_url'],
                'mediaUrl' => $r['media_url'],
                'quoted_message_id' => $r['quoted_message_id'] ?? null,
                'quoted_message_data' => !empty($r['quoted_message_data']) ? (json_decode($r['quoted_message_data'], true) ?: $r['quoted_message_data']) : null,
                'media_urls' => (count($rList = extractMediaUrlsList($r['media_url'])) > 1) ? $rList : null,
                'duration' => (float)($r['audio_duration'] ?: 8),
                'audioDuration' => (float)($r['audio_duration'] ?: 8),
                'time' => $r['time_str'],
                'timestamp_epoch' => (int)($r['timestamp_epoch'] ?? strtotime($r['created_at'])),
                'status' => $r['status'] ?: (($r['direction'] ?? ($r['sender'] === 'customer' ? 'inbound' : 'outbound')) === 'outbound' ? 'SENDING' : 'DELIVERED'),
                'created_at' => $r['created_at']
            ];
        }
    }
    echo json_encode(['status' => 'success', 'messages' => $msgs]);
    exit;
}

// Dedicated Sync Action: Import any un-synced messages from live_messages_queue.json into DB
if ($action === 'sync_inbox_queue_to_db') {
    $synced = 0;
    if ($pdo && file_exists($messagesFile)) {
        try {
            $queue = json_decode(file_get_contents($messagesFile), true) ?: [];
            $insStmt = $pdo->prepare("
                INSERT INTO `messages` (
                    `message_uid`, `customer_id`, `sender`, `sender_name`, `sender_phone`, `sender_jid`,
                    `direction`, `text`, `message_text`, `media_type`, `media_url`, `audio_duration`,
                    `account_id`, `received_on_number`, `is_bot`, `rule_name`, `rule_id`, `source`,
                    `time_str`, `timestamp_epoch`, `status`
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'DELIVERED')
                ON DUPLICATE KEY UPDATE 
                    `sender_name` = IF(VALUES(`sender_name`) IS NOT NULL, VALUES(`sender_name`), `sender_name`),
                    `account_id` = IF(VALUES(`account_id`) IS NOT NULL, VALUES(`account_id`), `account_id`),
                    `is_bot` = VALUES(`is_bot`),
                    `direction` = VALUES(`direction`),
                    `media_url` = IF(VALUES(`media_url`) IS NOT NULL, VALUES(`media_url`), `media_url`)
            ");
            foreach ($queue as $qItem) {
                $uid = $qItem['message_uid'] ?? ($qItem['id'] ?? null);
                if (!$uid) continue;
                $sp = $qItem['sender_phone'] ?? '';
                $clean10 = substr(preg_replace('/[^0-9]/', '', $sp), -10);
                $cId = $qItem['customer_id'] ?? ('cust_' . ($clean10 ?: substr(uniqid(), -6)));
                if (!empty($clean10)) {
                    $cStmt = $pdo->prepare("SELECT `id` FROM `customers` WHERE `id` = ? OR REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? LIMIT 1");
                    $cStmt->execute([$cId, "%$clean10"]);
                    $foundC = $cStmt->fetchColumn();
                    if ($foundC) $cId = $foundC;
                }
                $isB = (!empty($qItem['is_outbound']) || ($qItem['sender_name'] ?? '') === 'Bot (Auto-Reply)' || ($qItem['source'] ?? '') === 'AUTOREPLY_BOT') ? 1 : 0;
                $isStaff = (($qItem['sender'] ?? '') === 'staff' || !empty($qItem['is_outbound']) || ($qItem['direction'] ?? '') === 'outbound' || strpos(($qItem['sender_name'] ?? ''), 'Admin') !== false);
                $sender = $isB ? 'bot' : ($isStaff ? 'staff' : 'customer');
                $direction = ($isB || $isStaff) ? 'outbound' : 'inbound';
                $txt = $qItem['message_text'] ?? ($qItem['text'] ?? '');
                $mUrl = $qItem['media_url'] ?? null;
                saveBase64MediaIfPresent($mUrl, $qItem['type'] ?? null);

                $insStmt->execute([
                    $uid, $cId, $sender, $qItem['sender_name'] ?? null, $sp, $qItem['sender_jid'] ?? null,
                    $direction, $txt, $txt, $qItem['type'] ?? 'text', $mUrl,
                    isset($qItem['duration']) ? (string)$qItem['duration'] : null,
                    $qItem['account_id'] ?? 'account_1', $qItem['received_on_number'] ?? null,
                    $isB, $qItem['rule_name'] ?? null, $qItem['rule_id'] ?? null, $qItem['source'] ?? 'REAL_WHATSAPP_LIVE',
                    $qItem['received_at'] ?? date("h:i A"), (int)($qItem['timestamp_epoch'] ?? time())
                ]);
                $synced++;
            }
        } catch (Exception $e) {}
    }
    echo json_encode(['status' => 'success', 'synced_count' => $synced]);
    exit;
}

if ($action === 'sse_stream') {
    require __DIR__ . '/sse.php';
    exit;
}

if ($action === 'get_inbound_messages') {
    $since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
    $newMessages = [];

    // Authoritative MySQL-only delta sync (legacy live_messages_queue.json read removed)
    $seenQueueIds = [];

    // 1.1 Authoritative MySQL Delta sync for any outbound/inbound messages across browsers
    if ($pdo && $since > 0) {
        try {
            $mStmt = $pdo->prepare("
                SELECT m.*,
                       c.assigned_to AS customer_assigned_to,
                       (SELECT q.assigned_to FROM `queries` q
                        WHERE q.customer_id = m.customer_id
                          AND q.assigned_to IS NOT NULL AND q.assigned_to != '' AND UPPER(q.assigned_to) != 'UNASSIGNED'
                        LIMIT 1) AS query_assigned_to
                FROM `messages` m
                LEFT JOIN `customers` c ON m.customer_id = c.id
                WHERE (m.timestamp_epoch > :s1 OR (m.created_at IS NOT NULL AND m.created_at >= FROM_UNIXTIME(:s2)))
                ORDER BY m.id ASC LIMIT 50
            ");
            $mStmt->execute([':s1' => $since, ':s2' => $since]);
            $dbRows = $mStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($dbRows as $r) {
                $uid = (string)($r['message_uid'] ?: $r['id']);
                if (!isset($seenQueueIds[$uid])) {
                    $seenQueueIds[$uid] = true;
                    $epoch = !empty($r['timestamp_epoch']) ? (int)$r['timestamp_epoch'] : (!empty($r['created_at']) ? strtotime($r['created_at']) : time());
                    $resolvedOwner = !isUnassignedValue($r['customer_assigned_to'] ?? '')
                        ? trim((string)$r['customer_assigned_to'])
                        : (!isUnassignedValue($r['query_assigned_to'] ?? '') ? trim((string)$r['query_assigned_to']) : null);
                    $newMessages[] = [
                        'id' => $uid,
                        'message_uid' => $uid,
                        'customer_id' => $r['customer_id'],
                        'sender' => $r['sender'],
                        'sender_name' => $r['sender_name'] ?: 'Staff',
                        'sender_phone' => $r['sender_phone'] ?: '',
                        'sender_jid' => $r['sender_jid'] ?? null,
                        'message_text' => $r['message_text'] ?: ($r['text'] ?: ''),
                        'text' => $r['message_text'] ?: ($r['text'] ?: ''),
                        'type' => $r['media_type'] ?: 'text',
                        'media_url' => $r['media_url'] ?? null,
                        'duration' => $r['audio_duration'] ?? null,
                        'account_id' => $r['account_id'] ?: 'account_1',
                        'assigned_to' => $resolvedOwner,
                        'direction' => $r['direction'] ?: ($r['sender'] === 'staff' ? 'outbound' : 'inbound'),
                        'is_outbound' => ($r['direction'] === 'outbound' || $r['sender'] === 'staff'),
                        'is_bot' => (bool)$r['is_bot'],
                        'source' => $r['source'] ?: 'CRM_OUTBOUND',
                        'timestamp_epoch' => $epoch,
                        'received_at' => $r['time_str'] ?: date("h:i A", $epoch),
                        'status' => $r['status'] ?: 'DELIVERED'
                    ];
                }
            }
        } catch (Exception $e) {}
    }

    // 2. High-speed delta query for newly updated / assigned leads
    $assignments = [];
    if ($pdo) {
        try {
            if ($since > 0) {
                // High-speed Delta Query: Only fetch records updated since client's last poll epoch
                $stmt = $pdo->prepare("
                    SELECT q.id, q.customer_id, q.assigned_to, q.status, c.phone, c.name 
                    FROM `queries` q 
                    LEFT JOIN `customers` c ON q.customer_id = c.id 
                    WHERE q.assigned_to IS NOT NULL 
                      AND q.assigned_to != 'UNASSIGNED' 
                      AND (
                        (q.updated_at IS NOT NULL AND q.updated_at >= FROM_UNIXTIME(:since1)) 
                        OR (q.created_at IS NOT NULL AND q.created_at >= FROM_UNIXTIME(:since2))
                      )
                    LIMIT 100
                ");
                $stmt->execute([':since1' => $since, ':since2' => $since]);
                $qRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                // Initial Load: Fetch current active assignments
                $qRows = $pdo->query("
                    SELECT q.id, q.customer_id, q.assigned_to, q.status, c.phone, c.name 
                    FROM `queries` q 
                    LEFT JOIN `customers` c ON q.customer_id = c.id 
                    WHERE q.assigned_to IS NOT NULL 
                      AND q.assigned_to != 'UNASSIGNED'
                ")->fetchAll(PDO::FETCH_ASSOC);
            }

            foreach ($qRows as $qr) {
                $assignments[] = [
                    'query_id' => $qr['id'],
                    'customer_id' => $qr['customer_id'],
                    'assigned_to' => $qr['assigned_to'],
                    'status' => $qr['status'],
                    'phone' => $qr['phone'] ?? '',
                    'name' => $qr['name'] ?? ''
                ];
            }
        } catch (Exception $e) {
            // Graceful fallback if updated_at column is not yet present on older schema
            try {
                $fallbackRows = $pdo->query("SELECT q.id, q.customer_id, q.assigned_to, q.status, c.phone, c.name FROM `queries` q LEFT JOIN `customers` c ON q.customer_id = c.id WHERE q.assigned_to IS NOT NULL AND q.assigned_to != 'UNASSIGNED'")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($fallbackRows as $qr) {
                    $assignments[] = [
                        'query_id' => $qr['id'],
                        'customer_id' => $qr['customer_id'],
                        'assigned_to' => $qr['assigned_to'],
                        'status' => $qr['status'],
                        'phone' => $qr['phone'] ?? '',
                        'name' => $qr['name'] ?? ''
                    ];
                }
            } catch (Exception $ex) {}
        }

        // 3. Delta query from MySQL messages table if new messages arrived directly
        if ($since > 0) {
            try {
                $mStmt = $pdo->prepare("
                    SELECT m.*, c.name as customer_name, c.phone as customer_phone 
                    FROM `messages` m
                    LEFT JOIN `customers` c ON m.customer_id = c.id
                    WHERE (m.timestamp_epoch > :since1 OR (m.created_at IS NOT NULL AND m.created_at >= FROM_UNIXTIME(:since2)))
                    ORDER BY m.id ASC LIMIT 50
                ");
                $mStmt->execute([':since1' => $since, ':since2' => $since]);
                $dbMsgs = $mStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($dbMsgs as $dm) {
                    $uid = (string)($dm['message_uid'] ?: $dm['id']);
                    $alreadyInQueue = false;
                    foreach ($newMessages as $nm) {
                        if (($nm['id'] ?? '') === $uid || ($nm['message_uid'] ?? '') === $uid) {
                            $alreadyInQueue = true;
                            break;
                        }
                    }
                    if (!$alreadyInQueue) {
                        $newMessages[] = [
                            'id' => $uid,
                            'message_uid' => $uid,
                            'customer_id' => $dm['customer_id'],
                            'sender' => $dm['sender'],
                            'sender_name' => $dm['sender_name'] ?? ($dm['sender'] === 'bot' ? 'Bot (Auto-Reply)' : ($dm['sender'] === 'staff' ? 'Super Admin' : 'Customer')),
                            'direction' => $dm['direction'] ?? ($dm['sender'] === 'customer' ? 'inbound' : 'outbound'),
                            'text' => $dm['text'],
                            'type' => $dm['media_type'] ?: 'text',
                            'media_url' => $dm['media_url'],
                            'duration' => (float)($dm['audio_duration'] ?: 8),
                            'timestamp_epoch' => (int)($dm['timestamp_epoch'] ?? strtotime($dm['created_at'])),
                            'time' => $dm['time_str'],
                            'status' => $dm['status'] ?: 'DELIVERED',
                            'account_id' => $dm['account_id'] ?? 'account_1'
                        ];
                    }
                }
            } catch (Exception $e) {}
        }
    }

    // Delta query for updated customer profiles (MySQL-only; flat live_customer_updates.json removed)
    $updatedCustomers = [];
    if ($pdo && $since > 0) {
        try {
            $custStmt = $pdo->prepare("
                SELECT id, code, name, phone, whatsapp, alt_phone, email, gender, age, address, alt_address, notes, customer_type, avatar, updated_at
                FROM `customers`
                WHERE updated_at IS NOT NULL AND updated_at >= FROM_UNIXTIME(:since)
                LIMIT 50
            ");
            $custStmt->execute([':since' => $since]);
            $dbCustUpdates = $custStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($dbCustUpdates as $dcu) {
                $dcu['altPhone'] = $dcu['alt_phone'] ?? '';
                $dcu['altAddress'] = $dcu['alt_address'] ?? '';
                $updatedCustomers[] = $dcu;
            }
        } catch (Exception $e) {}
    }

    echo json_encode([
        "status" => "success",
        "since" => $since,
        "count" => count($newMessages),
        "messages" => $newMessages,
        "assignments" => $assignments,
        "updated_customers" => $updatedCustomers,
        "server_time" => time()
    ]);
    exit;
}

// =========================================================================
// 5. PRODUCT & STOCK MANAGEMENT ENDPOINTS
// =========================================================================
if ($action === 'save_product' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $payload = json_decode($input, true);

    $productsList = (isset($payload['variants']) && is_array($payload['variants'])) 
        ? $payload['variants'] 
        : ((isset($payload['products']) && is_array($payload['products'])) ? $payload['products'] : [$payload]);

    $savedIds = [];
    $savedRows = [];
    $errors = [];

    if ($pdo && shouldRunRuntimeDDL()) {
        try {
            $pCols = $pdo->query("SHOW COLUMNS FROM `products`")->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('parent_sku', $pCols)) {
                $pdo->exec("ALTER TABLE `products` ADD COLUMN `parent_sku` VARCHAR(50) NULL AFTER `sku`");
            }
            if (!in_array('parent_name', $pCols)) {
                $pdo->exec("ALTER TABLE `products` ADD COLUMN `parent_name` VARCHAR(150) NULL AFTER `parent_sku`");
            }
            if (!in_array('custom_attributes', $pCols)) {
                $pdo->exec("ALTER TABLE `products` ADD COLUMN `custom_attributes` TEXT NULL AFTER `specifications`");
            }
        } catch (Exception $eCol) {}
    }

    foreach ($productsList as $p) {
        if (empty($p['name']) || empty($p['sku'])) {
            $errors[] = "Product name and SKU are required.";
            continue;
        }

        if ($pdo) {
            try {
                $id = $p['id'] ?? null;
                $sku = strtoupper(trim($p['sku']));
                $parentSku = trim($p['parent_sku'] ?? ($p['parentSku'] ?? ''));
                $parentName = trim($p['parent_name'] ?? ($p['parentName'] ?? ''));
                $name = trim($p['name']);
                $category = $p['category'] ?? '';
                $subcategory = $p['subcategory'] ?? ($p['subCategory'] ?? '');
                $size = $p['size'] ?? '';
                $color = $p['color'] ?? '';
                $fabric = $p['fabric'] ?? '';
                $specs = $p['specifications'] ?? ($p['specs'] ?? null);
                $specifications = !empty($specs) ? (is_string($specs) ? $specs : json_encode($specs, JSON_UNESCAPED_UNICODE)) : null;
                $customAttrsRaw = $p['custom_attributes'] ?? ($p['customAttributes'] ?? null);
                $customAttributes = !empty($customAttrsRaw) ? (is_string($customAttrsRaw) ? $customAttrsRaw : json_encode($customAttrsRaw, JSON_UNESCAPED_UNICODE)) : null;
                $price = (float)($p['price'] ?? 0);
                $mrp = !empty($p['mrp']) ? (float)$p['mrp'] : null;
                $physical = (int)($p['physical_stock'] ?? ($p['physicalStock'] ?? 0));
                $reserved = (int)($p['reserved_stock'] ?? ($p['reservedStock'] ?? 0));
                $image = $p['image'] ?? '';

                // If base64 data URL, try Cloudinary first (if configured in .env), otherwise save locally
                if (!empty($image) && str_starts_with($image, 'data:image/')) {
                    $cldRes = uploadImageToCloudinary($image, 'grm_crm/products');
                    if (!empty($cldRes['success']) && !empty($cldRes['secure_url'])) {
                        $image = $cldRes['secure_url'];
                    } else {
                        $uploadDir = __DIR__ . '/uploads/products/';
                        if (!is_dir($uploadDir)) {
                            @mkdir($uploadDir, 0777, true);
                        }
                        if (preg_match('/^data:image\/(\w+);base64,/', $image, $typeMatch)) {
                            $rawBase64 = substr($image, strpos($image, ',') + 1);
                            $ext = strtolower($typeMatch[1]);
                            if ($ext === 'jpeg') $ext = 'jpg';
                            $decoded = base64_decode($rawBase64);
                            if ($decoded !== false) {
                                $imgName = 'prod_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
                                if (@file_put_contents($uploadDir . $imgName, $decoded)) {
                                    $image = 'uploads/products/' . $imgName;
                                }
                            }
                        }
                    }
                }

                $description = $p['description'] ?? '';
                $deliveryNote = $p['delivery_note'] ?? ($p['deliveryNote'] ?? null);
                $accountId = $p['account_id'] ?? ($p['accountId'] ?? 'account_1');

                $rowExists = false;
                $targetId = null;
                if ($id && is_numeric($id)) {
                    $checkStmt = $pdo->prepare("SELECT `id` FROM `products` WHERE `id` = ?");
                    $checkStmt->execute([$id]);
                    $targetId = $checkStmt->fetchColumn();
                    $rowExists = (bool)$targetId;
                }
                if (!$rowExists && !empty($sku)) {
                    $checkStmt = $pdo->prepare("SELECT `id` FROM `products` WHERE `sku` = ?");
                    $checkStmt->execute([$sku]);
                    $targetId = $checkStmt->fetchColumn();
                    $rowExists = (bool)$targetId;
                }

                if ($rowExists && $targetId) {
                    if (empty($image)) {
                        $imgStmt = $pdo->prepare("SELECT `image` FROM `products` WHERE `id` = ?");
                        $imgStmt->execute([$targetId]);
                        $prevImg = $imgStmt->fetchColumn();
                        if (!empty($prevImg)) {
                            $image = $prevImg;
                        }
                    }
                    $stmt = $pdo->prepare("
                        UPDATE `products` SET 
                            `sku` = ?, `parent_sku` = ?, `parent_name` = ?, `name` = ?, `category` = ?, `subcategory` = ?, `size` = ?, `color` = ?, 
                            `fabric` = ?, `specifications` = ?, `custom_attributes` = ?, `price` = ?, `mrp` = ?, `physical_stock` = ?, `reserved_stock` = ?, 
                            `image` = ?, `description` = ?, `delivery_note` = ?, `account_id` = ?
                        WHERE `id` = ?
                    ");
                    $stmt->execute([
                        $sku, $parentSku ?: null, $parentName ?: null, $name, $category, $subcategory, $size, $color, 
                        $fabric, $specifications, $customAttributes, $price, $mrp, $physical, $reserved, 
                        $image, $description, $deliveryNote, $accountId, $targetId
                    ]);
                    $savedIds[] = (int)$targetId;
                    $savedRows[] = ['id' => (int)$targetId, 'sku' => $sku, 'parent_sku' => $parentSku, 'parent_name' => $parentName, 'price' => $price, 'mrp' => $mrp, 'physical_stock' => $physical, 'reserved_stock' => $reserved, 'image' => $image, 'delivery_note' => $deliveryNote];
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO `products` (`sku`, `parent_sku`, `parent_name`, `name`, `category`, `subcategory`, `size`, `color`, `fabric`, `specifications`, `custom_attributes`, `price`, `mrp`, `physical_stock`, `reserved_stock`, `image`, `description`, `delivery_note`, `account_id`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE 
                            `parent_sku` = VALUES(`parent_sku`), `parent_name` = VALUES(`parent_name`),
                            `name` = VALUES(`name`), `category` = VALUES(`category`), `subcategory` = VALUES(`subcategory`),
                            `size` = VALUES(`size`), `color` = VALUES(`color`), `fabric` = VALUES(`fabric`),
                            `specifications` = VALUES(`specifications`), `custom_attributes` = VALUES(`custom_attributes`),
                            `price` = VALUES(`price`), `mrp` = VALUES(`mrp`), `physical_stock` = VALUES(`physical_stock`),
                            `image` = VALUES(`image`), `description` = VALUES(`description`), `delivery_note` = VALUES(`delivery_note`), `account_id` = VALUES(`account_id`)
                    ");
                    $stmt->execute([
                        $sku, $parentSku ?: null, $parentName ?: null, $name, $category, $subcategory, $size, $color, 
                        $fabric, $specifications, $customAttributes, $price, $mrp, $physical, $reserved, 
                        $image, $description, $deliveryNote, $accountId
                    ]);
                    $insertedId = (int)($pdo->lastInsertId() ?: $targetId);
                    $savedIds[] = $insertedId;
                    $savedRows[] = ['id' => $insertedId, 'sku' => $sku, 'parent_sku' => $parentSku, 'parent_name' => $parentName, 'price' => $price, 'mrp' => $mrp, 'physical_stock' => $physical, 'reserved_stock' => $reserved, 'image' => $image, 'delivery_note' => $deliveryNote];
                }
            } catch (Exception $e) {
                error_log("save_product exception for {$p['sku']}: " . $e->getMessage());
                $errors[] = "SKU {$p['sku']}: " . $e->getMessage();
            }
        }
    }

    if ($pdo && count($savedIds) === 0) {
        http_response_code(!empty($errors) ? 500 : 400);
        echo json_encode([
            "status" => "error",
            "message" => $errors[0] ?? "No product variants were saved to database.",
            "errors" => $errors
        ]);
        exit;
    }

    echo json_encode([
        "status" => "success", 
        "message" => count($savedIds) . " product variant(s) saved to catalog database", 
        "ids" => $savedIds,
        "id" => $savedIds[0] ?? null,
        "image" => $savedRows[0]['image'] ?? '',
        "products" => $savedRows,
        "errors" => $errors
    ]);
    exit;
}

if ($action === 'update_stock' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);

    $productId = $p['id'] ?? null;
    $sku = !empty($p['sku']) ? trim($p['sku']) : null;
    $physical = isset($p['physical_stock']) ? (int)$p['physical_stock'] : (isset($p['physicalStock']) ? (int)$p['physicalStock'] : null);
    $reserved = isset($p['reserved_stock']) ? (int)$p['reserved_stock'] : (isset($p['reservedStock']) ? (int)$p['reservedStock'] : null);

    if ((!$productId && !$sku) || $physical === null) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Product ID or SKU and physical stock are required"]);
        exit;
    }

    if ($pdo) {
        try {
            $isNumericId = $productId && is_numeric($productId);
            if ($isNumericId && !empty($sku)) {
                $where = "`id` = ? OR `sku` = ?";
                $params = [(int)$productId, $sku];
            } else if ($isNumericId) {
                $where = "`id` = ?";
                $params = [(int)$productId];
            } else {
                $where = "`sku` = ?";
                $params = [!empty($sku) ? $sku : (string)$productId];
            }

            if ($reserved !== null) {
                $stmt = $pdo->prepare("UPDATE `products` SET `physical_stock` = ?, `reserved_stock` = ? WHERE " . $where);
                $stmt->execute(array_merge([$physical, $reserved], $params));
            } else {
                $stmt = $pdo->prepare("UPDATE `products` SET `physical_stock` = ? WHERE " . $where);
                $stmt->execute(array_merge([$physical], $params));
            }
            echo json_encode(["status" => "success", "message" => "Stock updated in database", "id" => $productId, "sku" => $sku, "physical_stock" => $physical]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Stock updated locally"]);
    exit;
}

if ($action === 'update_price' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);

    $productId = $p['id'] ?? null;
    $sku = !empty($p['sku']) ? trim($p['sku']) : null;
    $price = isset($p['price']) && $p['price'] !== '' ? (float)$p['price'] : null;
    $hasMrp = isset($p['mrp']) && $p['mrp'] !== '' && $p['mrp'] !== null;
    $mrp = $hasMrp ? (float)$p['mrp'] : null;

    if ((!$productId && !$sku) || $price === null) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Product ID or SKU and valid price are required"]);
        exit;
    }

    if ($pdo) {
        try {
            $isNumericId = $productId && is_numeric($productId);
            if ($isNumericId && !empty($sku)) {
                $where = "`id` = ? OR `sku` = ?";
                $params = [(int)$productId, $sku];
            } else if ($isNumericId) {
                $where = "`id` = ?";
                $params = [(int)$productId];
            } else {
                $where = "`sku` = ?";
                $params = [!empty($sku) ? $sku : (string)$productId];
            }

            if ($hasMrp) {
                $stmt = $pdo->prepare("UPDATE `products` SET `price` = ?, `mrp` = ? WHERE " . $where);
                $stmt->execute(array_merge([$price, $mrp], $params));
            } else {
                $stmt = $pdo->prepare("UPDATE `products` SET `price` = ? WHERE " . $where);
                $stmt->execute(array_merge([$price], $params));
            }
            echo json_encode(["status" => "success", "message" => "Price updated successfully in database", "id" => $productId, "sku" => $sku, "price" => $price, "mrp" => $mrp]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Price updated locally", "id" => $productId, "price" => $price]);
    exit;
}

if ($action === 'bulk_update_prices' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);

    $ids = $p['ids'] ?? ($p['product_ids'] ?? []);
    $skus = $p['skus'] ?? [];
    $mode = $p['mode'] ?? 'fixed'; // 'fixed', 'increase_amt', 'decrease_amt', 'increase_pct', 'decrease_pct', 'discount_pct'
    $value = isset($p['value']) && $p['value'] !== '' ? (float)$p['value'] : null;
    $hasMrp = isset($p['mrp']) && $p['mrp'] !== '' && $p['mrp'] !== null;
    $mrp = $hasMrp ? (float)$p['mrp'] : null;

    $targetIdentifiers = array_unique(array_filter(array_merge((array)$ids, (array)$skus)));

    if (empty($targetIdentifiers) || $value === null) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Product IDs/SKUs and adjustment value are required"]);
        exit;
    }

    $updatedCount = 0;
    if ($pdo) {
        try {
            foreach ($targetIdentifiers as $identifier) {
                if (is_numeric($identifier)) {
                    $sel = $pdo->prepare("SELECT `id`, `price`, `mrp` FROM `products` WHERE `id` = ? OR `sku` = ? LIMIT 1");
                    $sel->execute([(int)$identifier, (string)$identifier]);
                } else {
                    $sel = $pdo->prepare("SELECT `id`, `price`, `mrp` FROM `products` WHERE `sku` = ? LIMIT 1");
                    $sel->execute([(string)$identifier]);
                }
                $curr = $sel->fetch();
                if (!$curr) continue;

                $rowId = $curr['id'];
                $oldPrice = (float)$curr['price'];
                $newPrice = $oldPrice;
                if ($mode === 'fixed') {
                    $newPrice = $value;
                } else if ($mode === 'increase_amt') {
                    $newPrice = $oldPrice + $value;
                } else if ($mode === 'decrease_amt') {
                    $newPrice = max(0, $oldPrice - $value);
                } else if ($mode === 'increase_pct') {
                    $newPrice = round($oldPrice * (1 + ($value / 100)), 2);
                } else if ($mode === 'decrease_pct' || $mode === 'discount_pct') {
                    $newPrice = max(0, round($oldPrice * (1 - ($value / 100)), 2));
                }

                if ($hasMrp) {
                    $upd = $pdo->prepare("UPDATE `products` SET `price` = ?, `mrp` = ? WHERE `id` = ?");
                    $upd->execute([$newPrice, $mrp, $rowId]);
                } else {
                    $upd = $pdo->prepare("UPDATE `products` SET `price` = ? WHERE `id` = ?");
                    $upd->execute([$newPrice, $rowId]);
                }
                $updatedCount++;
            }
            echo json_encode(["status" => "success", "message" => "Updated prices for {$updatedCount} products", "count" => $updatedCount]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Bulk prices updated locally", "count" => count($targetIdentifiers)]);
    exit;
}

if ($action === 'save_product_caption' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);

    $productId = $p['id'] ?? ($p['product_id'] ?? null);
    $caption = $p['custom_caption'] ?? ($p['caption'] ?? null);

    if (!$productId) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Product ID is required"]);
        exit;
    }

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("UPDATE `products` SET `custom_caption` = ? WHERE `id` = ?");
            $stmt->execute([$caption, $productId]);
            echo json_encode(["status" => "success", "message" => "Custom caption saved successfully", "id" => $productId]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Custom caption saved locally"]);
    exit;
}

if ($action === 'delete_product' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);
    $productId = $p['id'] ?? ($p['product_id'] ?? null);
    $sku = !empty($p['sku']) ? trim($p['sku']) : null;

    if (!$productId && !$sku) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Product ID or SKU is required"]);
        exit;
    }

    if ($pdo) {
        try {
            $isNumericId = $productId && is_numeric($productId);
            if ($isNumericId && !empty($sku)) {
                $stmt = $pdo->prepare("DELETE FROM `products` WHERE `id` = ? OR `sku` = ?");
                $stmt->execute([(int)$productId, $sku]);
            } else if ($isNumericId) {
                $stmt = $pdo->prepare("DELETE FROM `products` WHERE `id` = ?");
                $stmt->execute([(int)$productId]);
            } else {
                $target = !empty($sku) ? $sku : (string)$productId;
                $stmt = $pdo->prepare("DELETE FROM `products` WHERE `sku` = ? OR `id` = ?");
                $stmt->execute([$target, $target]);
            }
            echo json_encode(["status" => "success", "message" => "Product deleted from database"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Product deleted locally"]);
    exit;
}

// =========================================================================
// 5.1 CATEGORIES, SUBCATEGORIES & ATTRIBUTES ENDPOINTS
// =========================================================================
if ($action === 'get_catalog_meta') {
    $categories = [];
    $subcategories = [];
    $attributes = ['sizes' => [], 'colors' => [], 'fabrics' => [], 'specifications' => [], 'custom' => []];

    if ($pdo) {
        try {
            $catStmt = $pdo->query("SELECT * FROM `categories` ORDER BY `display_order` ASC, `name` ASC");
            $categories = $catStmt->fetchAll();

            $subStmt = $pdo->query("SELECT * FROM `subcategories` ORDER BY `name` ASC");
            $subcategories = $subStmt->fetchAll();

            $attrStmt = $pdo->query("SELECT * FROM `attributes` ORDER BY `id` ASC");
            $rawAttrs = $attrStmt->fetchAll();
            foreach ($rawAttrs as $ra) {
                $type = $ra['type'] ?? '';
                if ($type === 'size') $attributes['sizes'][] = $ra['value'];
                else if ($type === 'color') $attributes['colors'][] = $ra['value'];
                else if ($type === 'fabric') $attributes['fabrics'][] = $ra['value'];
                else if ($type === 'specification') {
                    $extraStr = $ra['extra'] ?? '';
                    if (strpos($extraStr, ',') !== false) {
                        $parts = array_filter(array_map('trim', explode(',', $extraStr)));
                        foreach ($parts as $pIdx => $part) {
                            $attributes['specifications'][] = [
                                'id' => (int)$ra['id'] * 1000 + $pIdx,
                                'label' => $ra['value'],
                                'content' => $part
                            ];
                        }
                    } else {
                        $attributes['specifications'][] = [
                            'id' => (int)$ra['id'],
                            'label' => $ra['value'],
                            'content' => $extraStr
                        ];
                    }
                } else if ($type === 'attribute_type') {
                    $attrName = trim($ra['value']);
                    if (!empty($attrName) && !isset($attributes['custom'][$attrName])) {
                        $attributes['custom'][$attrName] = [];
                    }
                } else if ($type === 'attribute_value' || $type === 'custom') {
                    $attrName = trim($ra['extra'] ?: 'Custom');
                    if (!isset($attributes['custom'][$attrName])) {
                        $attributes['custom'][$attrName] = [];
                    }
                    if (!empty($ra['value']) && !in_array($ra['value'], $attributes['custom'][$attrName])) {
                        $attributes['custom'][$attrName][] = $ra['value'];
                    }
                } else {
                    $attrName = trim($ra['extra'] ?: ucfirst($ra['type']));
                    if (!empty($attrName)) {
                        if (!isset($attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName] = [];
                        }
                        if (!empty($ra['value']) && !in_array($ra['value'], $attributes['custom'][$attrName])) {
                            $attributes['custom'][$attrName][] = $ra['value'];
                        }
                    }
                }
            }
        } catch (Exception $e) {}
    }

    echo json_encode([
        "status" => "success",
        "categories" => $categories,
        "subcategories" => $subcategories,
        "attributes" => $attributes
    ]);
    exit;
}

if ($action === 'save_category' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $c = json_decode($input, true);

    $name = trim($c['name'] ?? '');
    if (empty($name)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Category name is required"]);
        exit;
    }

    $slug = trim($c['slug'] ?? strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $name)));
    $icon = trim($c['icon'] ?? 'checkroom');
    $desc = trim($c['description'] ?? '');
    $order = (int)($c['display_order'] ?? 0);

    if ($pdo) {
        try {
            $id = $c['id'] ?? null;
            $rowExists = false;
            if ($id && is_numeric($id)) {
                $checkStmt = $pdo->prepare("SELECT 1 FROM `categories` WHERE `id` = ?");
                $checkStmt->execute([$id]);
                $rowExists = (bool)$checkStmt->fetchColumn();
            }

            if ($rowExists) {
                $stmt = $pdo->prepare("UPDATE `categories` SET `name` = ?, `slug` = ?, `icon` = ?, `description` = ?, `display_order` = ? WHERE `id` = ?");
                $stmt->execute([$name, $slug, $icon, $desc, $order, $id]);

                $oldName = trim($c['old_name'] ?? '');
                if (!empty($oldName) && strcasecmp($oldName, $name) !== 0) {
                    try {
                        $pdo->prepare("UPDATE `subcategories` SET `category_name` = ? WHERE `category_id` = ? OR `category_name` = ?")->execute([$name, $id, $oldName]);
                        $pdo->prepare("UPDATE `products` SET `category` = ? WHERE `category` = ?")->execute([$name, $oldName]);
                    } catch (Exception $eCascade) {}
                }
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `categories` (`name`, `slug`, `icon`, `description`, `display_order`)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `icon` = VALUES(`icon`), `description` = VALUES(`description`)
                ");
                $stmt->execute([$name, $slug, $icon, $desc, $order]);
                $id = $pdo->lastInsertId() ?: $id;
            }
            echo json_encode(["status" => "success", "message" => "Category saved successfully", "id" => $id]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Category saved locally"]);
    exit;
}

if ($action === 'delete_category' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $c = json_decode($input, true);
    $catId = $c['id'] ?? null;
    $catName = $c['name'] ?? null;

    if ($pdo) {
        try {
            if ($catId) {
                $pdo->prepare("DELETE FROM `categories` WHERE `id` = ?")->execute([$catId]);
            } else if ($catName) {
                $pdo->prepare("DELETE FROM `categories` WHERE `name` = ?")->execute([$catName]);
            }
            echo json_encode(["status" => "success", "message" => "Category deleted"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Category deleted locally"]);
    exit;
}

if ($action === 'save_subcategory' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $s = json_decode($input, true);

    $catName = trim($s['category_name'] ?? ($s['categoryName'] ?? ''));
    $name = trim($s['name'] ?? '');
    if (empty($name) || empty($catName)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Category name and Subcategory name are required"]);
        exit;
    }

    $slug = trim($s['slug'] ?? strtolower(preg_replace('/[^a-zA-Z0-9]+/', '_', $name)));
    $prefix = strtoupper(trim($s['sku_prefix'] ?? ($s['skuPrefix'] ?? 'GRM')));
    $catId = $s['category_id'] ?? ($s['categoryId'] ?? null);

    if ($pdo) {
        try {
            if (empty($catId) && !empty($catName)) {
                $cStmt = $pdo->prepare("SELECT `id` FROM `categories` WHERE `name` = ? LIMIT 1");
                $cStmt->execute([$catName]);
                $catId = $cStmt->fetchColumn() ?: null;
            }

            $id = $s['id'] ?? null;
            $rowExists = false;
            if ($id && is_numeric($id)) {
                $checkStmt = $pdo->prepare("SELECT 1 FROM `subcategories` WHERE `id` = ?");
                $checkStmt->execute([$id]);
                $rowExists = (bool)$checkStmt->fetchColumn();
            }

            if ($rowExists) {
                $stmt = $pdo->prepare("UPDATE `subcategories` SET `category_id` = ?, `category_name` = ?, `name` = ?, `slug` = ?, `sku_prefix` = ? WHERE `id` = ?");
                $stmt->execute([$catId, $catName, $name, $slug, $prefix, $id]);

                $oldName = trim($s['old_name'] ?? '');
                if (!empty($oldName) && strcasecmp($oldName, $name) !== 0) {
                    try {
                        $pdo->prepare("UPDATE `products` SET `subcategory` = ? WHERE `subcategory` = ? AND (`category` = ? OR `category` = '')")->execute([$name, $oldName, $catName]);
                    } catch (Exception $eCascade) {}
                }
            } else {
                $stmt = $pdo->prepare("INSERT INTO `subcategories` (`category_id`, `category_name`, `name`, `slug`, `sku_prefix`) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([$catId, $catName, $name, $slug, $prefix]);
                $id = $pdo->lastInsertId() ?: $id;
            }
            echo json_encode(["status" => "success", "message" => "Subcategory saved successfully", "id" => $id, "category_id" => $catId]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Subcategory saved locally"]);
    exit;
}

if ($action === 'delete_subcategory' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $s = json_decode($input, true);
    $subId = $s['id'] ?? null;
    $subName = $s['name'] ?? null;

    if ($pdo) {
        try {
            if ($subId) {
                $pdo->prepare("DELETE FROM `subcategories` WHERE `id` = ?")->execute([$subId]);
            } else if ($subName) {
                $pdo->prepare("DELETE FROM `subcategories` WHERE `name` = ?")->execute([$subName]);
            }
            echo json_encode(["status" => "success", "message" => "Subcategory deleted"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Subcategory deleted locally"]);
    exit;
}

if ($action === 'save_attribute' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $a = json_decode($input, true);

    $type = strtolower(trim($a['type'] ?? ''));
    $val = trim($a['value'] ?? '');
    $extra = trim($a['extra'] ?? '');

    // Security & sanity guard: Block any JSON permissions matrix from being stored as product attribute
    if (strpos($val, '"dashboard"') !== false || strpos($extra, '"dashboard"') !== false || str_starts_with($val, '{"') || str_starts_with($extra, '{"') || strlen($val) > 100 || (strlen($extra) > 100 && $type !== 'specification')) {
        echo json_encode(["status" => "error", "message" => "Invalid attribute format: Permissions or JSON matrices cannot be used as product attributes."]);
        exit;
    }

    if (empty($type) || (empty($val) && empty($extra) && $type !== 'attribute_type')) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Valid attribute type and value are required"]);
        exit;
    }

    // Auto-detect label and content if type is specification
    if ($type === 'specification') {
        if (empty($extra) && strpos($val, ':') !== false) {
            $parts = explode(':', $val, 2);
            $val = trim($parts[0]);
            $extra = trim($parts[1]);
        } else if (empty($val) && !empty($extra)) {
            if (strpos($extra, ':') !== false) {
                $parts = explode(':', $extra, 2);
                $val = trim($parts[0]);
                $extra = trim($parts[1]);
            } else {
                $val = 'Specification';
            }
        } else if (!empty($val) && empty($extra)) {
            $extra = $val;
            $val = 'Specification';
        }
    }

    if ($pdo) {
        try {
            if ($type === 'attribute_type') {
                $chk = $pdo->prepare("SELECT id FROM `attributes` WHERE `type` = 'attribute_type' AND LOWER(`value`) = LOWER(?) LIMIT 1");
                $chk->execute([$val]);
                $existingId = $chk->fetchColumn();
                if (!$existingId) {
                    $stmt = $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES ('attribute_type', ?, ?)");
                    $stmt->execute([$val, $extra ?: $val]);
                    $existingId = (int)$pdo->lastInsertId();
                }
                echo json_encode(["status" => "success", "message" => "Attribute type created", "id" => $existingId]);
                exit;
            } elseif ($type === 'attribute_value' || $type === 'custom') {
                $attrName = !empty($extra) ? $extra : 'Custom';
                // Check if attribute_type exists, if not auto-register it
                $chk = $pdo->prepare("SELECT id FROM `attributes` WHERE `type` = 'attribute_type' AND LOWER(`value`) = LOWER(?) LIMIT 1");
                $chk->execute([$attrName]);
                if (!$chk->fetchColumn()) {
                    $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES ('attribute_type', ?, ?)")->execute([$attrName, $attrName]);
                }

                // Support comma-separated values (e.g. "4GB, 8GB, 16GB")
                if (strpos($val, ',') !== false) {
                    $parts = array_filter(array_map('trim', explode(',', $val)));
                    $firstId = 0;
                    $stmt = $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES ('attribute_value', ?, ?)");
                    foreach ($parts as $p) {
                        if (!empty($p)) {
                            $stmt->execute([$p, $attrName]);
                            if (!$firstId) $firstId = (int)$pdo->lastInsertId();
                        }
                    }
                    echo json_encode(["status" => "success", "message" => "Attribute values saved", "id" => $firstId]);
                    exit;
                } else {
                    $stmt = $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES ('attribute_value', ?, ?)");
                    $stmt->execute([$val, $attrName]);
                    $insertedId = (int)$pdo->lastInsertId();
                    echo json_encode(["status" => "success", "message" => "Attribute value saved", "id" => $insertedId]);
                    exit;
                }
            } elseif ($type === 'specification' && strpos($extra, ',') !== false) {
                $parts = array_filter(array_map('trim', explode(',', $extra)));
                $firstId = 0;
                $stmt = $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES (?, ?, ?)");
                foreach ($parts as $part) {
                    if (!empty($part)) {
                        $stmt->execute(['specification', $val, $part]);
                        if (!$firstId) $firstId = (int)$pdo->lastInsertId();
                    }
                }
                echo json_encode(["status" => "success", "message" => "Specifications saved as single items", "id" => $firstId]);
                exit;
            } else {
                $stmt = $pdo->prepare("INSERT INTO `attributes` (`type`, `value`, `extra`) VALUES (?, ?, ?)");
                $stmt->execute([$type, $val, $extra]);
                $insertedId = (int)$pdo->lastInsertId();
                echo json_encode(["status" => "success", "message" => "Attribute saved to database", "id" => $insertedId]);
                exit;
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Attribute saved locally", "id" => time()]);
    exit;
}

if ($action === 'delete_attribute' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $a = json_decode($input, true);
    $type = strtolower(trim($a['type'] ?? ''));
    $val = trim($a['value'] ?? '');
    $id = !empty($a['id']) ? (int)$a['id'] : null;
    $extra = trim($a['extra'] ?? '');

    if ($pdo && ($id || ($type && ($val || $extra)))) {
        try {
            $deleted = false;
            if ($id && $id < 1000000000) {
                $delStmt = $pdo->prepare("DELETE FROM `attributes` WHERE `id` = ?");
                $delStmt->execute([$id]);
                if ($delStmt->rowCount() > 0) {
                    $deleted = true;
                }
            }

            if (!$deleted) {
                if ($type === 'attribute_type') {
                    // Delete the attribute type definition AND all its child values!
                    $pdo->prepare("DELETE FROM `attributes` WHERE (`type` = 'attribute_type' AND LOWER(`value`) = LOWER(?)) OR (`type` = 'attribute_value' AND LOWER(`extra`) = LOWER(?)) OR (LOWER(`type`) = LOWER(?))")->execute([$val, $val, $val]);
                } elseif ($type === 'attribute_value' || $type === 'custom') {
                    $attrName = !empty($extra) ? $extra : '';
                    if (!empty($attrName)) {
                        $delStmt = $pdo->prepare("DELETE FROM `attributes` WHERE `type` = 'attribute_value' AND `value` = ? AND LOWER(`extra`) = LOWER(?)");
                        $delStmt->execute([$val, $attrName]);
                        if ($delStmt->rowCount() === 0) {
                            $pdo->prepare("DELETE FROM `attributes` WHERE LOWER(`type`) = LOWER(?) AND `value` = ?")->execute([$attrName, $val]);
                        }
                    } else {
                        $pdo->prepare("DELETE FROM `attributes` WHERE `type` = 'attribute_value' AND `value` = ?")->execute([$val]);
                    }
                } elseif ($type === 'specification' && !empty($extra)) {
                    $delStmt = $pdo->prepare("DELETE FROM `attributes` WHERE `type` = 'specification' AND `value` = ? AND `extra` = ?");
                    $delStmt->execute([$val, $extra]);
                    if ($delStmt->rowCount() === 0) {
                        // Fallback matching by extra only
                        $pdo->prepare("DELETE FROM `attributes` WHERE `type` = 'specification' AND `extra` = ?")->execute([$extra]);
                    }
                } elseif ($type === 'specification') {
                    $pdo->prepare("DELETE FROM `attributes` WHERE `type` = 'specification' AND (`value` = ? OR `extra` = ?)")->execute([$val, $val]);
                } else {
                    $pdo->prepare("DELETE FROM `attributes` WHERE `type` = ? AND `value` = ?")->execute([$type, $val]);
                }
            }
            echo json_encode(["status" => "success", "message" => "Attribute removed"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Attribute removed locally"]);
    exit;
}

if ($action === 'upload_bridge_media' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $file = $_FILES['media'] ?? ($_FILES['file'] ?? null);
    if (empty($file) || !isset($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'No valid uploaded media file']);
        exit;
    }
    $maxBytes = 12 * 1024 * 1024;
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        http_response_code(413);
        echo json_encode(['status' => 'error', 'message' => 'File size exceeds 12 MB limit']);
        exit;
    }
    $mimeAllowMap = [
        'image/jpeg' => ['dir' => 'media', 'prefix' => 'img_', 'ext' => 'jpg'],
        'image/png' => ['dir' => 'media', 'prefix' => 'img_', 'ext' => 'png'],
        'image/webp' => ['dir' => 'media', 'prefix' => 'img_', 'ext' => 'webp'],
        'image/gif' => ['dir' => 'media', 'prefix' => 'img_', 'ext' => 'gif'],
        'audio/ogg' => ['dir' => 'voice', 'prefix' => 'voice_', 'ext' => 'ogg'],
        'audio/opus' => ['dir' => 'voice', 'prefix' => 'voice_', 'ext' => 'ogg'],
        'audio/webm' => ['dir' => 'voice', 'prefix' => 'voice_', 'ext' => 'webm'],
        'audio/mpeg' => ['dir' => 'voice', 'prefix' => 'voice_', 'ext' => 'mp3'],
        'audio/mp3' => ['dir' => 'voice', 'prefix' => 'voice_', 'ext' => 'mp3'],
        'audio/mp4' => ['dir' => 'voice', 'prefix' => 'voice_', 'ext' => 'm4a'],
        'video/mp4' => ['dir' => 'media', 'prefix' => 'vid_', 'ext' => 'mp4'],
        'video/webm' => ['dir' => 'media', 'prefix' => 'vid_', 'ext' => 'webm'],
        'video/quicktime' => ['dir' => 'media', 'prefix' => 'vid_', 'ext' => 'mov'],
        'application/pdf' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'pdf'],
        'application/msword' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'doc'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'docx'],
        'application/vnd.ms-excel' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'xls'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'xlsx'],
        'application/vnd.ms-powerpoint' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'ppt'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'pptx'],
        'text/plain' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'txt'],
        'text/csv' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'csv'],
        'application/zip' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'zip'],
        'application/x-zip-compressed' => ['dir' => 'docs', 'prefix' => 'doc_', 'ext' => 'zip']
    ];
    $declaredMime = strtolower(trim(explode(';', (string)($_POST['mime'] ?? ($file['type'] ?? '')))[0]));
    $detectedMime = '';
    if (function_exists('finfo_open')) {
        $fi = @finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) {
            $detectedMime = strtolower(trim((string)@finfo_file($fi, $file['tmp_name'])));
            @finfo_close($fi);
        }
    }
    // Reject obvious executable/HTML payloads regardless of declared MIME
    $blockedDetected = ['text/html', 'application/x-php', 'application/x-httpd-php', 'text/x-php', 'application/javascript', 'text/javascript', 'image/svg+xml', 'application/x-executable', 'application/x-msdownload'];
    if ($detectedMime !== '' && in_array($detectedMime, $blockedDetected, true)) {
        error_log('[upload_bridge_media] Blocked dangerous content MIME: ' . $detectedMime);
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Disallowed file content type']);
        exit;
    }
    $meta = $mimeAllowMap[$declaredMime] ?? ($mimeAllowMap[$detectedMime] ?? null);
    if (!$meta) {
        error_log("[upload_bridge_media] Rejected MIME declared=$declaredMime detected=$detectedMime");
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Unsupported media MIME type']);
        exit;
    }
    $subDir = $meta['dir'];
    $uploadDir = __DIR__ . '/uploads/' . $subDir . '/';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        error_log('[upload_bridge_media] Failed to create directory: ' . $uploadDir);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Upload directory unavailable']);
        exit;
    }
    $randToken = function_exists('random_bytes') ? bin2hex(random_bytes(4)) : substr(str_replace('.', '', uniqid('', true)), -8);
    $fileName = $meta['prefix'] . time() . '_' . $randToken . '.' . $meta['ext'];
    $destPath = $uploadDir . $fileName;
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        error_log('[upload_bridge_media] move_uploaded_file failed for ' . $destPath);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Failed to save uploaded media']);
        exit;
    }
    $relUrl = 'uploads/' . $subDir . '/' . $fileName;
    echo json_encode(['status' => 'success', 'url' => $relUrl, 'media_url' => $relUrl, 'size' => $size]);
    exit;
}

if (($action === 'upload_product_image' || $action === 'upload_media' || $action === 'upload_broadcast_image' || $action === 'upload_chat_attachment') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $folderName = ($action === 'upload_broadcast_image') ? 'broadcast' : (($action === 'upload_product_image') ? 'products' : 'media');
    $uploadDir = __DIR__ . '/uploads/' . $folderName . '/';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0777, true) && !is_dir($uploadDir)) {
        error_log('[Media Upload] Failed to create directory: ' . $uploadDir);
    }

    $file = $_FILES['image'] ?? ($_FILES['photo'] ?? ($_FILES['file'] ?? ($_FILES['attachment'] ?? null)));
    if (!empty($file) && is_uploaded_file($file['tmp_name'])) {
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (!in_array($ext, $allowed)) {
            $ext = 'jpg';
        }
        $randSuffix = function_exists('random_bytes') ? bin2hex(random_bytes(3)) : rand(1000, 9999);
        $fileName = 'img_' . time() . '_' . $randSuffix . '.' . $ext;
        $targetPath = $uploadDir . $fileName;

        if (move_uploaded_file($file['tmp_name'], $targetPath)) {
            $url = 'uploads/' . $folderName . '/' . $fileName;
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $baseFallback = defined('PHP_API_BASE') ? PHP_API_BASE : (defined('APP_URL') ? APP_URL : 'http://localhost');
            $envHost = parse_url($baseFallback, PHP_URL_HOST);
            $envPort = parse_url($baseFallback, PHP_URL_PORT);
            $defaultHost = $envHost ? ($envPort ? "{$envHost}:{$envPort}" : $envHost) : 'localhost';
            $host = $_SERVER['HTTP_HOST'] ?? $defaultHost;
            $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
            if ($scriptDir === '' || $scriptDir === '.') {
                $scriptDir = rtrim((string)(parse_url($baseFallback, PHP_URL_PATH) ?? ''), '/');
            }
            $absoluteUrl = $scheme . '://' . $host . $scriptDir . '/' . $url;
            echo json_encode([
                "status" => "success", 
                "url" => $url, 
                "media_url" => $url,
                "absolute_url" => $absoluteUrl,
                "file_name" => $file['name'],
                "size" => $file['size'],
                "message" => "Image uploaded successfully"
            ]);
            exit;
        }
    }

    // Check if JSON base64 payload
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);
    if (!empty($p['image_base64'])) {
        $data = $p['image_base64'];
        if (preg_match('/^data:image\/(\w+);base64,/', $data, $type)) {
            $data = substr($data, strpos($data, ',') + 1);
            $ext = strtolower($type[1]);
            if ($ext === 'jpeg') $ext = 'jpg';
            $data = base64_decode($data);
            if ($data !== false) {
                $randSuffix = function_exists('random_bytes') ? bin2hex(random_bytes(3)) : rand(1000, 9999);
        $fileName = 'img_' . time() . '_' . $randSuffix . '.' . $ext;
                if (@file_put_contents($uploadDir . $fileName, $data) === false) {
                    error_log('[Media Upload] file_put_contents failed for ' . $uploadDir . $fileName);
                    http_response_code(500);
                    echo json_encode(["status" => "error", "message" => "Failed to save uploaded image on server"]);
                    exit;
                }
                $url = 'uploads/' . $folderName . '/' . $fileName;
                $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
            $envHost = parse_url(defined('PHP_API_BASE') ? PHP_API_BASE : (defined('APP_URL') ? APP_URL : 'http://localhost:8000'), PHP_URL_HOST);
    $envPort = parse_url(defined('PHP_API_BASE') ? PHP_API_BASE : (defined('APP_URL') ? APP_URL : 'http://localhost:8000'), PHP_URL_PORT);
    $defaultHost = $envHost ? ($envPort ? "{$envHost}:{$envPort}" : $envHost) : 'localhost:8000';
    $host = $_SERVER['HTTP_HOST'] ?? $defaultHost;
            $absoluteUrl = $scheme . '://' . $host . '/' . $url;
                echo json_encode([
                    "status" => "success", 
                    "url" => $url, 
                    "absolute_url" => $absoluteUrl,
                    "file_name" => $p['file_name'] ?? $fileName,
                    "message" => "Image saved successfully"
                ]);
                exit;
            }
        }
    }

    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "No valid image uploaded"]);
    exit;
}

// =========================================================================
// 6. WHATSAPP SALES ORDERS, TRANSACTIONS & STOCK RESERVATION
// =========================================================================
if ($action === 'delete_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    $orderId = $data['id'] ?? ($data['order_id'] ?? null);

    if (empty($orderId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Order ID is required"]);
        exit;
    }

    if ($pdo) {
        try {
            $pdo->beginTransaction();

            // Fetch order items to release reserved stock
            $stmt = $pdo->prepare("SELECT `items_json` FROM `orders` WHERE `id` = ?");
            $stmt->execute([$orderId]);
            $row = $stmt->fetch();
            if ($row && !empty($row['items_json'])) {
                $items = json_decode($row['items_json'], true) ?: [];
                foreach ($items as $item) {
                    $sku = $item['sku'] ?? null;
                    $qty = (int)($item['qty'] ?? 1);
                    if ($sku && $qty > 0) {
                        $upd = $pdo->prepare("UPDATE `products` SET `reserved_stock` = GREATEST(0, `reserved_stock` - ?) WHERE `sku` = ?");
                        $upd->execute([$qty, $sku]);
                    }
                }
            }

            $stmtDel = $pdo->prepare("DELETE FROM `orders` WHERE `id` = ?");
            $stmtDel->execute([$orderId]);

            $pdo->commit();
            echo json_encode(["status" => "success", "message" => "Order deleted successfully and stock released"]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }

    echo json_encode(["status" => "success", "message" => "Order removed locally"]);
    exit;
}

if ($action === 'save_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $order = json_decode($input, true);

    if (empty($order['id']) || (empty($order['customerId']) && empty($order['customer_id']))) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Order ID and Customer ID are required"]);
        exit;
    }

    if (!$pdo) {
        echo json_encode(["status" => "success", "message" => "Order saved locally (Database offline)"]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $orderId = trim((string)($order['id'] ?? ''));
        $queryId = $order['queryId'] ?? ($order['query_id'] ?? null);
        $customerId = $order['customerId'] ?? ($order['customer_id'] ?? '');
        $isExplicitEdit = !empty($order['is_edit']) || !empty($order['isEdit']) || !empty($order['isEditUpdate']);

        // Guarantee unique sequential W###### Order ID from MySQL MAX ID (prevents WO/W0 visual collisions & duplicate IDs across staff/browsers)
        $isNewOrder = empty($isExplicitEdit);
        $needsNewId = ($orderId === '' || !preg_match('/^W\d+$/', $orderId));
        if (!$needsNewId && $isNewOrder) {
            $dupChk = $pdo->prepare("SELECT `customer_id` FROM `orders` WHERE `id` = ? LIMIT 1 FOR UPDATE");
            $dupChk->execute([$orderId]);
            $existingOwner = $dupChk->fetchColumn();
            if ($existingOwner !== false) {
                $needsNewId = true;
            }
        }
        if ($needsNewId && $isNewOrder) {
            $maxNum = (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(`id`, 2) AS UNSIGNED)), 0) FROM `orders` WHERE `id` REGEXP '^W[0-9]+$' FOR UPDATE")->fetchColumn();
            $orderId = 'W' . str_pad((string)($maxNum + 1), 6, '0', STR_PAD_LEFT);
            $order['id'] = $orderId;
        }
        $customerName = $order['customerName'] ?? ($order['customer_name'] ?? 'Customer');
        $items = $order['items'] ?? [];
        $grandTotal = (float)($order['grandTotal'] ?? ($order['grand_total'] ?? 0));
        $paymentMethod = $order['paymentMethod'] ?? ($order['payment_method'] ?? 'COD');
        $paymentStatus = $order['paymentStatus'] ?? ($order['payment_status'] ?? 'PAYMENT_PENDING');
        $orderStatus = $order['orderStatus'] ?? ($order['order_status'] ?? 'STOCK_RESERVED');
        $customerPhone = $order['customerPhone'] ?? ($order['customer_phone'] ?? '');
        $shippingAddress = $order['shippingAddress'] ?? ($order['shipping_address'] ?? '');
        $shippingAmount = (float)($order['shippingAmount'] ?? ($order['shipping_amount'] ?? ($order['shippingCharge'] ?? ($order['shipping_charge'] ?? 0))));
        $codAdvance = (float)($order['codAdvance'] ?? ($order['cod_advance'] ?? ($order['advancePayment'] ?? ($order['advance_payment'] ?? 0))));
        $codBalanceDue = (float)($order['codBalanceDue'] ?? ($order['cod_balance_due'] ?? ($order['balanceAmount'] ?? ($order['balance_amount'] ?? 0))));
        $advancePayment = $codAdvance;
        $balanceAmount = $codBalanceDue;
        $upiTransactionId = $order['upiTransactionId'] ?? ($order['upi_transaction_id'] ?? '');
        $paymentScreenshot = $order['paymentScreenshot'] ?? ($order['payment_screenshot'] ?? '');
        $createdBy = $order['createdBy'] ?? ($order['created_by'] ?? ($order['user'] ?? 'Staff'));
        $staffId = $order['staffId'] ?? ($order['staff_id'] ?? '');
        $staffName = $order['staffName'] ?? ($order['staff_name'] ?? $createdBy);
        $trackingNumber = $order['trackingNumber'] ?? ($order['tracking_number'] ?? '');
        $courierName = $order['courierName'] ?? ($order['courier_name'] ?? '');
        $shippingUrl = $order['shippingUrl'] ?? ($order['shipping_url'] ?? ($order['tracking_url'] ?? ''));

        // Resolve the customer phone from the order, customer directory, or linked query.
        if (empty($customerPhone) && !empty($customerId)) {
            $custPhoneStmt = $pdo->prepare("SELECT `phone`, `whatsapp` FROM `customers` WHERE `id` = ? LIMIT 1");
            $custPhoneStmt->execute([$customerId]);
            $custPhoneRow = $custPhoneStmt->fetch(PDO::FETCH_ASSOC);
            if ($custPhoneRow) {
                $customerPhone = trim($custPhoneRow['whatsapp'] ?: $custPhoneRow['phone'] ?: '');
            }
        }
        if (empty($customerPhone) && !empty($customerId)) {
            $queryPhoneStmt = $pdo->prepare("SELECT `customer_phone` FROM `queries` WHERE `customer_id` = ? OR `id` = ? LIMIT 1");
            $queryPhoneStmt->execute([$customerId, $queryId ?: $customerId]);
            $customerPhone = trim((string)($queryPhoneStmt->fetchColumn() ?: ''));
        }

        $isEditUpdate = !empty($order['isEditUpdate']);

        // Server-side 60s idempotency guard: prevent duplicate orders from rapid clicks / retries
        // (compares canonical item signature without random client item IDs so genuine different repeat orders still save)
        if (!$isEditUpdate && !empty($customerId)) {
            $buildItemsSig = function ($arr) {
                if (!is_array($arr)) return '';
                $parts = [];
                foreach ($arr as $it) {
                    $parts[] = strtolower(trim((string)($it['sku'] ?? '')))
                        . '|' . strtolower(trim((string)($it['name'] ?? '')))
                        . '|' . strtolower(trim((string)($it['size'] ?? '')))
                        . '|' . (int)($it['qty'] ?? ($it['quantity'] ?? 1));
                }
                sort($parts);
                return implode('||', $parts);
            };
            $incomingSig = $buildItemsSig($items);
            $recentOrdStmt = $pdo->prepare("
                SELECT `id`, `items_json` FROM `orders`
                WHERE `customer_id` = ?
                  AND `grand_total` = ?
                  AND COALESCE(`payment_method`, '') = ?
                  AND `created_at` >= DATE_SUB(NOW(), INTERVAL 60 SECOND)
                ORDER BY `id` ASC
                LIMIT 10
                FOR UPDATE
            ");
            $recentOrdStmt->execute([$customerId, $grandTotal, $paymentMethod]);
            foreach ($recentOrdStmt->fetchAll(PDO::FETCH_ASSOC) as $recOrd) {
                $recItems = json_decode((string)($recOrd['items_json'] ?? '[]'), true) ?: [];
                if ($buildItemsSig($recItems) === $incomingSig) {
                    $pdo->commit();
                    echo json_encode([
                        "status" => "success",
                        "deduplicated" => true,
                        "message" => "Order already saved (duplicate click ignored)",
                        "order_id" => $recOrd['id']
                    ]);
                    exit;
                }
            }
        }

        // Prevent new orders from EVER overwriting an existing order ID (e.g. duplicate W000001 from stale browser cache)
        if (!$isEditUpdate) {
            $needNewId = empty($orderId);
            if (!$needNewId) {
                $dupChk = $pdo->prepare("SELECT 1 FROM `orders` WHERE `id` = ? LIMIT 1 FOR UPDATE");
                $dupChk->execute([$orderId]);
                if ($dupChk->fetchColumn()) {
                    $needNewId = true;
                }
            }
            if ($needNewId) {
                $maxNumStmt = $pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING(`id`, 2) AS UNSIGNED)), 0) FROM `orders` WHERE `id` REGEXP '^W[0-9]+$' FOR UPDATE");
                $nextNum = ((int)$maxNumStmt->fetchColumn()) + 1;
                $orderId = 'W' . str_pad((string)$nextNum, 6, '0', STR_PAD_LEFT);
            }
        }

        // Check and reserve stock atomically (skip re-reserving full stock when editing an existing order)
        if (!$isEditUpdate && !empty($items) && is_array($items)) {
            foreach ($items as $item) {
                $sku = $item['sku'] ?? null;
                $qty = (int)($item['qty'] ?? ($item['quantity'] ?? 1));
                if ($sku && $qty > 0) {
                    $chk = $pdo->prepare("SELECT `physical_stock`, `reserved_stock` FROM `products` WHERE `sku` = ? FOR UPDATE");
                    $chk->execute([$sku]);
                    $prod = $chk->fetch();
                    if ($prod) {
                        $available = (int)$prod['physical_stock'] - (int)$prod['reserved_stock'];
                        if ($available < $qty) {
                            $pdo->rollBack();
                            http_response_code(400);
                            echo json_encode([
                                "status" => "error",
                                "message" => "Insufficient stock for SKU: {$sku}. Available: {$available}, Requested: {$qty}"
                            ]);
                            exit;
                        }
                        $upd = $pdo->prepare("UPDATE `products` SET `reserved_stock` = `reserved_stock` + ? WHERE `sku` = ?");
                        $upd->execute([$qty, $sku]);
                    }
                }
            }
        }

        // Insert or update order
        $stmt = $pdo->prepare("
            INSERT INTO `orders` (
                `id`, `query_id`, `customer_id`, `customer_name`, `customer_phone`,
                `shipping_address`, `items_json`, `grand_total`, `cod_advance`, `cod_balance_due`,
                `shipping_amount`, `advance_payment`, `balance_amount`,
                `payment_method`, `payment_status`, `upi_transaction_id`, `payment_screenshot`,
                `order_status`, `tracking_number`, `courier_name`, `shipping_url`, `created_by`, `staff_id`, `staff_name`
            )
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                `customer_name` = VALUES(`customer_name`),
                `customer_phone` = VALUES(`customer_phone`),
                `shipping_address` = VALUES(`shipping_address`),
                `items_json` = VALUES(`items_json`),
                `grand_total` = VALUES(`grand_total`),
                `cod_advance` = VALUES(`cod_advance`),
                `cod_balance_due` = VALUES(`cod_balance_due`),
                `shipping_amount` = VALUES(`shipping_amount`),
                `advance_payment` = VALUES(`advance_payment`),
                `balance_amount` = VALUES(`balance_amount`),
                `payment_method` = VALUES(`payment_method`),
                `payment_status` = VALUES(`payment_status`),
                `upi_transaction_id` = VALUES(`upi_transaction_id`),
                `payment_screenshot` = VALUES(`payment_screenshot`),
                `order_status` = VALUES(`order_status`),
                `tracking_number` = VALUES(`tracking_number`),
                `courier_name` = VALUES(`courier_name`),
                `shipping_url` = VALUES(`shipping_url`),
                `staff_id` = VALUES(`staff_id`),
                `staff_name` = VALUES(`staff_name`)
        ");
        $stmt->execute([
            $orderId, $queryId, $customerId, $customerName, $customerPhone,
            $shippingAddress, json_encode($items), $grandTotal, $codAdvance, $codBalanceDue,
            $shippingAmount, $advancePayment, $balanceAmount,
            $paymentMethod, $paymentStatus, $upiTransactionId, $paymentScreenshot,
            $orderStatus, $trackingNumber, $courierName, $shippingUrl, $createdBy, $staffId, $staffName
        ]);

        // Update Customer metrics (only increment total_orders for brand new orders)
        if ($customerId) {
            if (!$isEditUpdate) {
                $pdo->prepare("
                    UPDATE `customers` 
                    SET `total_orders` = `total_orders` + 1, `total_spend` = `total_spend` + ? 
                    WHERE `id` = ?
                ")->execute([$grandTotal, $customerId]);
            }
            $customerUpdateFields = [];
            $customerUpdateParams = [];
            if (!empty($customerPhone)) {
                $customerUpdateFields[] = "`phone` = ?";
                $customerUpdateFields[] = "`whatsapp` = ?";
                $customerUpdateParams[] = $customerPhone;
                $customerUpdateParams[] = $customerPhone;
            }
            if (!empty($shippingAddress)) {
                $customerUpdateFields[] = "`address` = ?";
                $customerUpdateParams[] = $shippingAddress;
            }
            if (!empty($customerUpdateFields)) {
                $customerUpdateParams[] = $customerId;
                $pdo->prepare("UPDATE `customers` SET " . implode(', ', $customerUpdateFields) . " WHERE `id` = ?")
                    ->execute($customerUpdateParams);
            }
        }

        // Update Query Status (new order => CONVERTED directly, never overwritten to RESOLVED)
        if (!$isEditUpdate) {
            if (!empty($customerId)) {
                $pdo->prepare("
                    UPDATE `queries`
                    SET `status` = 'CONVERTED'
                    WHERE `customer_id` = ? AND UPPER(COALESCE(`status`, 'NEW')) != 'DND'
                ")->execute([$customerId]);
            }
            if ($queryId && $queryId !== 'N/A') {
                $pdo->prepare("
                    UPDATE `queries`
                    SET `status` = 'CONVERTED'
                    WHERE `id` = ? AND UPPER(COALESCE(`status`, 'NEW')) != 'DND'
                ")->execute([$queryId]);
            }
            // Complete any pending follow-ups for this customer/query on order conversion
            if (!empty($customerId) || ($queryId && $queryId !== 'N/A')) {
                $pdo->prepare("
                    UPDATE `followups`
                    SET `status` = 'COMPLETED', `outcome` = 'ORDER_PLACED', `completed_at` = NOW()
                    WHERE (`customer_id` = ? OR `query_id` = ?) AND `status` = 'PENDING'
                ")->execute([$customerId ?: '', ($queryId && $queryId !== 'N/A') ? $queryId : '']);
            }
        }

        // Audit Log
        $auditAction = $isEditUpdate ? 'ORDER_EDITED' : 'ORDER_CREATED';
        $auditDetails = $isEditUpdate 
            ? "Order {$orderId} details updated for {$customerName}. Amount: ₹{$grandTotal}" 
            : "Order {$orderId} booked for {$customerName}. Amount: ₹{$grandTotal}";
        $pdo->prepare("
            INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
            VALUES (?, ?, 'ORDERS', ?, ?)
        ")->execute([$createdBy, $auditAction, $auditDetails, date("h:i A")]);

        $pdo->commit();
        echo json_encode(["status" => "success", "message" => $isEditUpdate ? "Order updated in MySQL" : "Order booked and stock reserved in MySQL", "order_id" => $orderId]);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'update_order_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    $orderId = $data['id'] ?? null;
    $newStatus = $data['order_status'] ?? ($data['status'] ?? null);
    $payStatus = $data['payment_status'] ?? null;
    $user = $data['user'] ?? 'Staff';

    if (!$orderId || !$newStatus) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Order ID and status are required"]);
        exit;
    }

    $validStatuses = ['PLACED', 'PACKED', 'SHIPPED', 'OUT_FOR_DELIVERY', 'DELIVERED', 'CANCELLED'];
    if (!in_array($newStatus, $validStatuses)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid order status value: " . htmlspecialchars($newStatus)]);
        exit;
    }

    if (!$pdo) {
        echo json_encode(["status" => "success", "message" => "Order updated locally"]);
        exit;
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM `orders` WHERE `id` = ? FOR UPDATE");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();

        if ($order) {
            $oldStatus = $order['order_status'];

            // Strict Sequential Validation (Cannot jump stages and cannot move backward)
            $stageOrder = [
                'PLACED' => 1,
                'PACKED' => 2,
                'SHIPPED' => 3,
                'OUT_FOR_DELIVERY' => 4,
                'DELIVERED' => 5
            ];

            $normOld = strtoupper(trim($oldStatus));
            $normNew = strtoupper(trim($newStatus));

            if ($normOld !== $normNew && $normNew !== 'CANCELLED') {
                if ($normOld === 'DELIVERED') {
                    http_response_code(400);
                    echo json_encode(["status" => "error", "message" => "Strict Validation: Delivered orders cannot be modified."]);
                    exit;
                }

                $oldStep = $stageOrder[$normOld] ?? 1;
                $newStep = $stageOrder[$normNew] ?? 1;

                if ($newStep < $oldStep) {
                    http_response_code(400);
                    echo json_encode(["status" => "error", "message" => "Strict Validation: Cannot move status backward from {$normOld} to {$normNew}."]);
                    exit;
                }

                if ($newStep > $oldStep + 1) {
                    http_response_code(400);
                    echo json_encode(["status" => "error", "message" => "Strict Validation: Cannot jump stages from {$normOld} to {$normNew}. Orders must proceed sequentially: Placed -> Packed -> Shipped -> Out for Delivery -> Delivered."]);
                    exit;
                }
            }

            $items = json_decode($order['items_json'], true) ?: [];

            // If cancelling: release reserved stock
            if ($newStatus === 'CANCELLED' && $oldStatus !== 'CANCELLED' && $oldStatus !== 'DELIVERED') {
                foreach ($items as $item) {
                    $sku = $item['sku'] ?? null;
                    $qty = (int)($item['qty'] ?? 1);
                    if ($sku && $qty > 0) {
                        $pdo->prepare("UPDATE `products` SET `reserved_stock` = GREATEST(0, `reserved_stock` - ?) WHERE `sku` = ?")
                            ->execute([$qty, $sku]);
                    }
                }
            }

            // If fulfilled/delivered: deduct physical stock and release reserved stock
            if (($newStatus === 'DELIVERED' || $newStatus === 'FULFILLED') && $oldStatus !== 'DELIVERED' && $oldStatus !== 'FULFILLED') {
                foreach ($items as $item) {
                    $sku = $item['sku'] ?? null;
                    $qty = (int)($item['qty'] ?? 1);
                    if ($sku && $qty > 0) {
                        $pdo->prepare("
                            UPDATE `products` 
                            SET `physical_stock` = GREATEST(0, `physical_stock` - ?),
                                `reserved_stock` = GREATEST(0, `reserved_stock` - ?) 
                            WHERE `sku` = ?
                        ")->execute([$qty, $qty, $sku]);
                    }
                }
            }

            $trackingNumber = $data['tracking_number'] ?? ($data['trackingNumber'] ?? null);
            $courierName = $data['courier_name'] ?? ($data['courierName'] ?? null);
            $shippingUrl = $data['shipping_url'] ?? ($data['shippingUrl'] ?? null);

            $updateParts = ["`order_status` = ?"];
            $params = [$newStatus];

            if ($payStatus !== null) {
                $updateParts[] = "`payment_status` = ?";
                $params[] = $payStatus;
            }
            if ($trackingNumber !== null) {
                $updateParts[] = "`tracking_number` = ?";
                $params[] = $trackingNumber;
            }
            if ($courierName !== null) {
                $updateParts[] = "`courier_name` = ?";
                $params[] = $courierName;
            }
            if ($shippingUrl !== null) {
                $updateParts[] = "`shipping_url` = ?";
                $params[] = $shippingUrl;
            }

            $params[] = $orderId;
            $pdo->prepare("UPDATE `orders` SET " . implode(", ", $updateParts) . " WHERE `id` = ?")
                ->execute($params);

            $logDetails = "Order {$orderId} status changed from {$oldStatus} to {$newStatus}";
            if ($newStatus === 'SHIPPED' && ($trackingNumber || $courierName)) {
                $logDetails .= " via " . ($courierName ?: 'Courier') . " (AWB: " . ($trackingNumber ?: 'N/A') . ")";
            }

            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'ORDER_STATUS_UPDATED', 'ORDERS', ?, ?)
            ")->execute([$user, $logDetails, date("h:i A")]);
        }

        $pdo->commit();
        echo json_encode(["status" => "success", "message" => "Order status updated in database"]);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'reassign_order_staff' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    $orderId = $data['id'] ?? ($data['order_id'] ?? null);
    $staffId = $data['staff_id'] ?? null;
    $staffName = $data['staff_name'] ?? null;
    $user = $data['user'] ?? 'Super Admin';

    if (!$orderId || !$staffId) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Order ID and Staff ID are required"]);
        exit;
    }

    if ($pdo) {
        $stmt = $pdo->prepare("UPDATE `orders` SET `staff_id` = ?, `staff_name` = ?, `created_by` = ? WHERE `id` = ?");
        $stmt->execute([$staffId, $staffName, $staffName, $orderId]);
        
        $pdo->prepare("
            INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
            VALUES (?, 'ORDER_REASSIGNED', 'ORDERS', ?, ?)
        ")->execute([$user, "Order {$orderId} reassigned to staff: {$staffName} ({$staffId})", date("h:i A")]);
    }

    echo json_encode(["status" => "success", "message" => "Order staff reassigned successfully", "staff_id" => $staffId, "staff_name" => $staffName]);
    exit;
}

if ($action === 'get_products') {
    try {
        if (!$pdo) {
            echo json_encode(["status" => "success", "products" => []]);
            exit;
        }
        $stmt = $pdo->query("SELECT * FROM `products` ORDER BY `id` ASC");
        $products = $stmt->fetchAll();
        echo json_encode(["status" => "success", "products" => $products]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

if ($action === 'get_orders') {
    try {
        if (!$pdo) {
            echo json_encode(["status" => "success", "orders" => []]);
            exit;
        }
        $stmt = $pdo->query("SELECT * FROM `orders` ORDER BY `created_at` DESC, `id` DESC");
        $orders = $stmt->fetchAll();
        foreach ($orders as &$o) {
            if (!empty($o['items_json']) && is_string($o['items_json'])) {
                $o['items'] = json_decode($o['items_json'], true) ?: [];
            }
            $o['queryId'] = $o['query_id'] ?? '';
            $o['customerId'] = $o['customer_id'] ?? '';
            $o['customerName'] = $o['customer_name'] ?? 'Customer';
            $o['customerPhone'] = $o['customer_phone'] ?? '';
            $o['shippingAddress'] = $o['shipping_address'] ?? '';
            $o['grandTotal'] = (float)($o['grand_total'] ?? 0);
            $o['codAdvance'] = (float)($o['cod_advance'] ?? 0);
            $o['codBalanceDue'] = (float)($o['cod_balance_due'] ?? 0);
            $o['paymentMethod'] = $o['payment_method'] ?? 'COD';
            $o['paymentStatus'] = $o['payment_status'] ?? 'PENDING';
            $o['upiTransactionId'] = $o['upi_transaction_id'] ?? '';
            $o['paymentScreenshot'] = $o['payment_screenshot'] ?? '';
            $o['orderStatus'] = $o['order_status'] ?? 'PLACED';
            $o['staffId'] = $o['staff_id'] ?? ($o['created_by'] ?? 'staff_01');
            $o['staffName'] = $o['staff_name'] ?? ($o['created_by'] ?? 'Super Admin');
            $o['createdBy'] = $o['created_by'] ?? ($o['staff_name'] ?? 'Staff');
            $o['trackingNumber'] = $o['tracking_number'] ?? '';
            $o['courierName'] = $o['courier_name'] ?? '';
            $o['createdAt'] = $o['created_at'] ?? '';
        }
        echo json_encode(["status" => "success", "orders" => $orders]);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// 7. FOLLOW-UPS SCHEDULING & MANAGEMENT
// =========================================================================
if ($action === 'check_duplicate_followup') {
    $cId = $_GET['customer_id'] ?? '';
    if (!$cId) {
        echo json_encode(["status" => "success", "has_active" => false]);
        exit;
    }
    if ($pdo) {
        try {
            $chk = $pdo->prepare("SELECT id, date_str, time_str, assigned_to, reason FROM `followups` WHERE `customer_id` = ? AND `status` = 'PENDING' LIMIT 1");
            $chk->execute([$cId]);
            $existing = $chk->fetch();
            if ($existing) {
                echo json_encode([
                    "status" => "warning",
                    "has_active" => true,
                    "existing" => [
                        "id" => $existing['id'],
                        "date" => $existing['date_str'],
                        "time" => $existing['time_str'],
                        "assignedTo" => $existing['assigned_to'],
                        "reason" => $existing['reason']
                    ],
                    "message" => "Customer already has an active pending follow-up."
                ]);
                exit;
            }
        } catch (Exception $e) {}
    }
    echo json_encode(["status" => "success", "has_active" => false]);
    exit;
}

if ($action === 'save_followup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $fu = json_decode($input, true);

    if (empty($fu['id']) || (empty($fu['customerId']) && empty($fu['customer_id']))) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Follow-up ID and Customer ID are required"]);
        exit;
    }

    $cId = $fu['customerId'] ?? ($fu['customer_id'] ?? '');
    $cName = $fu['customerName'] ?? ($fu['customer_name'] ?? 'Customer');
    $qId = $fu['queryId'] ?? ($fu['query_id'] ?? null);
    $assignedTo = $fu['assignedTo'] ?? ($fu['assigned_to'] ?? 'staff_01');
    $dateStr = $fu['date'] ?? ($fu['date_str'] ?? date('Y-m-d'));
    $timeStr = $fu['time'] ?? ($fu['time_str'] ?? '11:00 AM');
    $reason = $fu['reason'] ?? ($fu['notes'] ?? 'Follow-up callback');
    $priority = $fu['priority'] ?? 'NORMAL';
    $channel = $fu['channel'] ?? ($fu['contact_channel'] ?? 'WHATSAPP');
    $rescheduledFrom = $fu['rescheduledFromId'] ?? ($fu['rescheduled_from_id'] ?? null);
    $isPaymentPending = !empty($fu['isPaymentPending']) ? 1 : (!empty($fu['is_payment_pending']) ? 1 : 0);
    $paymentAmount = (float)($fu['paymentAmount'] ?? ($fu['payment_amount'] ?? 0));
    $shippingAmount = (float)($fu['shippingAmount'] ?? ($fu['shipping_amount'] ?? 0));
    $paymentMode = $fu['paymentMode'] ?? ($fu['payment_mode'] ?? 'UPI');
    $advancePayment = (float)($fu['advancePayment'] ?? ($fu['advance_payment'] ?? 0));
    $paymentDueDate = $fu['paymentDueDate'] ?? ($fu['payment_due_date'] ?? null);
    $paymentNotes = $fu['paymentNotes'] ?? ($fu['payment_notes'] ?? null);
    $quotedItems = $fu['quotedItems'] ?? ($fu['quoted_items'] ?? null);

    if ($pdo) {
        try {
            // Deduplicate: If an active pending follow-up exists for this customer, update it instead of creating duplicates
            $targetId = $fu['id'];
            if (!empty($cId)) {
                $existingCheck = $pdo->prepare("SELECT `id` FROM `followups` WHERE `customer_id` = ? AND `is_payment_pending` = ? AND `status` = 'PENDING' LIMIT 1");
                $existingCheck->execute([$cId, $isPaymentPending]);
                $existingRow = $existingCheck->fetch(PDO::FETCH_ASSOC);
                if ($existingRow && !empty($existingRow['id'])) {
                    $targetId = $existingRow['id'];
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO `followups` (`id`, `query_id`, `rescheduled_from_id`, `customer_id`, `customer_name`, `assigned_to`, `date_str`, `time_str`, `reason`, `status`, `outcome`, `priority`, `contact_channel`, `is_payment_pending`, `payment_amount`, `shipping_amount`, `payment_mode`, `advance_payment`, `payment_due_date`, `payment_notes`, `quoted_items`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', 'PENDING', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    `date_str` = VALUES(`date_str`),
                    `time_str` = VALUES(`time_str`),
                    `reason` = VALUES(`reason`),
                    `assigned_to` = VALUES(`assigned_to`),
                    `priority` = VALUES(`priority`),
                    `contact_channel` = VALUES(`contact_channel`),
                    `is_payment_pending` = VALUES(`is_payment_pending`),
                    `payment_amount` = VALUES(`payment_amount`),
                    `shipping_amount` = VALUES(`shipping_amount`),
                    `payment_mode` = VALUES(`payment_mode`),
                    `advance_payment` = VALUES(`advance_payment`),
                    `payment_due_date` = VALUES(`payment_due_date`),
                    `payment_notes` = VALUES(`payment_notes`),
                    `quoted_items` = VALUES(`quoted_items`)
            ");
            $stmt->execute([
                $targetId,
                $qId,
                $rescheduledFrom,
                $cId,
                $cName,
                $assignedTo,
                $dateStr,
                $timeStr,
                $reason,
                $priority,
                $channel,
                $isPaymentPending,
                $paymentAmount,
                $shippingAmount,
                $paymentMode,
                $advancePayment,
                $paymentDueDate,
                $paymentNotes,
                $quotedItems
            ]);

            if ($qId && $qId !== 'N/A') {
                $qCheck = $pdo->prepare("SELECT `status` FROM `queries` WHERE `id` = ?");
                $qCheck->execute([$qId]);
                $currQ = $qCheck->fetch(PDO::FETCH_ASSOC);
                $currQSt = strtoupper(trim((string)($currQ['status'] ?? '')));
                // Never revert final statuses (CONVERTED / RESOLVED / DND / CLOSED) back to FOLLOW_UP
                if ($currQ && !in_array($currQSt, ['PENDING', 'FOLLOW_UP', 'CONVERTED', 'RESOLVED', 'DND', 'CLOSED'], true)) {
                    $newQStatus = $isPaymentPending ? 'PENDING' : 'FOLLOW_UP';
                    $pdo->prepare("UPDATE `queries` SET `status` = ? WHERE `id` = ?")->execute([$newQStatus, $qId]);
                }
            }

            // Record in audit log
            $actor = $_SESSION['user']['name'] ?? ($fu['actor'] ?? 'Staff');
            $payAuditInfo = $isPaymentPending ? " [💳 Payment Pending: ₹{$paymentAmount} via {$paymentMode}]" : "";
            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'FOLLOWUP_SCHEDULED', 'FOLLOWUP', ?, ?)
            ")->execute([
                $actor,
                "Follow-up {$fu['id']} scheduled for {$cName} on {$dateStr} at {$timeStr} via {$channel} (Priority: {$priority}){$payAuditInfo}",
                date('Y-m-d H:i:s')
            ]);

            echo json_encode(["status" => "success", "message" => "Follow-up saved in database", "id" => $fu['id'], "isPaymentPending" => (bool)$isPaymentPending]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    // Save locally in fallback JSON file if MySQL is offline
    $fallbackFuFile = __DIR__ . '/config/followups_fallback.json';
    $fallbackFollowups = file_exists($fallbackFuFile) ? json_decode(file_get_contents($fallbackFuFile), true) : [];
    if (!is_array($fallbackFollowups)) $fallbackFollowups = [];
    $existingIndex = -1;
    foreach ($fallbackFollowups as $idx => $item) {
        if (($item['id'] ?? '') === ($fu['id'] ?? '')) {
            $existingIndex = $idx;
            break;
        }
    }
    if ($existingIndex >= 0) {
        $fallbackFollowups[$existingIndex] = $fu;
    } else {
        array_unshift($fallbackFollowups, $fu);
    }
    file_put_contents($fallbackFuFile, json_encode($fallbackFollowups, JSON_PRETTY_PRINT));
    echo json_encode(["status" => "success", "message" => "Follow-up saved in local fallback store", "id" => $fu['id']]);
    exit;
}

if ($action === 'log_followup_outcome' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    $fuId = $data['id'] ?? null;
    $outcome = $data['outcome'] ?? 'INTERESTED';
    $notes = trim($data['notes'] ?? '');
    $user = $_SESSION['user']['name'] ?? ($data['user'] ?? 'Staff Member');

    if (!$fuId) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Follow-up ID is required"]);
        exit;
    }

    if ($pdo) {
        try {
            $pdo->beginTransaction();

            $fStmt = $pdo->prepare("SELECT * FROM `followups` WHERE `id` = ?");
            $fStmt->execute([$fuId]);
            $currentFu = $fStmt->fetch();

            if (!$currentFu) {
                throw new Exception("Follow-up record {$fuId} not found");
            }

            // 1. Mark current follow-up as COMPLETED with the chosen outcome
            $upStmt = $pdo->prepare("
                UPDATE `followups` 
                SET `status` = 'COMPLETED', `outcome` = ?, `outcome_notes` = ?, `completed_at` = NOW() 
                WHERE `id` = ?
            ");
            $upStmt->execute([$outcome, $notes, $fuId]);

            $qId = $currentFu['query_id'];
            $nextFuId = null;

            // 2. Handle outcome side effects
            if ($outcome === 'ORDER_PLACED') {
                if ($qId) {
                    $pdo->prepare("UPDATE `queries` SET `status` = 'CONVERTED' WHERE `id` = ?")->execute([$qId]);
                }
            } elseif ($outcome === 'LOST') {
                if ($qId) {
                    $pdo->prepare("UPDATE `queries` SET `status` = 'LOST' WHERE `id` = ?")->execute([$qId]);
                }
            } elseif ($outcome === 'FOLLOWUP_AGAIN' && !empty($data['next_followup'])) {
                $next = $data['next_followup'];
                $nextFuId = 'FU-2026-00' . rand(1000, 9999);
                $insNext = $pdo->prepare("
                    INSERT INTO `followups` (`id`, `query_id`, `rescheduled_from_id`, `customer_id`, `customer_name`, `assigned_to`, `date_str`, `time_str`, `reason`, `status`, `outcome`, `priority`, `contact_channel`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', 'PENDING', ?, ?)
                ");
                $insNext->execute([
                    $nextFuId,
                    $qId,
                    $fuId,
                    $currentFu['customer_id'],
                    $currentFu['customer_name'],
                    $next['assigned_to'] ?? $currentFu['assigned_to'],
                    $next['date'] ?? date('Y-m-d', strtotime('+1 day')),
                    $next['time'] ?? '11:00 AM',
                    $next['reason'] ?? 'Follow-up callback',
                    $next['priority'] ?? $currentFu['priority'],
                    $next['channel'] ?? $currentFu['contact_channel']
                ]);
                if ($qId) {
                    $pdo->prepare("UPDATE `queries` SET `status` = 'FOLLOW_UP' WHERE `id` = ?")->execute([$qId]);
                }
            }

            // 3. Tamper-evident Audit Log
            $auditStmt = $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'FOLLOWUP_OUTCOME_LOGGED', 'FOLLOWUP', ?, ?)
            ");
            $auditStmt->execute([
                $user,
                "Follow-up {$fuId} ({$currentFu['customer_name']}) completed with outcome: {$outcome}. Notes: {$notes}" . ($nextFuId ? " (Next scheduled: {$nextFuId})" : ""),
                date('Y-m-d H:i:s')
            ]);

            $pdo->commit();
            echo json_encode([
                "status" => "success", 
                "message" => "Outcome saved successfully", 
                "outcome" => $outcome, 
                "next_followup_id" => $nextFuId
            ]);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Outcome saved locally"]);
    exit;
}

if ($action === 'reassign_followup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    $fuId = $data['id'] ?? null;
    $newStaff = $data['assigned_to'] ?? null;
    $user = $_SESSION['user']['name'] ?? ($data['user'] ?? 'Admin');

    if (!$fuId || !$newStaff) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Follow-up ID and new staff ID are required"]);
        exit;
    }

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("UPDATE `followups` SET `assigned_to` = ? WHERE `id` = ?");
            $stmt->execute([$newStaff, $fuId]);

            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'FOLLOWUP_REASSIGNED', 'FOLLOWUP', ?, ?)
            ")->execute([
                $user,
                "Follow-up {$fuId} reassigned to staff: {$newStaff}",
                date('Y-m-d H:i:s')
            ]);

            echo json_encode(["status" => "success", "message" => "Follow-up reassigned successfully"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Reassigned locally"]);
    exit;
}

if ($action === 'update_followup_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $fu = json_decode($input, true);
    $fuId = $fu['id'] ?? null;
    $status = $fu['status'] ?? 'COMPLETED';

    if (!$fuId) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Follow-up ID is required"]);
        exit;
    }

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("UPDATE `followups` SET `status` = ? WHERE `id` = ?");
            $stmt->execute([$status, $fuId]);
            echo json_encode(["status" => "success", "message" => "Follow-up status updated"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Follow-up status updated locally"]);
    exit;
}

// =========================================================================
// 8. CUSTOMER ENQUIRIES ASSIGNMENT & AUDIT LOGS
// =========================================================================
if ($action === 'assign_query' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $q = json_decode($input, true);
    $queryId = $q['id'] ?? ($q['query_id'] ?? null);
    $allowUnassign = !empty($q['explicit_unassign']) || !empty($q['allow_unassign']);
    $assignedTo = trim((string)($q['assigned_to'] ?? ($q['staff_id'] ?? 'UNASSIGNED')));
    if ($assignedTo === '') {
        $assignedTo = 'UNASSIGNED';
    } elseif (strtoupper($assignedTo) !== 'UNASSIGNED' && $pdo) {
        try {
            $uNormStmt = $pdo->prepare("SELECT `id` FROM `users` WHERE `id` = ? OR LOWER(`username`) = LOWER(?) OR LOWER(`name`) = LOWER(?) LIMIT 1");
            $uNormStmt->execute([$assignedTo, $assignedTo, $assignedTo]);
            $canonicalStaffId = $uNormStmt->fetchColumn();
            if ($canonicalStaffId) {
                $assignedTo = $canonicalStaffId;
            }
        } catch (Exception $eNormStaff) {}
    }
    $status = $q['status'] ?? ($assignedTo === 'UNASSIGNED' ? 'NEW' : 'ASSIGNED');
    $notes = trim($q['notes'] ?? '');
    $user = $q['user'] ?? 'Admin';
    $isPayPending = !empty($q['isPaymentPending']) ? 1 : (!empty($q['is_payment_pending']) ? 1 : 0);
    $payAmt = (float)($q['paymentAmount'] ?? ($q['payment_amount'] ?? 0));
    $shipAmt = (float)($q['shippingAmount'] ?? ($q['shipping_amount'] ?? 0));
    $payMode = $q['paymentMode'] ?? ($q['payment_mode'] ?? 'UPI');
    $advAmt = (float)($q['advancePayment'] ?? ($q['advance_payment'] ?? 0));
    $payDue = $q['paymentDueDate'] ?? ($q['payment_due_date'] ?? null);
    $payNotes = $q['paymentNotes'] ?? ($q['payment_notes'] ?? null);
    $quotedItems = $q['quotedItems'] ?? ($q['quoted_items'] ?? null);
    $cbDate = $q['callbackDate'] ?? ($q['callback_date'] ?? null);
    $cbTime = $q['callbackTime'] ?? ($q['callback_time'] ?? '11:00 AM');
    $statusHist = isset($q['statusHistory']) ? (is_array($q['statusHistory']) ? json_encode($q['statusHistory']) : $q['statusHistory']) : null;

    $customerId = $q['customer_id'] ?? ($q['customerId'] ?? null);
    $customerName = $q['customer_name'] ?? ($q['customerName'] ?? null);
    $phone = $q['phone'] ?? null;
    $whatsapp = $q['whatsapp'] ?? ($phone ?? null);
    $reason = $q['reason'] ?? ($notes ?: 'Customer not interested in products (Requested DND)');
    $dndTimestamp = $q['dnd_timestamp'] ?? date("d M Y at h:i A");

    if (!$queryId && !$customerId) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Query ID or Customer ID is required"]);
        exit;
    }

    if (!$queryId) {
        $queryId = 'Q-' . date('Y') . '-' . rand(100000, 999999);
    }

    if ($pdo) {
        ensureAutoAssignSchema($pdo);
        $startedAssignTx = false;
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
                $startedAssignTx = true;
            }
            // 1. Resolve or Create Customer in MySQL
            $cData = null;
            if ($queryId) {
                $cStmt = $pdo->prepare("SELECT `id`, `name`, `phone`, `whatsapp` FROM `customers` WHERE `id` = (SELECT `customer_id` FROM `queries` WHERE `id` = ?)");
                $cStmt->execute([$queryId]);
                $cData = $cStmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$cData && $customerId) {
                $cStmt = $pdo->prepare("SELECT `id`, `name`, `phone`, `whatsapp` FROM `customers` WHERE `id` = ?");
                $cStmt->execute([$customerId]);
                $cData = $cStmt->fetch(PDO::FETCH_ASSOC);
            }

            if (!$cData && $phone) {
                $cleanP = preg_replace('/[^0-9]/', '', $phone);
                if (strlen($cleanP) >= 7) {
                    $cStmt = $pdo->prepare("SELECT `id`, `name`, `phone`, `whatsapp` FROM `customers` WHERE REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', '') LIKE ? OR REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', '') LIKE ? LIMIT 1");
                    $cStmt->execute(['%' . substr($cleanP, -10), '%' . substr($cleanP, -10)]);
                    $cData = $cStmt->fetch(PDO::FETCH_ASSOC);
                }
            }

            if (!$cData && ($customerId || $phone || $customerName)) {
                $cid = $customerId ?: ('cust_' . (preg_replace('/[^0-9]/', '', $phone ?: '') ?: uniqid()));
                $cName = $customerName ?: 'Customer';
                $cPhone = $phone ?: '';
                $cWa = $whatsapp ?: $cPhone;
                $cCode = 'CUST-' . date('Y') . '-' . rand(1000, 9999);
                
                $pdo->prepare("
                    INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `customer_type`, `created_at`)
                    VALUES (?, ?, ?, ?, ?, 'Live WhatsApp Lead', NOW())
                    ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `phone` = VALUES(`phone`), `whatsapp` = VALUES(`whatsapp`)
                ")->execute([$cid, $cCode, $cName, $cPhone, $cWa]);
                $cData = ['id' => $cid, 'name' => $cName, 'phone' => $cPhone, 'whatsapp' => $cWa];
            }

            $cid = $cData ? $cData['id'] : ($customerId ?: null);

            // 2. Resolve or Create Query in MySQL
            $existingQ = null;
            if ($queryId) {
                $qCheck = $pdo->prepare("SELECT `id`, `customer_id`, `assigned_to` FROM `queries` WHERE `id` = ?");
                $qCheck->execute([$queryId]);
                $existingQ = $qCheck->fetch(PDO::FETCH_ASSOC);
            }
            if (!$existingQ && $cid) {
                $qCheck = $pdo->prepare("SELECT `id`, `customer_id`, `assigned_to` FROM `queries` WHERE `customer_id` = ? ORDER BY (CASE WHEN `assigned_to` IS NOT NULL AND `assigned_to` != '' AND UPPER(`assigned_to`) != 'UNASSIGNED' THEN 0 ELSE 1 END) LIMIT 1");
                $qCheck->execute([$cid]);
                $existingQ = $qCheck->fetch(PDO::FETCH_ASSOC);
            }

            // Guard: NEVER let a status update silently overwrite an existing staff owner back to UNASSIGNED
            $lockedPrevOwner = 'UNASSIGNED';
            $custAccountId = null;
            if ($cid) {
                $lockCStmt = $pdo->prepare("SELECT `assigned_to`, `account_id` FROM `customers` WHERE `id` = ? FOR UPDATE");
                $lockCStmt->execute([$cid]);
                $lockCRow = $lockCStmt->fetch(PDO::FETCH_ASSOC);
                if ($lockCRow) {
                    if (!isUnassignedValue($lockCRow['assigned_to'] ?? '')) {
                        $lockedPrevOwner = trim((string)$lockCRow['assigned_to']);
                    }
                    $custAccountId = $lockCRow['account_id'] ?? null;
                }
            }
            if (isUnassignedValue($lockedPrevOwner) && $existingQ && !isUnassignedValue($existingQ['assigned_to'] ?? '')) {
                $lockedPrevOwner = trim((string)$existingQ['assigned_to']);
            }
            if (isUnassignedValue($assignedTo) && !$allowUnassign && !isUnassignedValue($lockedPrevOwner)) {
                $assignedTo = $lockedPrevOwner;
            }
            // Permanent Staff Lock: once assigned, only Admin / Super Admin can transfer ownership to another staff member
            if (!isUnassignedValue($lockedPrevOwner) && strcasecmp((string)$assignedTo, (string)$lockedPrevOwner) !== 0) {
                $sessUser = $_SESSION['user'] ?? [];
                $sessRole = strtolower(trim((string)($sessUser['role'] ?? '')));
                $sessId = strtolower(trim((string)($sessUser['id'] ?? '')));
                $isAdminChanger = ($sessId === 'admin' || $sessRole === 'admin' || $sessRole === 'super admin' || (function_exists('isSubAdminUser') && isSubAdminUser($sessUser)));
                if (!$isAdminChanger) {
                    $assignedTo = $lockedPrevOwner;
                }
            }

            if (!$existingQ) {
                $pdo->prepare("
                    INSERT INTO `queries` (
                        `id`, `customer_id`, `assigned_to`, `status`, `status_notes`, `query_text`,
                        `is_payment_pending`, `payment_amount`, `shipping_amount`, `payment_mode`,
                        `advance_payment`, `payment_due_date`, `payment_notes`, `quoted_items`,
                        `callback_date`, `callback_time`, `status_history`, `priority`, `created_at`
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'NORMAL', NOW())
                ")->execute([
                    $queryId, $cid, $assignedTo, $status, $notes, $notes ?: 'WhatsApp Lead Enquiry',
                    $isPayPending, $payAmt, $shipAmt, $payMode,
                    $advAmt, $payDue, $payNotes, $quotedItems,
                    $cbDate, $cbTime, $statusHist
                ]);
            } else {
                $targetQId = $existingQ['id'];
                $stmt = $pdo->prepare("
                    UPDATE `queries` 
                    SET `assigned_to` = ?, `status` = ?, `status_notes` = ?,
                        `is_payment_pending` = ?, `payment_amount` = ?, `shipping_amount` = ?,
                        `payment_mode` = ?, `advance_payment` = ?, `payment_due_date` = ?,
                        `payment_notes` = ?, `quoted_items` = ?, `callback_date` = ?,
                        `callback_time` = ?,
                        `status_history` = COALESCE(?, `status_history`)
                    WHERE `id` = ?
                ");
                $stmt->execute([
                    $assignedTo, $status, $notes,
                    $isPayPending, $payAmt, $shipAmt,
                    $payMode, $advAmt, $payDue,
                    $payNotes, $quotedItems, $cbDate,
                    $cbTime, $statusHist,
                    $targetQId
                ]);
            }

            // Sync both customer and all queries for this customer atomically + record assignment history
            $prevOwner = $lockedPrevOwner;
            if ($cid) {
                $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` = ?")->execute([$assignedTo, $cid]);
                $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = ? WHERE `customer_id` = ?")->execute([$assignedTo, $status, $cid]);
                // Also sync any duplicate customer/query rows sharing the same 10-digit phone number
                $syncPhoneRaw = $phone ?: ($cData['whatsapp'] ?? ($cData['phone'] ?? ''));
                $syncPhoneDigits = preg_replace('/[^0-9]/', '', (string)$syncPhoneRaw);
                if (strlen($syncPhoneDigits) >= 10) {
                    $syncPhone10 = substr($syncPhoneDigits, -10);
                    $dupCustStmt = $pdo->prepare("SELECT `id` FROM `customers` WHERE `id` != ? AND (RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', ''), 10) = ? OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', ''), 10) = ?)");
                    $dupCustStmt->execute([$cid, $syncPhone10, $syncPhone10]);
                    $dupIds = $dupCustStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    if (!empty($dupIds)) {
                        $phMarks = implode(',', array_fill(0, count($dupIds), '?'));
                        $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` IN ($phMarks)")->execute(array_merge([$assignedTo], $dupIds));
                        $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = ? WHERE `customer_id` IN ($phMarks)")->execute(array_merge([$assignedTo, $status], $dupIds));
                    }
                }

                if ($prevOwner !== $assignedTo) {
                    $initiatedBy = $_SESSION['user']['id'] ?? ($_SESSION['user']['username'] ?? $user);
                    $transferReason = $notes !== '' ? $notes : ($q['transfer_reason'] ?? 'Manual assignment/transfer');
                    recordAssignmentHistory($pdo, $cid, $queryId, $custAccountId, $prevOwner, $assignedTo, 'MANUAL_TRANSFER', $transferReason, $initiatedBy);
                }

                // Initialize staff unread tracking for newly assigned lead if unread messages exist
                if (!empty($assignedTo) && $assignedTo !== 'UNASSIGNED') {
                    try {
                        $uStmt = $pdo->prepare("SELECT `id` FROM `users` WHERE `id` = ? OR LOWER(`username`) = LOWER(?) OR LOWER(`name`) = LOWER(?) LIMIT 1");
                        $uStmt->execute([$assignedTo, $assignedTo, $assignedTo]);
                        $stUserId = $uStmt->fetchColumn() ?: $assignedTo;
                        if (!empty($stUserId) && $stUserId !== 'admin') {
                            $curUnread = (int)$pdo->query("SELECT `unread_count` FROM `queries` WHERE `customer_id` = " . $pdo->quote($cid))->fetchColumn();
                            if ($curUnread > 0) {
                                $pdo->prepare("
                                    INSERT INTO `chat_read_status` (`user_id`, `customer_id`, `unread_count`, `updated_at`)
                                    VALUES (?, ?, ?, NOW())
                                    ON DUPLICATE KEY UPDATE `unread_count` = VALUES(`unread_count`), `updated_at` = NOW()
                                ")->execute([$stUserId, $cid, $curUnread]);
                            }
                        }
                    } catch (Exception $eAssignCRS) {}
                }
            }
            if ($queryId) {
                $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = ? WHERE `id` = ?")->execute([$assignedTo, $status, $queryId]);
                $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` = (SELECT `customer_id` FROM `queries` WHERE `id` = ?)")->execute([$assignedTo, $queryId]);
            }
            if ($startedAssignTx && $pdo->inTransaction()) {
                $pdo->commit();
            }

            // Real-time assignment sync handled strictly via MySQL crm_realtime_events (live_messages_queue.json sync removed)

            // 3. Synchronize customer DND fields and dedicated dnd_records table in MySQL
            if ($cid) {
                if ($status === 'DND') {
                    $dndTime = $dndTimestamp ?: date("d M Y at h:i A");
                    $dndReason = $reason ?: ($notes ?: 'Customer not interested in products (Requested DND)');

                    // A. Update customers table
                    $pdo->prepare("UPDATE `customers` SET `is_dnd` = 1, `dnd_reason` = ?, `dnd_notes` = ?, `dnd_marked_by` = ?, `dnd_timestamp` = ? WHERE `id` = ?")
                        ->execute([$dndReason, $notes, $user, $dndTime, $cid]);

                    // B. Upsert into dedicated dnd_records table
                    $dndCheck = $pdo->prepare("SELECT `id` FROM `dnd_records` WHERE `customer_id` = ? AND `status` = 'ACTIVE' LIMIT 1");
                    $dndCheck->execute([$cid]);
                    $activeDnd = $dndCheck->fetch(PDO::FETCH_ASSOC);

                    if ($activeDnd) {
                        $pdo->prepare("
                            UPDATE `dnd_records` 
                            SET `reason` = ?, `notes` = ?, `marked_by` = ?, `assigned_to` = ?, `dnd_timestamp` = ?, `query_id` = ?
                            WHERE `id` = ?
                        ")->execute([$dndReason, $notes, $user, $assignedTo, $dndTime, $queryId, $activeDnd['id']]);
                    } else {
                        $pdo->prepare("
                            INSERT INTO `dnd_records` (`customer_id`, `customer_name`, `phone`, `whatsapp`, `query_id`, `reason`, `notes`, `marked_by`, `assigned_to`, `status`, `dnd_timestamp`)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?)
                        ")->execute([
                            $cid,
                            $cData['name'] ?? ($customerName ?: 'Customer'),
                            $cData['phone'] ?? ($phone ?: ''),
                            $cData['whatsapp'] ?? ($whatsapp ?: ($phone ?: '')),
                            $queryId,
                            $dndReason,
                            $notes,
                            $user,
                            $assignedTo,
                            $dndTime
                        ]);
                    }
                } else {
                    // Restore from DND
                    $pdo->prepare("UPDATE `customers` SET `is_dnd` = 0 WHERE `id` = ?")->execute([$cid]);
                    $pdo->prepare("
                        UPDATE `dnd_records` 
                        SET `status` = 'REVOKED', `revoked_at` = NOW(), `revoked_by` = ? 
                        WHERE `customer_id` = ? AND `status` = 'ACTIVE'
                    ")->execute([$user, $cid]);
                }
            }

            // 4. Synchronize followups table in MySQL (terminal statuses ALWAYS close pending follow-ups first)
            $statusUpper = strtoupper(trim((string)$status));
            if ($cid && ($statusUpper === 'CONVERTED' || $statusUpper === 'RESOLVED' || $statusUpper === 'DND' || $statusUpper === 'CLOSED')) {
                $outcome = ($statusUpper === 'CONVERTED') ? 'ORDER_PLACED' : (($statusUpper === 'DND') ? 'DND' : 'RESOLVED');
                $pdo->prepare("UPDATE `followups` SET `status` = 'COMPLETED', `outcome` = ?, `outcome_notes` = ?, `completed_at` = NOW() WHERE (`customer_id` = ? OR `query_id` = ?) AND `status` = 'PENDING'")
                    ->execute([$outcome, $notes, $cid, $queryId]);
            } else if ($cid && ($statusUpper === 'FOLLOW_UP' || $statusUpper === 'PENDING' || !empty($cbDate) || $isPayPending)) {
                $fuCheck = $pdo->prepare("SELECT `id` FROM `followups` WHERE (`customer_id` = ? OR `query_id` = ?) AND `status` = 'PENDING' LIMIT 1");
                $fuCheck->execute([$cid, $queryId]);
                $existingFu = $fuCheck->fetch(PDO::FETCH_ASSOC);

                $fuDate = $cbDate ?: ($payDue ?: date('Y-m-d'));
                $fuTime = $cbTime ?: '11:00 AM';
                $fuReason = $notes ?: ($status === 'PENDING' ? 'Payment Pending follow-up' : 'Customer callback requested');
                $fuIsPay = ($status === 'PENDING' || $isPayPending) ? 1 : 0;

                if ($existingFu) {
                    $pdo->prepare("
                        UPDATE `followups`
                        SET `date_str` = ?, `time_str` = ?, `reason` = ?, `assigned_to` = ?,
                            `is_payment_pending` = ?, `payment_amount` = ?, `shipping_amount` = ?,
                            `payment_mode` = ?, `advance_payment` = ?, `payment_due_date` = ?,
                            `payment_notes` = ?, `quoted_items` = ?
                        WHERE `id` = ?
                    ")->execute([
                        $fuDate, $fuTime, $fuReason, $assignedTo,
                        $fuIsPay, $payAmt, $shipAmt,
                        $payMode, $advAmt, $payDue ?: $fuDate,
                        $payNotes ?: $notes, $quotedItems,
                        $existingFu['id']
                    ]);
                } else {
                    $newFuId = 'FU-' . date('Y') . '-' . rand(100000, 999999);
                    $pdo->prepare("
                        INSERT INTO `followups` (
                            `id`, `query_id`, `customer_id`, `customer_name`, `assigned_to`,
                            `date_str`, `time_str`, `reason`, `status`, `outcome`, `priority`,
                            `contact_channel`, `is_payment_pending`, `payment_amount`, `shipping_amount`,
                            `payment_mode`, `advance_payment`, `payment_due_date`, `payment_notes`, `quoted_items`
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', 'PENDING', 'NORMAL', 'WHATSAPP', ?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        $newFuId, $queryId, $cid, $cData['name'] ?? ($customerName ?: 'Customer'), $assignedTo,
                        $fuDate, $fuTime, $fuReason,
                        $fuIsPay, $payAmt, $shipAmt,
                        $payMode, $advAmt, $payDue ?: $fuDate,
                        $payNotes ?: $notes, $quotedItems
                    ]);
                }
            }

            // Update user active queries counter
            if ($assignedTo !== 'UNASSIGNED') {
                $pdo->prepare("
                    UPDATE `users` 
                    SET `active_queries` = (SELECT COUNT(DISTINCT `customer_id`) FROM `queries` WHERE `assigned_to` = ? AND `status` NOT IN ('RESOLVED', 'CLOSED', 'DND'))
                    WHERE `id` = ?
                ")->execute([$assignedTo, $assignedTo]);
            }

            // Audit Log
            $details = "Query {$queryId} status set to {$status} (Assigned: {$assignedTo})" . ($notes ? " | Note: {$notes}" : "");
            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'QUERY_STATUS_UPDATED', 'QUERIES', ?, ?)
            ")->execute([$user, $details, date("h:i A")]);

            // Real-Time Push via MySQL realtime outbox
            try {
                if (function_exists('publishRealtimeEvent')) {
                    publishRealtimeEvent($pdo, 'assignment_updated', [
                        'id' => 'asgn_' . uniqid(),
                        'query_id' => $queryId,
                        'customer_id' => $cid,
                        'customer_name' => $cData['name'] ?? ($customerName ?: 'Customer'),
                        'customer_phone' => $cData['phone'] ?? ($cData['whatsapp'] ?? ($phone ?: '')),
                        'account_id' => $q['account_id'] ?? ($q['accountId'] ?? 'account_1'),
                        'assigned_to' => $assignedTo,
                        'status' => $status,
                        'timestamp_epoch' => time(),
                        'created_at' => date('Y-m-d H:i:s')
                    ]);
                }
            } catch (Exception $eAsgnPush) {}

            echo json_encode(["status" => "success", "message" => "Query status and DND records successfully updated in MySQL", "notes" => $notes]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Query assignment updated locally"]);
    exit;
}

// =========================================================================
// 8B. BULK ASSIGN ENGINE & ORDER CONVERSION TRACKING
// =========================================================================

function ensureBulkAssignmentsTable($pdo) {
    if (!$pdo) return;
    static $alreadyRan = false;
    if ($alreadyRan) return;
    $alreadyRan = true;
    if (!isset($_GET['migrate']) && file_exists(__DIR__ . '/config/.db_migrated')) {
        return;
    }

    // Rate-limit heavy DDL schema inspection and cleanup writes to once per 10 minutes
    $lockFile = sys_get_temp_dir() . '/.grm_bulk_assign_maint_lock';
    if (file_exists($lockFile) && (time() - @filemtime($lockFile) < 600)) {
        return;
    }
    @touch($lockFile);

    try {
        $pdo->exec("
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
        ");
    } catch (Exception $e) {}

    // Clean up corrupted attributes entries where role permission matrices were saved as garment attributes
    try {
        $pdo->exec("DELETE FROM `attributes` WHERE `value` LIKE '{\"dashboard\"%' OR `value` LIKE '{\"bulk-assign\"%'");
        $pdo->exec("UPDATE `attributes` SET `type` = 'role_permissions' WHERE (`extra` LIKE '{\"dashboard\"%' OR `extra` LIKE '{\"bulk-assign\"%') AND `type` != 'role_permissions'");
        $pdo->exec("DELETE FROM `attributes` WHERE `type` != 'role_permissions' AND (`extra` LIKE '{\"dashboard\"%' OR `extra` LIKE '{\"bulk-assign\"%')");
    } catch (Exception $eAttrClean) {}

    // Resilient schema check: Add assigned_to, account_id, account_slot, notes, last_message, last_message_at, unread_count to customers table if not present
    try {
        $cCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $cColsLower = array_map('strtolower', $cCols);
        if (!in_array('assigned_to', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED'");
        }
        if (!in_array('account_id', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `account_id` VARCHAR(50) DEFAULT 'account_1'");
        }
        if (!in_array('account_slot', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `account_slot` VARCHAR(50) DEFAULT 'account_1'");
        }
        if (!in_array('notes', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `notes` TEXT NULL");
        }
        if (!in_array('last_message', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `last_message` TEXT NULL");
        }
        if (!in_array('last_message_at', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `last_message_at` DATETIME NULL");
        }
        if (!in_array('unread_count', $cColsLower)) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `unread_count` INT NOT NULL DEFAULT 0");
        }
    } catch (Exception $e) {}

    // Resilient schema check: Add assigned_to, account_id, account_slot, customer_name, customer_phone, last_message to queries table if not present
    try {
        $qCols = $pdo->query("SHOW COLUMNS FROM `queries`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $qColsLower = array_map('strtolower', $qCols);
        if (!in_array('assigned_to', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `assigned_to` VARCHAR(50) DEFAULT 'UNASSIGNED'");
        }
        if (!in_array('account_id', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `account_id` VARCHAR(50) DEFAULT 'account_1'");
        }
        if (!in_array('account_slot', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `account_slot` VARCHAR(50) DEFAULT 'account_1'");
        }
        if (!in_array('customer_name', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `customer_name` VARCHAR(150) NULL");
        }
        if (!in_array('customer_phone', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `customer_phone` VARCHAR(50) NULL");
        }
        if (!in_array('last_message', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `last_message` TEXT NULL");
        }
        if (!in_array('query_text', $qColsLower)) {
            $pdo->exec("ALTER TABLE `queries` ADD COLUMN `query_text` TEXT NULL");
        }
    } catch (Exception $e) {}

    // Auto-heal missing queries for any customer in customers table
    try {
        $missingStmt = $pdo->query("
            SELECT c.id, c.name, c.phone, c.last_message, c.created_at,
                   COALESCE(NULLIF(c.assigned_to, ''), 'UNASSIGNED') as assigned_to,
                   COALESCE(NULLIF(c.account_id, ''), 'account_1') as account_id
            FROM `customers` c
            WHERE NOT EXISTS (SELECT 1 FROM `queries` q WHERE q.customer_id = c.id)
              AND (c.is_dnd = 0 OR c.is_dnd IS NULL)
              AND c.name != 'System'
              AND c.name NOT LIKE 'WhatsApp Linked%'
            LIMIT 100
        ");
        $missing = $missingStmt ? $missingStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if (!empty($missing)) {
            $insQ = $pdo->prepare("
                INSERT INTO `queries` (`id`, `customer_id`, `assigned_to`, `status`, `priority`, `query_text`, `last_message`, `created_at`)
                VALUES (?, ?, ?, ?, 'NORMAL', ?, ?, ?)
            ");
            foreach ($missing as $mc) {
                $cleanPhoneDigits = preg_replace('/[^0-9]/', '', $mc['phone'] ?? '');
                $qId = 'Q-' . (strlen($cleanPhoneDigits) >= 10 ? substr($cleanPhoneDigits, -10) : $mc['id']);
                $status = ($mc['assigned_to'] !== 'UNASSIGNED') ? 'ASSIGNED' : 'NEW';
                $lastMsg = !empty($mc['last_message']) ? $mc['last_message'] : 'WhatsApp Customer Enquiry';
                $createdAt = !empty($mc['created_at']) ? $mc['created_at'] : date('Y-m-d H:i:s');
                try {
                    $insQ->execute([$qId, $mc['id'], $mc['assigned_to'], $status, $lastMsg, $lastMsg, $createdAt]);
                } catch (Exception $eSingle) {}
            }
        }
    } catch (Exception $eHeal) {}
}

if ($action === 'get_unassigned_enquiries_count') {
    header('Content-Type: application/json');
    $accountId = trim($_GET['account_id'] ?? 'all');
    $accountNumber = trim($_GET['account_number'] ?? ($_GET['number'] ?? ($_GET['phone'] ?? '')));
    try {
        if (!$pdo) throw new Exception("Database unavailable");
        ensureBulkAssignmentsTable($pdo);

        $isAll = ($accountId === 'all' || empty($accountId));

        // Universal Account Slot Resolution: Build resilient aliases for the chosen line
        $aliases = [$accountId];
        if ($accountId === 'account_1' || $accountId === '1' || strtolower($accountId) === 'primary' || strpos(strtolower($accountId), 'primary') !== false || strpos($accountId, 'account_1795') === 0) {
            $aliases = array_values(array_unique(array_merge($aliases, ['account_1', '1', 'primary', 'Primary WhatsApp', 'Primary Line', 'account_1795149056956', ''])));
        } elseif (preg_match('/^account_(\d+)$/', $accountId, $m)) {
            $aliases[] = $m[1];
        } elseif (is_numeric($accountId)) {
            $aliases[] = 'account_' . $accountId;
        }
        if (!empty($accountNumber)) {
            $cleanNum = preg_replace('/[^0-9]/', '', $accountNumber);
            if (strlen($cleanNum) >= 10) {
                $aliases[] = substr($cleanNum, -10);
            }
        }
        $aliases = array_values(array_unique(array_filter($aliases, function($a) { return $a !== null; })));
        if (in_array('account_1', $aliases) && !in_array('', $aliases)) {
            $aliases[] = '';
        }

        if ($isAll) {
            $stmt = $pdo->query("
                SELECT COUNT(DISTINCT candidate_id) as unassigned_count,
                       MIN(created_at) as oldest_enquiry,
                       MAX(created_at) as newest_enquiry
                FROM (
                    SELECT COALESCE(
                               NULLIF(RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(q.customer_phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10), ''),
                               NULLIF(q.customer_id, ''),
                               q.id
                           ) as candidate_id, q.created_at
                    FROM `queries` q
                    LEFT JOIN `customers` c ON (
                        q.customer_id = c.id OR 
                        (LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(q.customer_phone, ' ', ''), '+', ''), '-', ''), '(', '')) >= 10 AND
                         RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(q.customer_phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10) = RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10))
                    )
                    WHERE (q.assigned_to = 'UNASSIGNED' OR q.assigned_to IS NULL OR q.assigned_to = '' OR q.assigned_to = 'unassigned')
                      AND q.status NOT IN ('RESOLVED', 'CLOSED', 'DND')
                      AND (c.is_dnd = 0 OR c.is_dnd IS NULL)

                    UNION

                    SELECT COALESCE(
                               NULLIF(RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10), ''),
                               c.id
                           ) as candidate_id, COALESCE(c.created_at, NOW()) as created_at
                    FROM `customers` c
                    WHERE (c.assigned_to = 'UNASSIGNED' OR c.assigned_to IS NULL OR c.assigned_to = '' OR c.assigned_to = 'unassigned')
                      AND (c.is_dnd = 0 OR c.is_dnd IS NULL)
                      AND c.name != 'System'
                      AND c.name NOT LIKE 'WhatsApp Linked%'
                      AND c.id NOT IN (
                          SELECT customer_id FROM `queries`
                          WHERE customer_id IS NOT NULL AND customer_id != ''
                      )
                      AND (c.phone IS NULL OR c.phone = '' OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10) NOT IN (
                          SELECT RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10)
                          FROM `queries` WHERE customer_phone IS NOT NULL AND customer_phone != ''
                      ))
                ) u
            ");
        } else {
            $existingQCols = [];
            try {
                $existingQCols = $pdo->query("SHOW COLUMNS FROM `queries`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            } catch (Exception $e) {}
            $existingCCols = [];
            try {
                $existingCCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            } catch (Exception $e) {}

            $qColsLower = array_map('strtolower', $existingQCols);
            $cColsLower = array_map('strtolower', $existingCCols);

            $qAccParts = [];
            if (in_array('account_id', $qColsLower)) $qAccParts[] = "NULLIF(q.account_id, '')";
            if (in_array('account_slot', $qColsLower)) $qAccParts[] = "NULLIF(q.account_slot, '')";
            $qAccParts[] = "NULLIF((SELECT m.account_id FROM `messages` m WHERE m.customer_id = q.customer_id AND m.account_id IS NOT NULL AND m.account_id != '' ORDER BY m.id DESC LIMIT 1), '')";
            if (in_array('account_id', $cColsLower)) {
                $qAccParts[] = "NULLIF((SELECT c2.account_id FROM `customers` c2 WHERE c2.id = q.customer_id AND c2.account_id IS NOT NULL AND c2.account_id != '' LIMIT 1), '')";
            }
            $qAccParts[] = "'account_1'";
            $coalesceQ = implode(",\n                               ", $qAccParts);

            $cAccExpr = in_array('account_id', $cColsLower) ? "COALESCE(NULLIF(c.account_id, ''), 'account_1')" : "'account_1'";

            $inMarks = !empty($aliases) ? implode(',', array_fill(0, count($aliases), '?')) : "'account_1'";
            $stmt = $pdo->prepare("
                SELECT COUNT(DISTINCT candidate_id) as unassigned_count,
                       MIN(created_at) as oldest_enquiry,
                       MAX(created_at) as newest_enquiry
                FROM (
                    SELECT COALESCE(
                               NULLIF(RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(q.customer_phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10), ''),
                               NULLIF(q.customer_id, ''),
                               q.id
                           ) as candidate_id, q.created_at,
                           COALESCE(
                               {$coalesceQ}
                           ) as effective_account
                    FROM `queries` q
                    LEFT JOIN `customers` c ON (
                        q.customer_id = c.id OR 
                        (LENGTH(REPLACE(REPLACE(REPLACE(REPLACE(q.customer_phone, ' ', ''), '+', ''), '-', ''), '(', '')) >= 10 AND
                         RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(q.customer_phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10) = RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10))
                    )
                    WHERE (q.assigned_to = 'UNASSIGNED' OR q.assigned_to IS NULL OR q.assigned_to = '' OR q.assigned_to = 'unassigned')
                      AND q.status NOT IN ('RESOLVED', 'CLOSED', 'DND')
                      AND (c.is_dnd = 0 OR c.is_dnd IS NULL)

                    UNION

                    SELECT COALESCE(
                               NULLIF(RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10), ''),
                               c.id
                           ) as candidate_id, COALESCE(c.created_at, NOW()) as created_at,
                           {$cAccExpr} as effective_account
                    FROM `customers` c
                    WHERE (c.assigned_to = 'UNASSIGNED' OR c.assigned_to IS NULL OR c.assigned_to = '' OR c.assigned_to = 'unassigned')
                      AND (c.is_dnd = 0 OR c.is_dnd IS NULL)
                      AND c.name != 'System'
                      AND c.name NOT LIKE 'WhatsApp Linked%'
                      AND c.id NOT IN (
                          SELECT customer_id FROM `queries`
                          WHERE customer_id IS NOT NULL AND customer_id != ''
                      )
                      AND (c.phone IS NULL OR c.phone = '' OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10) NOT IN (
                          SELECT RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone, ' ', ''), '+', ''), '-', ''), '(', ''), 10)
                          FROM `queries` WHERE customer_phone IS NOT NULL AND customer_phone != ''
                      ))
                ) u
                WHERE u.effective_account IN ({$inMarks}) OR u.effective_account IS NULL
            ");
            $stmt->execute(!empty($aliases) ? $aliases : []);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        echo json_encode([
            "status" => "success",
            "account_id" => $accountId,
            "count" => intval($row['unassigned_count'] ?? 0),
            "oldest" => $row['oldest_enquiry'] ?? null,
            "newest" => $row['newest_enquiry'] ?? null
        ]);
    } catch (Exception $e) {
        $fallbackCount = 0;
        try {
            if ($pdo) {
                $fallbackCount = (int)$pdo->query("
                    SELECT COUNT(DISTINCT q.id) 
                    FROM `queries` q 
                    WHERE (q.assigned_to = 'UNASSIGNED' OR q.assigned_to IS NULL OR q.assigned_to = '' OR q.assigned_to = 'unassigned') 
                      AND q.status NOT IN ('RESOLVED', 'CLOSED', 'DND')
                ")->fetchColumn();
            }
        } catch (Exception $eFb) {}
        echo json_encode([
            "status" => "success",
            "account_id" => $accountId,
            "count" => $fallbackCount,
            "oldest" => null,
            "newest" => null
        ]);
    }
    exit;
}

if ($action === 'execute_bulk_assign' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?: [];

    $accountId = trim($data['account_id'] ?? 'account_1');
    $accountName = trim($data['account_name'] ?? 'Primary Line');
    $accountNumber = trim($data['account_number'] ?? '');
    $assignCount = max(1, intval($data['assign_count'] ?? 10));
    $sortOrder = strtoupper(trim($data['sort_order'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
    $staffId = trim($data['staff_id'] ?? '');
    $staffName = trim($data['staff_name'] ?? 'Staff Member');
    $staffPhone = trim($data['staff_phone'] ?? '');
    $user = trim($data['user'] ?? 'Super Admin');
    $clientCandidates = $data['candidate_leads'] ?? [];

    if (empty($staffId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Please select a valid staff member"]);
        exit;
    }

    try {
        if (!$pdo) throw new Exception("Database unavailable");
        ensureBulkAssignmentsTable($pdo);

        $isAll = ($accountId === 'all' || empty($accountId));

        // Universal Account Slot Resolution
        $aliases = [$accountId];
        if ($accountId === 'account_1' || $accountId === '1' || strtolower($accountId) === 'primary' || strpos(strtolower($accountId), 'primary') !== false || strpos($accountId, 'account_1795') === 0) {
            $aliases = array_values(array_unique(array_merge($aliases, ['account_1', '1', 'primary', 'Primary WhatsApp', 'Primary Line', 'account_1795149056956', ''])));
        } elseif (preg_match('/^account_(\d+)$/', $accountId, $m)) {
            $aliases[] = $m[1];
        } elseif (is_numeric($accountId)) {
            $aliases[] = 'account_' . $accountId;
        }
        if (!empty($accountNumber)) {
            $cleanNum = preg_replace('/[^0-9]/', '', $accountNumber);
            if (strlen($cleanNum) >= 10) {
                $aliases[] = substr($cleanNum, -10);
            }
        }
        $aliases = array_values(array_unique(array_filter($aliases, function($a) { return $a !== null; })));
        if (in_array('account_1', $aliases) && !in_array('', $aliases)) {
            $aliases[] = '';
        }

        $existingQCols = [];
        try {
            $existingQCols = $pdo->query("SHOW COLUMNS FROM `queries`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Exception $e) {}
        $existingCCols = [];
        try {
            $existingCCols = $pdo->query("SHOW COLUMNS FROM `customers`")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Exception $e) {}

        $qColsLower = array_map('strtolower', $existingQCols);
        $cColsLower = array_map('strtolower', $existingCCols);

        $candidates = [];

        // Check if frontend provided candidate leads identified directly in CRM_STATE
        if (!empty($clientCandidates) && is_array($clientCandidates)) {
            foreach ($clientCandidates as $cc) {
                $cId = trim($cc['customer_id'] ?? ($cc['id'] ?? ''));
                $qId = trim($cc['query_id'] ?? ($cc['id'] ?? ''));
                $cName = trim($cc['customer_name'] ?? ($cc['name'] ?? 'Customer'));
                $cPhone = trim($cc['customer_phone'] ?? ($cc['phone'] ?? ''));
                $cAcc = trim($cc['account_id'] ?? $accountId);

                if (!empty($cId) || !empty($qId) || !empty($cPhone)) {
                    $candidates[] = [
                        'id' => !empty($qId) ? $qId : ('Q-' . ($cId ?: preg_replace('/[^0-9]/', '', $cPhone))),
                        'customer_id' => !empty($cId) ? $cId : ('cust_' . preg_replace('/[^0-9]/', '', $cPhone)),
                        'customer_name' => $cName,
                        'customer_phone' => $cPhone,
                        'account_id' => $cAcc,
                        'created_at' => date('Y-m-d H:i:s')
                    ];
                }
                if (count($candidates) >= $assignCount) break;
            }
        }

        // Fetch candidate unassigned queries from MySQL if client list was empty
        if (empty($candidates)) {
            if (!$isAll) {
                $qAccParts = [];
                if (in_array('account_id', $qColsLower)) $qAccParts[] = "NULLIF(q.account_id, '')";
                if (in_array('account_slot', $qColsLower)) $qAccParts[] = "NULLIF(q.account_slot, '')";
                $qAccParts[] = "NULLIF((SELECT m.account_id FROM `messages` m WHERE m.customer_id = q.customer_id AND m.account_id IS NOT NULL AND m.account_id != '' ORDER BY m.id DESC LIMIT 1), '')";
                if (in_array('account_id', $cColsLower)) {
                    $qAccParts[] = "NULLIF((SELECT c2.account_id FROM `customers` c2 WHERE c2.id = q.customer_id AND c2.account_id IS NOT NULL AND c2.account_id != '' LIMIT 1), '')";
                }
                $qAccParts[] = "'account_1'";
                $coalesceQ = implode(",\n                               ", $qAccParts);

                $cAccExpr = in_array('account_id', $cColsLower) ? "COALESCE(NULLIF(c.account_id, ''), 'account_1')" : "'account_1'";

                $inMarks = implode(',', array_fill(0, count($aliases), '?'));
                $sql = "
                    SELECT candidate_id as id, customer_id, created_at, customer_name, customer_phone
                    FROM (
                        SELECT q.id as candidate_id, q.customer_id, q.created_at,
                               c.name as customer_name, c.phone as customer_phone,
                               COALESCE(
                                   {$coalesceQ}
                               ) as effective_account
                        FROM `queries` q
                        LEFT JOIN `customers` c ON q.customer_id = c.id
                        WHERE (q.assigned_to = 'UNASSIGNED' OR q.assigned_to IS NULL OR q.assigned_to = '' OR q.assigned_to = 'unassigned')
                          AND (c.assigned_to IS NULL OR c.assigned_to = '' OR UPPER(c.assigned_to) = 'UNASSIGNED')
                          AND q.status NOT IN ('RESOLVED', 'CLOSED', 'DND')
                          AND (c.is_dnd = 0 OR c.is_dnd IS NULL)

                        UNION

                        SELECT CONCAT('Q-', c.id) as candidate_id, c.id as customer_id, COALESCE(c.created_at, NOW()) as created_at,
                               c.name as customer_name, c.phone as customer_phone,
                               {$cAccExpr} as effective_account
                        FROM `customers` c
                        WHERE (c.assigned_to = 'UNASSIGNED' OR c.assigned_to IS NULL OR c.assigned_to = '' OR c.assigned_to = 'unassigned')
                          AND (c.is_dnd = 0 OR c.is_dnd IS NULL)
                          AND c.name != 'System'
                          AND c.name NOT LIKE 'WhatsApp Linked%'
                          AND NOT EXISTS (
                              SELECT 1 FROM `queries` q_sub
                              WHERE q_sub.customer_id = c.id
                                AND q_sub.assigned_to IS NOT NULL
                                AND q_sub.assigned_to != ''
                                AND q_sub.assigned_to != 'UNASSIGNED'
                                AND q_sub.assigned_to != 'unassigned'
                          )
                    ) u
                    WHERE (u.effective_account IN ({$inMarks}) OR u.effective_account IS NULL)
                    ORDER BY created_at {$sortOrder}
                    LIMIT " . intval($assignCount);
                $stmt = $pdo->prepare($sql);
                $stmt->execute($aliases);
                $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
            }

            // Resilient global fallback if line query returned empty
            if (empty($candidates)) {
                $sql = "
                    SELECT candidate_id as id, customer_id, created_at, customer_name, customer_phone
                    FROM (
                        SELECT q.id as candidate_id, q.customer_id, q.created_at,
                               c.name as customer_name, c.phone as customer_phone
                        FROM `queries` q
                        LEFT JOIN `customers` c ON q.customer_id = c.id
                        WHERE (q.assigned_to = 'UNASSIGNED' OR q.assigned_to IS NULL OR q.assigned_to = '' OR q.assigned_to = 'unassigned')
                          AND (c.assigned_to IS NULL OR c.assigned_to = '' OR UPPER(c.assigned_to) = 'UNASSIGNED')
                          AND q.status NOT IN ('RESOLVED', 'CLOSED', 'DND')
                          AND (c.is_dnd = 0 OR c.is_dnd IS NULL)

                        UNION

                        SELECT CONCAT('Q-', c.id) as candidate_id, c.id as customer_id, COALESCE(c.created_at, NOW()) as created_at,
                               c.name as customer_name, c.phone as customer_phone
                        FROM `customers` c
                        WHERE (c.assigned_to = 'UNASSIGNED' OR c.assigned_to IS NULL OR c.assigned_to = '' OR c.assigned_to = 'unassigned')
                          AND (c.is_dnd = 0 OR c.is_dnd IS NULL)
                          AND c.name != 'System'
                          AND c.name NOT LIKE 'WhatsApp Linked%'
                          AND NOT EXISTS (
                              SELECT 1 FROM `queries` q_sub
                              WHERE q_sub.customer_id = c.id
                                AND q_sub.assigned_to IS NOT NULL
                                AND q_sub.assigned_to != ''
                                AND q_sub.assigned_to != 'UNASSIGNED'
                                AND q_sub.assigned_to != 'unassigned'
                          )
                    ) u
                    ORDER BY created_at {$sortOrder}
                    LIMIT " . intval($assignCount);
                $stmt = $pdo->query($sql);
                $candidates = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            }
        }

        if (empty($candidates)) {
            echo json_encode([
                "status" => "warning",
                "message" => "No unassigned inquiries available for the selected account.",
                "assigned_count" => 0
            ]);
            exit;
        }

        // Phase 3: Single Atomic PDO Transaction Execution
        $pdo->beginTransaction();
        try {
            $queryIds = [];
            $customerIds = [];
            $hasQUpdatedAt = in_array('updated_at', $qColsLower);
            $hasCUpdatedAt = in_array('updated_at', $cColsLower);

            foreach ($candidates as $cand) {
                $cid = $cand['customer_id'];
                $qid = $cand['id'];
                $cName = $cand['customer_name'] ?? 'Customer';
                $cPhone = $cand['customer_phone'] ?? '';
                $candAcc = $cand['account_id'] ?? $accountId;

                // Protect existing owner: never overwrite a customer/phone already assigned to another staff member
                $lockedOwner = findExistingPhoneOwner($pdo, $cid, $cPhone);
                if (!empty($lockedOwner) && strcasecmp($lockedOwner, $staffId) !== 0) {
                    if (!empty($qid)) {
                        $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = IF(UPPER(COALESCE(`status`,'NEW')) IN ('RESOLVED','CONVERTED','DND','CLOSED'), `status`, 'ASSIGNED') WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")->execute([$lockedOwner, $qid]);
                    }
                    if (!empty($cid)) {
                        $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` = ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")->execute([$lockedOwner, $cid]);
                    }
                    continue;
                }
                $customerIds[] = $cid;

                // Ensure customer exists in customers table
                $checkC = $pdo->prepare("SELECT id FROM `customers` WHERE `id` = ? OR `phone` = ? OR `whatsapp` = ? LIMIT 1");
                $checkC->execute([$cid, $cPhone, $cPhone]);
                $existingC = $checkC->fetch(PDO::FETCH_ASSOC);

                if ($existingC) {
                    $cid = $existingC['id'];
                    $cUpdSql = $hasCUpdatedAt 
                        ? "UPDATE `customers` SET `assigned_to` = ?, `updated_at` = NOW() WHERE `id` = ?"
                        : "UPDATE `customers` SET `assigned_to` = ? WHERE `id` = ?";
                    $pdo->prepare($cUpdSql)->execute([$staffId, $cid]);
                } else if (!empty($cid)) {
                    try {
                        $pdo->prepare("
                            INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `customer_type`, `assigned_to`, `account_id`, `created_at`)
                            VALUES (?, ?, ?, ?, ?, 'Live WhatsApp Lead', ?, ?, NOW())
                        ")->execute([$cid, 'CUST-' . date('Y') . '-' . rand(100, 999), $cName, $cPhone, $cPhone, $staffId, $candAcc]);
                    } catch (Exception $eCIns) {}
                }

                // Ensure query exists in queries table
                $checkQ = $pdo->prepare("SELECT id FROM `queries` WHERE `id` = ? OR `customer_id` = ? LIMIT 1");
                $checkQ->execute([$qid, $cid]);
                $existingQ = $checkQ->fetch(PDO::FETCH_ASSOC);

                if ($existingQ) {
                    $actualQId = $existingQ['id'];
                    $qUpdSql = $hasQUpdatedAt
                        ? "UPDATE `queries` SET `assigned_to` = ?, `status` = 'ASSIGNED', `updated_at` = NOW() WHERE `id` = ?"
                        : "UPDATE `queries` SET `assigned_to` = ?, `status` = 'ASSIGNED' WHERE `id` = ?";
                    $pdo->prepare($qUpdSql)->execute([$staffId, $actualQId]);
                    $queryIds[] = $actualQId;
                } else {
                    $actualQId = $qid ?: ('Q-' . $cid);
                    $insCols = ['id', 'customer_id', 'assigned_to', 'status', 'priority', 'query_text', 'last_message', 'created_at'];
                    $insPlaceholders = ['?', '?', '?', "'ASSIGNED'", "'NORMAL'", "'WhatsApp Customer Enquiry'", "'WhatsApp Customer Enquiry'", 'NOW()'];
                    $insParams = [$actualQId, $cid, $staffId];

                    if (in_array('account_id', $qColsLower)) {
                        $insCols[] = 'account_id';
                        $insPlaceholders[] = '?';
                        $insParams[] = $candAcc;
                    }
                    if (in_array('account_slot', $qColsLower)) {
                        $insCols[] = 'account_slot';
                        $insPlaceholders[] = '?';
                        $insParams[] = $candAcc;
                    }
                    if (in_array('customer_name', $qColsLower)) {
                        $insCols[] = 'customer_name';
                        $insPlaceholders[] = '?';
                        $insParams[] = $cName;
                    }
                    if (in_array('customer_phone', $qColsLower)) {
                        $insCols[] = 'customer_phone';
                        $insPlaceholders[] = '?';
                        $insParams[] = $cPhone;
                    }
                    $colSql = implode('`, `', $insCols);
                    $valSql = implode(', ', $insPlaceholders);

                    $pdo->prepare("
                        INSERT INTO `queries` (`{$colSql}`)
                        VALUES ({$valSql})
                        ON DUPLICATE KEY UPDATE `assigned_to` = VALUES(`assigned_to`), `status` = 'ASSIGNED'
                    ")->execute($insParams);
                    $queryIds[] = $actualQId;
                }
            }

            $customerIds = array_values(array_unique(array_filter($customerIds)));
            $queryIds = array_values(array_unique(array_filter($queryIds)));
            $actualAssigned = count($customerIds);

            // Bidirectional Persistence: Synchronously update customers table in the same transaction
            if (!empty($customerIds)) {
                $inCMarks = implode(',', array_fill(0, count($customerIds), '?'));
                $cUpdateSql = $hasCUpdatedAt
                    ? "UPDATE `customers` SET `assigned_to` = ?, `updated_at` = NOW() WHERE `id` IN ({$inCMarks})"
                    : "UPDATE `customers` SET `assigned_to` = ? WHERE `id` IN ({$inCMarks})";
                $cUpdateStmt = $pdo->prepare($cUpdateSql);
                $cUpdateParams = array_merge([$staffId], $customerIds);
                $cUpdateStmt->execute($cUpdateParams);
            }

            // Also update customers and queries by 10-digit phone to guarantee 100% sync even with divergent ID formats
            $candPhones10 = [];
            foreach ($candidates as $cand) {
                $rawP = $cand['customer_phone'] ?? '';
                $cleanP = preg_replace('/[^0-9]/', '', $rawP);
                if (strlen($cleanP) >= 7) {
                    $candPhones10[] = substr($cleanP, -10);
                }
            }
            if (!empty($candPhones10)) {
                $candPhones10 = array_values(array_unique($candPhones10));
                foreach ($candPhones10 as $p10) {
                    try {
                        $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE (REPLACE(REPLACE(REPLACE(REPLACE(`phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(`whatsapp`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ?) AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                            ->execute([$staffId, "%$p10", "%$p10"]);
                        $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = 'ASSIGNED' WHERE REPLACE(REPLACE(REPLACE(REPLACE(`customer_phone`, ' ', ''), '+', ''), '-', ''), '(', '') LIKE ? AND (`assigned_to` IS NULL OR `assigned_to` = '' OR UPPER(`assigned_to`) = 'UNASSIGNED')")
                            ->execute([$staffId, "%$p10"]);
                    } catch (Exception $ePhSync) {}
                }
            }

            // Generate Batch Code & ID
            $batchCode = 'BA-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));
            $batchId = 'batch_' . uniqid();

            // Insert into bulk_assignments
            $insBatch = $pdo->prepare("
                INSERT INTO `bulk_assignments` 
                    (`id`, `batch_code`, `account_id`, `account_name`, `account_number`, `staff_id`, `staff_name`, `staff_phone`, `assigned_count`, `sort_order`, `customer_ids`, `query_ids`, `status`, `created_by`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', ?, NOW())
            ");
            $insBatch->execute([
                $batchId,
                $batchCode,
                $accountId,
                $accountName,
                $accountNumber,
                $staffId,
                $staffName,
                $staffPhone,
                $actualAssigned,
                $sortOrder,
                json_encode($customerIds),
                json_encode($queryIds),
                $user
            ]);

            // Update staff user active query counter
            $pdo->prepare("
                UPDATE `users` 
                SET `active_queries` = (SELECT COUNT(DISTINCT `customer_id`) FROM `queries` WHERE `assigned_to` = ? AND `status` NOT IN ('RESOLVED', 'CLOSED', 'DND'))
                WHERE `id` = ? OR `username` = ?
            ")->execute([$staffId, $staffId, $staffId]);

            // Audit Log
            $auditDetails = "Bulk assigned {$actualAssigned} customer inquiries from [{$accountName} - {$accountNumber}] to {$staffName} (Phone: {$staffPhone}) in {$sortOrder} chronological order. Batch: {$batchCode}";
            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'BULK_ASSIGN_EXECUTED', 'BULK_ASSIGN', ?, ?)
            ")->execute([$user, $auditDetails, date("h:i A")]);

            // Commit atomic transaction
            $pdo->commit();
        } catch (Exception $eTx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $eTx;
        }

        // Real-Time Push via MySQL realtime outbox
        try {
            if (function_exists('publishRealtimeEvent')) {
                $nowEpoch = time();
                foreach ($candidates as $cand) {
                    publishRealtimeEvent($pdo, 'assignment_updated', [
                        'id' => 'asgn_' . uniqid(),
                        'batch_code' => $batchCode,
                        'query_id' => $cand['id'],
                        'customer_id' => $cand['customer_id'],
                        'customer_name' => $cand['customer_name'] ?? 'Customer',
                        'customer_phone' => $cand['customer_phone'] ?? '',
                        'account_id' => $cand['account_id'] ?? $accountId,
                        'assigned_to' => $staffId,
                        'status' => 'ASSIGNED',
                        'timestamp_epoch' => $nowEpoch,
                        'created_at' => date('Y-m-d H:i:s')
                    ]);
                }
                publishRealtimeEvent($pdo, 'accounts_updated', ['last_update' => $nowEpoch]);
            }
        } catch (Exception $eQueue) {}

        echo json_encode([
            "status" => "success",
            "message" => "Successfully bulk-assigned {$actualAssigned} inquiries to {$staffName}!",
            "batch_id" => $batchId,
            "batch_code" => $batchCode,
            "assigned_count" => $actualAssigned,
            "staff_id" => $staffId,
            "staff_name" => $staffName,
            "staff_phone" => $staffPhone,
            "customer_ids" => $customerIds,
            "query_ids" => $queryIds,
            "sort_order" => $sortOrder,
            "candidate_leads" => $candidates
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_bulk_assignments') {
    header('Content-Type: application/json');
    try {
        if (!$pdo) throw new Exception("Database unavailable");
        ensureBulkAssignmentsTable($pdo);

        $stmt = $pdo->query("SELECT * FROM `bulk_assignments` ORDER BY `created_at` DESC LIMIT 100");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $batches = [];
        foreach ($rows as $r) {
            $custIds = json_decode($r['customer_ids'] ?? '[]', true) ?: [];
            $assignedCount = intval($r['assigned_count'] ?? 0);
            $convertedCount = 0;
            $convertedRevenue = 0.0;
            $ordersList = [];

            if (!empty($custIds)) {
                $inMarks = implode(',', array_fill(0, count($custIds), '?'));
                $ordStmt = $pdo->prepare("
                    SELECT `id`, `customer_id`, `customer_name`, `grand_total`, `order_status`, `created_at`
                    FROM `orders`
                    WHERE `customer_id` IN ({$inMarks}) AND `order_status` != 'CANCELLED'
                    ORDER BY `created_at` DESC
                ");
                $ordStmt->execute($custIds);
                $orders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);

                $seenCusts = [];
                foreach ($orders as $o) {
                    $cId = $o['customer_id'];
                    if (!isset($seenCusts[$cId])) {
                        $seenCusts[$cId] = true;
                        $convertedCount++;
                    }
                    $convertedRevenue += floatval($o['grand_total'] ?? 0);
                    $ordersList[] = [
                        'order_id' => $o['id'],
                        'customer_id' => $o['customer_id'],
                        'customer_name' => $o['customer_name'],
                        'grand_total' => floatval($o['grand_total']),
                        'order_status' => $o['order_status'],
                        'created_at' => $o['created_at']
                    ];
                }
            }

            $convRate = ($assignedCount > 0) ? round(($convertedCount / $assignedCount) * 100, 1) : 0.0;

            $batches[] = [
                'id' => $r['id'],
                'batch_code' => $r['batch_code'],
                'account_id' => $r['account_id'],
                'account_name' => $r['account_name'] ?: 'Primary Line',
                'account_number' => $r['account_number'] ?: '',
                'staff_id' => $r['staff_id'],
                'staff_name' => $r['staff_name'],
                'staff_phone' => $r['staff_phone'],
                'assigned_count' => $assignedCount,
                'sort_order' => $r['sort_order'],
                'customer_ids' => $custIds,
                'query_ids' => json_decode($r['query_ids'] ?? '[]', true) ?: [],
                'status' => $r['status'] ?: 'COMPLETED',
                'created_by' => $r['created_by'] ?: 'Super Admin',
                'created_at' => $r['created_at'],
                'converted_count' => $convertedCount,
                'conversion_rate' => $convRate,
                'converted_revenue' => $convertedRevenue,
                'orders' => $ordersList
            ];
        }

        echo json_encode(["status" => "success", "batches" => $batches]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage(), "batches" => []]);
    }
    exit;
}

if ($action === 'get_bulk_batch_details') {
    header('Content-Type: application/json');
    $batchId = trim($_GET['batch_id'] ?? $_GET['id'] ?? '');
    try {
        if (!$pdo) throw new Exception("Database unavailable");
        ensureBulkAssignmentsTable($pdo);

        $stmt = $pdo->prepare("SELECT * FROM `bulk_assignments` WHERE `id` = ? OR `batch_code` = ? LIMIT 1");
        $stmt->execute([$batchId, $batchId]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$batch) {
            http_response_code(404);
            echo json_encode(["status" => "error", "message" => "Batch not found"]);
            exit;
        }

        $custIds = json_decode($batch['customer_ids'] ?? '[]', true) ?: [];
        $customersDetails = [];

        if (!empty($custIds)) {
            $inMarks = implode(',', array_fill(0, count($custIds), '?'));
            $cStmt = $pdo->prepare("SELECT * FROM `customers` WHERE `id` IN ({$inMarks})");
            $cStmt->execute($custIds);
            $cRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);

            // Fetch latest queries for these customers
            $qStmt = $pdo->prepare("SELECT * FROM `queries` WHERE `customer_id` IN ({$inMarks}) ORDER BY `created_at` DESC");
            $qStmt->execute($custIds);
            $qRows = $qStmt->fetchAll(PDO::FETCH_ASSOC);
            $qMap = [];
            foreach ($qRows as $qr) {
                if (!isset($qMap[$qr['customer_id']])) $qMap[$qr['customer_id']] = $qr;
            }

            // Fetch orders for these customers
            $oStmt = $pdo->prepare("SELECT * FROM `orders` WHERE `customer_id` IN ({$inMarks}) AND `order_status` != 'CANCELLED' ORDER BY `created_at` DESC");
            $oStmt->execute($custIds);
            $oRows = $oStmt->fetchAll(PDO::FETCH_ASSOC);
            $oMap = [];
            foreach ($oRows as $or) {
                $oMap[$or['customer_id']][] = $or;
            }

            foreach ($cRows as $cust) {
                $cid = $cust['id'];
                $q = $qMap[$cid] ?? null;
                $custOrders = $oMap[$cid] ?? [];
                $hasConverted = !empty($custOrders);
                $totalOrderAmt = array_sum(array_column($custOrders, 'grand_total'));

                $customersDetails[] = [
                    'customer_id' => $cid,
                    'name' => $cust['name'],
                    'phone' => $cust['phone'] ?: ($cust['whatsapp'] ?: ''),
                    'query_id' => $q ? $q['id'] : '',
                    'query_text' => $q ? ($q['last_message'] ?: $q['query_text']) : '',
                    'status' => $q ? $q['status'] : 'ASSIGNED',
                    'has_converted' => $hasConverted,
                    'orders_count' => count($custOrders),
                    'total_order_amount' => $totalOrderAmt,
                    'orders' => $custOrders
                ];
            }
        }

        echo json_encode([
            "status" => "success",
            "batch" => $batch,
            "customers" => $customersDetails
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'edit_bulk_assignment') {
    header('Content-Type: application/json');
    try {
        if (!$pdo) throw new Exception("Database unavailable");
        ensureBulkAssignmentsTable($pdo);

        $input = file_get_contents('php://input');
        $p = json_decode($input, true) ?: [];
        $batchId = trim($p['batch_id'] ?? $_POST['batch_id'] ?? $_GET['batch_id'] ?? '');
        $newStaffId = trim($p['staff_id'] ?? $_POST['staff_id'] ?? '');
        $newStaffName = trim($p['staff_name'] ?? $_POST['staff_name'] ?? '');
        $newStaffPhone = trim($p['staff_phone'] ?? $_POST['staff_phone'] ?? '');

        if (!$batchId) throw new Exception("Batch ID is required");
        if (!$newStaffId) throw new Exception("Staff member is required");

        $stmt = $pdo->prepare("SELECT * FROM `bulk_assignments` WHERE `id` = ? OR `batch_code` = ? LIMIT 1");
        $stmt->execute([$batchId, $batchId]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$batch) throw new Exception("Batch record not found");

        $oldStaffId = $batch['staff_id'];
        $custIds = json_decode($batch['customer_ids'] ?? '[]', true) ?: [];
        $queryIds = json_decode($batch['query_ids'] ?? '[]', true) ?: [];

        $pdo->beginTransaction();

        // 1. Update bulk_assignments record
        $updBatch = $pdo->prepare("
            UPDATE `bulk_assignments` 
            SET `staff_id` = ?, `staff_name` = ?, `staff_phone` = ? 
            WHERE `id` = ?
        ");
        $updBatch->execute([$newStaffId, $newStaffName, $newStaffPhone, $batch['id']]);

        // 2. Update customers table assigned_to
        if (!empty($custIds)) {
            $inC = implode(',', array_fill(0, count($custIds), '?'));
            $pdo->prepare("UPDATE `customers` SET `assigned_to` = ? WHERE `id` IN ({$inC})")
                ->execute(array_merge([$newStaffId], $custIds));
        }

        // 3. Update queries table assigned_to
        if (!empty($queryIds)) {
            $inQ = implode(',', array_fill(0, count($queryIds), '?'));
            $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = 'ASSIGNED' WHERE `id` IN ({$inQ})")
                ->execute(array_merge([$newStaffId], $queryIds));
        }
        if (!empty($custIds)) {
            $inC = implode(',', array_fill(0, count($custIds), '?'));
            $pdo->prepare("UPDATE `queries` SET `assigned_to` = ?, `status` = 'ASSIGNED' WHERE `customer_id` IN ({$inC})")
                ->execute(array_merge([$newStaffId], $custIds));
        }

        // 4. Update users active_queries for old and new staff
        try {
            $pdo->prepare("
                UPDATE `users` 
                SET `active_queries` = (SELECT COUNT(DISTINCT `customer_id`) FROM `queries` WHERE `assigned_to` = ? AND `status` NOT IN ('RESOLVED', 'CLOSED', 'DND'))
                WHERE `id` = ? OR `username` = ?
            ")->execute([$oldStaffId, $oldStaffId, $oldStaffId]);

            $pdo->prepare("
                UPDATE `users` 
                SET `active_queries` = (SELECT COUNT(DISTINCT `customer_id`) FROM `queries` WHERE `assigned_to` = ? AND `status` NOT IN ('RESOLVED', 'CLOSED', 'DND'))
                WHERE `id` = ? OR `username` = ?
            ")->execute([$newStaffId, $newStaffId, $newStaffId]);
        } catch (Exception $eUsr) {}

        // 5. Audit log
        $user = $_SESSION['user']['name'] ?? $_SESSION['user']['username'] ?? 'Super Admin';
        $auditDetails = "Reassigned bulk batch {$batch['batch_code']} ({$batch['assigned_count']} leads) from {$batch['staff_name']} to {$newStaffName} ({$newStaffPhone}).";
        try {
            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'BULK_ASSIGN_UPDATED', 'BULK_ASSIGN', ?, ?)
            ")->execute([$user, $auditDetails, date("h:i A")]);
        } catch (Exception $eAud) {}

        $pdo->commit();

        if (function_exists('publishRealtimeEvent')) {
            publishRealtimeEvent($pdo, 'accounts_updated', ['last_update' => time(), 'batch_id' => $batch['id']]);
        }

        echo json_encode([
            "status" => "success",
            "message" => "Batch {$batch['batch_code']} reassigned to {$newStaffName} successfully!",
            "batch_id" => $batch['id'],
            "batch_code" => $batch['batch_code'],
            "staff_id" => $newStaffId,
            "staff_name" => $newStaffName,
            "staff_phone" => $newStaffPhone,
            "customer_ids" => $custIds,
            "query_ids" => $queryIds
        ]);
    } catch (Exception $e) {
        if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'delete_bulk_assignment') {
    header('Content-Type: application/json');
    try {
        if (!$pdo) throw new Exception("Database unavailable");
        ensureBulkAssignmentsTable($pdo);

        $input = file_get_contents('php://input');
        $p = json_decode($input, true) ?: [];
        $batchId = trim($p['batch_id'] ?? $_POST['batch_id'] ?? $_GET['batch_id'] ?? '');

        if (!$batchId) throw new Exception("Batch ID is required");

        $stmt = $pdo->prepare("SELECT * FROM `bulk_assignments` WHERE `id` = ? OR `batch_code` = ? LIMIT 1");
        $stmt->execute([$batchId, $batchId]);
        $batch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$batch) throw new Exception("Batch record not found");

        $staffId = $batch['staff_id'];
        $custIds = json_decode($batch['customer_ids'] ?? '[]', true) ?: [];
        $queryIds = json_decode($batch['query_ids'] ?? '[]', true) ?: [];

        $pdo->beginTransaction();

        // 1. Unassign customer records so they return to unassigned state
        if (!empty($custIds)) {
            $inC = implode(',', array_fill(0, count($custIds), '?'));
            $pdo->prepare("UPDATE `customers` SET `assigned_to` = 'UNASSIGNED' WHERE `id` IN ({$inC})")
                ->execute($custIds);
        }

        // 2. Unassign query records and reset status to 'NEW'
        if (!empty($queryIds)) {
            $inQ = implode(',', array_fill(0, count($queryIds), '?'));
            $pdo->prepare("UPDATE `queries` SET `assigned_to` = 'UNASSIGNED', `status` = 'NEW' WHERE `id` IN ({$inQ})")
                ->execute($queryIds);
        }
        if (!empty($custIds)) {
            $inC = implode(',', array_fill(0, count($custIds), '?'));
            $pdo->prepare("UPDATE `queries` SET `assigned_to` = 'UNASSIGNED', `status` = 'NEW' WHERE `customer_id` IN ({$inC})")
                ->execute($custIds);
        }

        // 3. Update staff user active query counter
        try {
            $pdo->prepare("
                UPDATE `users` 
                SET `active_queries` = (SELECT COUNT(DISTINCT `customer_id`) FROM `queries` WHERE `assigned_to` = ? AND `status` NOT IN ('RESOLVED', 'CLOSED', 'DND'))
                WHERE `id` = ? OR `username` = ?
            ")->execute([$staffId, $staffId, $staffId]);
        } catch (Exception $eUsr) {}

        // 4. Delete the bulk batch record from bulk_assignments
        $delStmt = $pdo->prepare("DELETE FROM `bulk_assignments` WHERE `id` = ?");
        $delStmt->execute([$batch['id']]);

        // 5. Real-time removal handled via crm_realtime_events (no flat live_assignments_queue.json file)

        // 6. Audit log
        $user = $_SESSION['user']['name'] ?? $_SESSION['user']['username'] ?? 'Super Admin';
        $auditDetails = "Deleted bulk batch {$batch['batch_code']} ({$batch['assigned_count']} leads assigned to {$batch['staff_name']}). Inquiries unassigned and returned to queue.";
        try {
            $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, 'BULK_ASSIGN_DELETED', 'BULK_ASSIGN', ?, ?)
            ")->execute([$user, $auditDetails, date("h:i A")]);
        } catch (Exception $eAud) {}

        $pdo->commit();

        if (function_exists('publishRealtimeEvent')) {
            publishRealtimeEvent($pdo, 'accounts_updated', ['last_update' => time(), 'batch_id' => $batch['id']]);
        }

        echo json_encode([
            "status" => "success",
            "message" => "Batch {$batch['batch_code']} deleted successfully! {$batch['assigned_count']} customer inquiries unassigned and returned to available queue.",
            "batch_id" => $batch['id'],
            "batch_code" => $batch['batch_code'],
            "customer_ids" => $custIds,
            "query_ids" => $queryIds
        ]);
    } catch (Exception $e) {
        if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}


// Dedicated direct save endpoint for DND suppression records
if ($action === 'save_dnd_record' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);
    $cid = $p['customer_id'] ?? null;
    $cName = $p['customer_name'] ?? 'Customer';
    $phone = $p['phone'] ?? '';
    $whatsapp = $p['whatsapp'] ?? $phone;
    $queryId = $p['query_id'] ?? null;
    $reason = $p['reason'] ?? 'Customer not interested in products (Requested DND)';
    $notes = $p['notes'] ?? '';
    $markedBy = $p['marked_by'] ?? 'Super Admin';
    $assignedTo = $p['assigned_to'] ?? 'UNASSIGNED';
    $status = $p['status'] ?? 'ACTIVE';
    $dndTimestamp = $p['dnd_timestamp'] ?? date("d M Y at h:i A");

    if ($pdo) {
        try {
            // Ensure customer exists in customers table
            if ($cid) {
                $checkCust = $pdo->prepare("SELECT id FROM `customers` WHERE `id` = ? LIMIT 1");
                $checkCust->execute([$cid]);
                if (!$checkCust->fetch()) {
                    $cCode = 'CUST-' . date('Y') . '-' . rand(1000, 9999);
                    $pdo->prepare("
                        INSERT INTO `customers` (`id`, `code`, `name`, `phone`, `whatsapp`, `customer_type`, `is_dnd`, `dnd_reason`, `dnd_notes`, `dnd_marked_by`, `dnd_timestamp`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, 'Live WhatsApp Lead', 1, ?, ?, ?, ?, NOW())
                        ON DUPLICATE KEY UPDATE `is_dnd` = 1, `dnd_reason` = VALUES(`dnd_reason`), `dnd_notes` = VALUES(`dnd_notes`)
                    ")->execute([$cid, $cCode, $cName, $phone, $whatsapp, $reason, $notes, $markedBy, $dndTimestamp]);
                } else {
                    $pdo->prepare("UPDATE `customers` SET `is_dnd` = 1, `dnd_reason` = ?, `dnd_notes` = ?, `dnd_marked_by` = ?, `dnd_timestamp` = ? WHERE `id` = ?")
                        ->execute([$reason, $notes, $markedBy, $dndTimestamp, $cid]);
                }
            }

            // Ensure query exists if queryId provided
            if ($queryId && $cid) {
                $checkQ = $pdo->prepare("SELECT id FROM `queries` WHERE `id` = ? LIMIT 1");
                $checkQ->execute([$queryId]);
                if (!$checkQ->fetch()) {
                    $pdo->prepare("
                        INSERT INTO `queries` (`id`, `customer_id`, `assigned_to`, `status`, `status_notes`, `query_text`, `priority`, `created_at`)
                        VALUES (?, ?, ?, 'DND', ?, ?, 'NORMAL', NOW())
                    ")->execute([$queryId, $cid, $assignedTo, $notes, $reason]);
                } else {
                    $pdo->prepare("UPDATE `queries` SET `status` = 'DND', `status_notes` = ?, `assigned_to` = ? WHERE `id` = ?")
                        ->execute([$notes, $assignedTo, $queryId]);
                }
            }

            // Upsert into dnd_records table
            $checkDnd = $pdo->prepare("SELECT id FROM `dnd_records` WHERE `customer_id` = ? AND `status` = 'ACTIVE' LIMIT 1");
            $checkDnd->execute([$cid]);
            $existing = $checkDnd->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                $pdo->prepare("
                    UPDATE `dnd_records`
                    SET `customer_name` = ?, `phone` = ?, `whatsapp` = ?, `query_id` = ?, `reason` = ?, `notes` = ?, `marked_by` = ?, `assigned_to` = ?, `dnd_timestamp` = ?
                    WHERE `id` = ?
                ")->execute([$cName, $phone, $whatsapp, $queryId, $reason, $notes, $markedBy, $assignedTo, $dndTimestamp, $existing['id']]);
            } else {
                $pdo->prepare("
                    INSERT INTO `dnd_records` (`customer_id`, `customer_name`, `phone`, `whatsapp`, `query_id`, `reason`, `notes`, `marked_by`, `assigned_to`, `status`, `dnd_timestamp`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?)
                ")->execute([$cid, $cName, $phone, $whatsapp, $queryId, $reason, $notes, $markedBy, $assignedTo, $dndTimestamp]);
            }

            echo json_encode(["status" => "success", "message" => "Customer successfully registered in MySQL dnd_records table"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
}

// Revoke DND (Reactivate customer)
if ($action === 'revoke_dnd' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);
    $cid = $p['customer_id'] ?? null;
    $queryId = $p['query_id'] ?? null;
    $user = $p['user'] ?? 'Admin';

    if ($cid && $pdo) {
        try {
            $pdo->prepare("UPDATE `customers` SET `is_dnd` = 0 WHERE `id` = ?")->execute([$cid]);
            $pdo->prepare("
                UPDATE `dnd_records` 
                SET `status` = 'REVOKED', `revoked_at` = NOW(), `revoked_by` = ? 
                WHERE `customer_id` = ? AND `status` = 'ACTIVE'
            ")->execute([$user, $cid]);

            if ($queryId) {
                $pdo->prepare("UPDATE `queries` SET `status` = 'IN_PROGRESS' WHERE `id` = ?")->execute([$queryId]);
            } else {
                $pdo->prepare("UPDATE `queries` SET `status` = 'IN_PROGRESS' WHERE `customer_id` = ? AND `status` = 'DND'")->execute([$cid]);
            }

            $details = "Customer {$cid} reactivated from DND list";
            $pdo->prepare("INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`) VALUES (?, 'DND_REVOKED', 'DND', ?, ?)")
                ->execute([$user, $details, date("h:i A")]);

            echo json_encode(["status" => "success", "message" => "Customer reactivated and DND status revoked in MySQL"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
}

if ($action === 'assign_dnd_staff' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $p = json_decode($input, true);
    $cid = $p['customer_id'] ?? null;
    $staffId = $p['staff_id'] ?? 'UNASSIGNED';
    $user = $p['user'] ?? 'Admin';
    $notes = $p['notes'] ?? '';

    if ($cid && $pdo) {
        try {
            $pdo->prepare("UPDATE `dnd_records` SET `assigned_to` = ? WHERE `customer_id` = ? AND `status` = 'ACTIVE'")
                ->execute([$staffId, $cid]);
            $pdo->prepare("UPDATE `queries` SET `assigned_to` = ? WHERE `customer_id` = ?")
                ->execute([$staffId, $cid]);
            
            $details = "DND customer {$cid} assigned to staff {$staffId}" . ($notes ? " | Note: {$notes}" : "");
            $pdo->prepare("INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`) VALUES (?, 'DND_STAFF_ASSIGNED', 'DND', ?, ?)")
                ->execute([$user, $details, date("h:i A")]);

            echo json_encode(["status" => "success", "message" => "DND staff assigned successfully in dnd_records table"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
}

if ($action === 'get_dnd_records') {
    if ($pdo) {
        $stmt = $pdo->query("SELECT * FROM `dnd_records` ORDER BY `created_at` DESC");
        echo json_encode(["status" => "success", "data" => $stmt->fetchAll()]);
        exit;
    }
}

if ($action === 'save_audit_log' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $entry = json_decode($input, true);

    if ($pdo && !empty($entry['action'])) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO `audit_logs` (`user`, `action`, `module`, `details`, `timestamp_str`)
                VALUES (?, ?, ?, ?, ?)
            ");
            $actorName = !empty($_SESSION['user']['name'])
                ? $_SESSION['user']['name']
                : (!empty($_SESSION['user']['username']) ? $_SESSION['user']['username'] : ($entry['user'] ?? 'System'));
            $stmt->execute([
                $actorName,
                $entry['action'],
                $entry['module'] ?? 'SYSTEM',
                $entry['details'] ?? '',
                $entry['timestamp'] ?? ($entry['timestamp_str'] ?? date("d M Y h:i A"))
            ]);
            echo json_encode(["status" => "success", "message" => "Audit entry logged"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Audit logged locally"]);
    exit;
}

// =========================================================================
// 9. PRODUCTION SYSTEM HEALTH CHECK ENDPOINT
// =========================================================================
if ($action === 'health_check') {
    $startTime = microtime(true);
    $health = [
        "status" => "HEALTHY",
        "service" => "GRM_CRM_BACKEND_API",
        "timestamp" => date("Y-m-d H:i:s"),
        "checks" => [
            "database" => ["status" => "UNKNOWN"],
            "bridge" => ["status" => "UNKNOWN"],
            "filesystem" => ["status" => "UP"]
        ]
    ];

    // 1. Check Database
    if ($pdo) {
        try {
            $dbStart = microtime(true);
            $stmt = $pdo->query("SELECT COUNT(*) FROM `users`");
            $userCount = $stmt->fetchColumn();
            $latency = round((microtime(true) - $dbStart) * 1000, 2);

            $tableCounts = [];
            foreach (['customers', 'products', 'orders', 'queries', 'messages'] as $tbl) {
                try {
                    $tableCounts[$tbl] = (int)$pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
                } catch (Exception $ex) {
                    $tableCounts[$tbl] = 0;
                }
            }

            $health["checks"]["database"] = [
                "status" => "UP",
                "latency_ms" => $latency,
                "counts" => $tableCounts
            ];
        } catch (Exception $e) {
            $health["status"] = "DEGRADED";
            $health["checks"]["database"] = [
                "status" => "DOWN",
                "error" => $e->getMessage()
            ];
        }
    } else {
        $health["status"] = "DEGRADED";
        $health["checks"]["database"] = [
            "status" => "DOWN",
            "error" => "No active PDO connection"
        ];
    }

    // 2. Check Node.js Baileys Bridge
    $bridgeCheckUrl = $bridgeUrl . '/api/status';
    $ch = @curl_init($bridgeCheckUrl);
    if ($ch) {
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        $bRes = curl_exec($ch);
        $bCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($bCode === 200 && $bRes) {
            $bJson = json_decode($bRes, true);
            $health["checks"]["bridge"] = [
                "status" => "UP",
                "connection" => $bJson['connection'] ?? 'ONLINE',
                "connected_number" => $bJson['connected_number'] ?? null
            ];
        } else {
            $health["checks"]["bridge"] = [
                "status" => "DOWN",
                "notice" => "Bridge offline or not responding on " . $bridgeUrl
            ];
        }
    }

    // 3. Writable Directories
    $uploadDir = __DIR__ . '/uploads';
    $health["checks"]["filesystem"]["uploads_writable"] = is_writable($uploadDir) || @mkdir($uploadDir, 0777, true);

    $health["total_latency_ms"] = round((microtime(true) - $startTime) * 1000, 2);

    if ($health["checks"]["database"]["status"] === "DOWN") {
        http_response_code(503);
    } else {
        http_response_code(200);
    }

    echo json_encode($health, JSON_PRETTY_PRINT);
    exit;
}

// =========================================================================
// 9.5. BROADCAST TEMPLATES MANAGEMENT (MYSQL DATABASE)
// =========================================================================
if ($action === 'save_broadcast_template' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $tpl = json_decode($input, true);
    $id = $tpl['id'] ?? ($tpl['key'] ?? ('tpl_' . uniqid()));
    $name = $tpl['name'] ?? ($tpl['label'] ?? 'Custom Template');
    $category = $tpl['category'] ?? 'MARKETING';
    $bodyText = $tpl['body_text'] ?? ($tpl['text'] ?? '');
    $variablesJson = !empty($tpl['variables_json']) 
        ? (is_string($tpl['variables_json']) ? $tpl['variables_json'] : json_encode($tpl['variables_json'], JSON_UNESCAPED_UNICODE))
        : (!empty($tpl['variables']) ? (is_string($tpl['variables']) ? $tpl['variables'] : json_encode($tpl['variables'], JSON_UNESCAPED_UNICODE)) : null);
    $imageUrl = $tpl['image_url'] ?? ($tpl['media_url'] ?? null);
    $buttonType = $tpl['button_type'] ?? null;
    $buttonText = $tpl['button_text'] ?? null;
    $buttonUrl = $tpl['button_url'] ?? null;
    $status = $tpl['status'] ?? 'ACTIVE';

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO `broadcast_templates` (`id`, `name`, `category`, `body_text`, `variables_json`, `image_url`, `button_type`, `button_text`, `button_url`, `status`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    `name` = VALUES(`name`),
                    `category` = VALUES(`category`),
                    `body_text` = VALUES(`body_text`),
                    `variables_json` = VALUES(`variables_json`),
                    `image_url` = VALUES(`image_url`),
                    `button_type` = VALUES(`button_type`),
                    `button_text` = VALUES(`button_text`),
                    `button_url` = VALUES(`button_url`),
                    `status` = VALUES(`status`)
            ");
            $stmt->execute([$id, $name, $category, $bodyText, $variablesJson, $imageUrl, $buttonType, $buttonText, $buttonUrl, $status]);
            echo json_encode(["status" => "success", "message" => "Broadcast template saved in database", "id" => $id]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Template saved locally"]);
    exit;
}

if ($action === 'delete_broadcast_template' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);
    $id = $data['id'] ?? ($data['key'] ?? null);
    if ($id && $pdo) {
        try {
            $stmt = $pdo->prepare("DELETE FROM `broadcast_templates` WHERE `id` = ?");
            $stmt->execute([$id]);
            echo json_encode(["status" => "success", "message" => "Template deleted from database"]);
            exit;
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(["status" => "error", "message" => $e->getMessage()]);
            exit;
        }
    }
    echo json_encode(["status" => "success", "message" => "Template deleted"]);
    exit;
}

// =========================================================================
// 10. DATABASE BACKUP & RESTORE ENGINE (MySQL Zero-Loss Snapshot & Restore)
// =========================================================================

/**
 * Pure PHP Direct Socket SMTP Mailer (RFC 2822 / RFC 2045)
 * Bypasses unauthenticated shared host mail() and delivers directly to Primary Gmail Inbox
 * Supports SSL on port 465 (Hostinger / Gmail / Brevo / Sendgrid) and TLS on port 587
 */
/**
 * Upload a base64 data URL or local image file to Cloudinary using .env credentials.
 * Returns ['success' => bool, 'secure_url' => string, 'public_id' => string, 'error' => string].
 */
function uploadImageToCloudinary($fileDataUrl, $folder = 'grm_crm/products') {
    $cloudName = getenv('CLOUDINARY_CLOUD_NAME') ?: ($_ENV['CLOUDINARY_CLOUD_NAME'] ?? '');
    $apiKey = getenv('CLOUDINARY_API_KEY') ?: ($_ENV['CLOUDINARY_API_KEY'] ?? '');
    $apiSecret = getenv('CLOUDINARY_API_SECRET') ?: ($_ENV['CLOUDINARY_API_SECRET'] ?? '');

    if ((empty($cloudName) || empty($apiKey) || empty($apiSecret)) && file_exists(__DIR__ . '/.env')) {
        foreach (file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || strpos($line, '=') === false) continue;
            list($k, $v) = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v, " \t\n\r\0\x0B\"'");
            if ($k === 'CLOUDINARY_CLOUD_NAME' && empty($cloudName)) $cloudName = $v;
            if ($k === 'CLOUDINARY_API_KEY' && empty($apiKey)) $apiKey = $v;
            if ($k === 'CLOUDINARY_API_SECRET' && empty($apiSecret)) $apiSecret = $v;
        }
    }

    if (empty($cloudName) || empty($apiKey) || empty($apiSecret)) {
        return ['success' => false, 'configured' => false, 'error' => 'Cloudinary credentials not configured'];
    }

    if (!function_exists('curl_init')) {
        return ['success' => false, 'configured' => true, 'error' => 'PHP cURL extension is not enabled'];
    }

    $timestamp = time();
    $signature = sha1("folder={$folder}&timestamp={$timestamp}" . $apiSecret);
    $endpoint = "https://api.cloudinary.com/v1_1/" . rawurlencode($cloudName) . "/image/upload";

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_POSTFIELDS => [
            'file' => $fileDataUrl,
            'folder' => $folder,
            'timestamp' => $timestamp,
            'api_key' => $apiKey,
            'signature' => $signature
        ]
    ]);
    $resp = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false || $httpCode >= 400) {
        return ['success' => false, 'configured' => true, 'error' => $curlErr ?: "Cloudinary HTTP {$httpCode}"];
    }
    $json = json_decode($resp, true);
    if (!empty($json['secure_url'])) {
        return [
            'success' => true,
            'secure_url' => $json['secure_url'],
            'public_id' => $json['public_id'] ?? ''
        ];
    }
    return ['success' => false, 'configured' => true, 'error' => $json['error']['message'] ?? 'Cloudinary upload failed'];
}

function sendDirectSmtpMail($to, $subject, $htmlBody, $plainBody = '', $smtpConfig = []) {
    $cfg = [
        'enabled' => false,
        'host' => '',
        'port' => 465,
        'encryption' => 'ssl',
        'username' => '',
        'password' => '',
        'from_email' => '',
        'from_name' => 'GRM CRM Security Shield',
        'timeout' => 8
    ];

    $cfgFile = __DIR__ . '/config/smtp_config.json';
    if (file_exists($cfgFile)) {
        $json = json_decode(file_get_contents($cfgFile), true);
        if (is_array($json)) {
            $cfg = array_merge($cfg, $json);
        }
    }

    // Direct read from .env file
    $envFile = __DIR__ . '/.env';
    if (file_exists($envFile)) {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line) || str_starts_with($line, '#')) continue;
            if (strpos($line, '=') !== false) {
                list($k, $v) = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k === 'SMTP_HOST') $cfg['host'] = $v;
                if ($k === 'SMTP_PORT') $cfg['port'] = (int)$v;
                if ($k === 'SMTP_USER' || $k === 'SMTP_USERNAME') $cfg['username'] = $v;
                if ($k === 'SMTP_PASS' || $k === 'SMTP_PASSWORD') $cfg['password'] = $v;
                if ($k === 'SMTP_FROM' || $k === 'SMTP_FROM_EMAIL') $cfg['from_email'] = $v;
                if ($k === 'SMTP_FROM_NAME') $cfg['from_name'] = $v;
                if ($k === 'SMTP_ENCRYPTION') $cfg['encryption'] = $v;
                if ($k === 'SMTP_ENABLED') $cfg['enabled'] = filter_var($v, FILTER_VALIDATE_BOOLEAN);
            }
        }
    }

    // Check environment variables / system $_SERVER
    $envHost = getenv('SMTP_HOST') ?: ($_SERVER['SMTP_HOST'] ?? ($_ENV['SMTP_HOST'] ?? ''));
    if (!empty($envHost)) $cfg['host'] = $envHost;
    $envUser = getenv('SMTP_USER') ?: (getenv('SMTP_USERNAME') ?: ($_SERVER['SMTP_USER'] ?? ($_SERVER['SMTP_USERNAME'] ?? ($_ENV['SMTP_USER'] ?? ''))));
    if (!empty($envUser)) $cfg['username'] = $envUser;
    $envPass = getenv('SMTP_PASS') ?: (getenv('SMTP_PASSWORD') ?: ($_SERVER['SMTP_PASS'] ?? ($_SERVER['SMTP_PASSWORD'] ?? ($_ENV['SMTP_PASS'] ?? ''))));
    if (!empty($envPass)) $cfg['password'] = $envPass;
    $envPort = getenv('SMTP_PORT') ?: ($_SERVER['SMTP_PORT'] ?? ($_ENV['SMTP_PORT'] ?? ''));
    if (!empty($envPort)) $cfg['port'] = (int)$envPort;
    $envFrom = getenv('SMTP_FROM') ?: (getenv('SMTP_FROM_EMAIL') ?: ($_SERVER['SMTP_FROM'] ?? ($_SERVER['SMTP_FROM_EMAIL'] ?? ($_ENV['SMTP_FROM'] ?? ''))));
    if (!empty($envFrom)) $cfg['from_email'] = $envFrom;
    $envFromName = getenv('SMTP_FROM_NAME') ?: ($_SERVER['SMTP_FROM_NAME'] ?? ($_ENV['SMTP_FROM_NAME'] ?? ''));
    if (!empty($envFromName)) $cfg['from_name'] = $envFromName;

    if (!empty($smtpConfig) && is_array($smtpConfig)) {
        $cfg = array_merge($cfg, $smtpConfig);
    }

    // If host or username or password is missing or explicitly disabled
    if ((isset($cfg['enabled']) && $cfg['enabled'] === false) || empty($cfg['host']) || empty($cfg['username']) || empty($cfg['password'])) {
        return ['success' => false, 'error' => 'SMTP credentials not configured'];
    }

    $host = trim($cfg['host']);
    $port = (int)($cfg['port'] ?: 465);
    $user = trim($cfg['username']);
    $pass = str_replace(' ', '', trim($cfg['password']));
    $fromEmail = !empty($cfg['from_email']) ? trim($cfg['from_email']) : $user;
    $fromName = !empty($cfg['from_name']) ? trim($cfg['from_name']) : 'GRM CRM Security Shield';
    $timeout = (int)($cfg['timeout'] ?: 10);

    $isSsl = ($port === 465 || strtolower($cfg['encryption'] ?? '') === 'ssl');
    $isTls = ($port === 587 || strtolower($cfg['encryption'] ?? '') === 'tls');

    $socketPrefix = $isSsl ? 'ssl://' : 'tcp://';
    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true
        ]
    ]);

    $socket = @stream_socket_client($socketPrefix . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        return ['success' => false, 'error' => "Cannot connect to SMTP server {$host}:{$port} - {$errstr} ({$errno})"];
    }

    stream_set_timeout($socket, $timeout);

    $readResp = function() use ($socket) {
        $data = '';
        while (!feof($socket)) {
            $line = fgets($socket, 515);
            if ($line === false) break;
            $data .= $line;
            if (preg_match('/^[0-9]{3}[ ]/', $line)) break;
        }
        return $data;
    };

    $sendCmd = function($cmd) use ($socket, $readResp) {
        fputs($socket, $cmd . "\r\n");
        return $readResp();
    };

    $greeting = $readResp();
    if (substr($greeting, 0, 3) !== '220') {
        fclose($socket);
        return ['success' => false, 'error' => "SMTP greeting error: " . trim($greeting)];
    }

    $ehloName = !empty($_SERVER['HTTP_HOST']) ? preg_replace('/^www\./i', '', $_SERVER['HTTP_HOST']) : 'localhost';
    $sendCmd("EHLO " . $ehloName);

    if ($isTls && !$isSsl) {
        $tlsResp = $sendCmd("STARTTLS");
        if (substr($tlsResp, 0, 3) === '220') {
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                return ['success' => false, 'error' => 'STARTTLS negotiation failed'];
            }
            $sendCmd("EHLO " . $ehloName);
        }
    }

    $authResp = $sendCmd("AUTH LOGIN");
    if (substr($authResp, 0, 3) !== '334') {
        fclose($socket);
        return ['success' => false, 'error' => "AUTH LOGIN command failed: " . trim($authResp)];
    }

    $userResp = $sendCmd(base64_encode($user));
    if (substr($userResp, 0, 3) !== '334') {
        fclose($socket);
        return ['success' => false, 'error' => "SMTP Username rejected: " . trim($userResp)];
    }

    $passResp = $sendCmd(base64_encode($pass));
    if (substr($passResp, 0, 3) !== '235') {
        fclose($socket);
        return ['success' => false, 'error' => "SMTP Authentication failed: " . trim($passResp)];
    }

    $fromResp = $sendCmd("MAIL FROM:<" . $fromEmail . ">");
    if (substr($fromResp, 0, 3) !== '250') {
        fclose($socket);
        return ['success' => false, 'error' => "MAIL FROM rejected: " . trim($fromResp)];
    }

    $toResp = $sendCmd("RCPT TO:<" . $to . ">");
    if (substr($toResp, 0, 3) !== '250') {
        fclose($socket);
        return ['success' => false, 'error' => "RCPT TO rejected: " . trim($toResp)];
    }

    $dataResp = $sendCmd("DATA");
    if (substr($dataResp, 0, 3) !== '354') {
        fclose($socket);
        return ['success' => false, 'error' => "DATA rejected: " . trim($dataResp)];
    }

    // Build standard MIME message
    $boundary = "----=_NextPart_" . md5(uniqid((string)time(), true));
    $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";
    $encodedFromName = "=?UTF-8?B?" . base64_encode($fromName) . "?=";
    $fromDomain = (strpos($fromEmail, '@') !== false) ? substr(strrchr($fromEmail, '@'), 1) : 'grmgarments.com';
    $msgId = "<" . time() . "." . bin2hex(random_bytes(8)) . "@" . $fromDomain . ">";

    $raw = "Date: " . date('r') . "\r\n";
    $raw .= "From: {$encodedFromName} <{$fromEmail}>\r\n";
    $raw .= "Reply-To: <{$fromEmail}>\r\n";
    $raw .= "To: <{$to}>\r\n";
    $raw .= "Subject: {$encodedSubject}\r\n";
    $raw .= "Message-ID: {$msgId}\r\n";
    $raw .= "X-Mailer: GRM-CRM-Mailer/3.0\r\n";
    $raw .= "MIME-Version: 1.0\r\n";
    $raw .= "Auto-Submitted: auto-generated\r\n";
    $raw .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n\r\n";

    if (!empty($plainBody)) {
        $raw .= "--{$boundary}\r\n";
        $raw .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $raw .= chunk_split(base64_encode($plainBody)) . "\r\n";
    }

    $raw .= "--{$boundary}\r\n";
    $raw .= "Content-Type: text/html; charset=UTF-8\r\n";
    $raw .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $raw .= chunk_split(base64_encode($htmlBody)) . "\r\n";
    $raw .= "--{$boundary}--\r\n";

    $sendResp = $sendCmd($raw . "\r\n.");
    $sendCmd("QUIT");
    fclose($socket);

    if (substr($sendResp, 0, 3) === '250') {
        return ['success' => true, 'message' => 'Delivered via Authenticated SMTP'];
    }
    return ['success' => false, 'error' => "SMTP Delivery Failed: " . trim($sendResp)];
}

if ($action === 'test_smtp') {
    header('Content-Type: application/json');
    $to = trim($_GET['to'] ?? 'vanaja15802@gmail.com');
    $res = sendDirectSmtpMail($to, 'GRM CRM Security - SMTP Test Delivery', '<h2>SMTP Test Successful</h2><p>This email was delivered directly to your inbox via Google Authenticated SMTP.</p>', 'SMTP Test Successful');
    echo json_encode($res);
    exit;
}

// 1. REQUEST BACKUP DOWNLOAD (Triggers Super Admin Email Verification)
if ($action === 'request_backup_download') {
    header('Content-Type: application/json');
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true) ?: [];

    $requesterId = trim($data['requester_id'] ?? 'staff');
    $requesterName = trim($data['requester_name'] ?? 'Staff Member');
    $requesterRole = trim($data['requester_role'] ?? 'Staff');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    try {
        if (!$pdo) throw new Exception("Database unavailable");

        // Ensure table exists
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

        // Resolve admin email (prioritize customizable email passed from frontend)
        $customEmail = trim($data['custom_admin_email'] ?? $data['target_email'] ?? $data['admin_email'] ?? '');
        if (!empty($customEmail) && filter_var($customEmail, FILTER_VALIDATE_EMAIL)) {
            $adminEmail = $customEmail;
        } else {
            $adminEmail = 'admin@grmgarments.com';
            $adminStmt = $pdo->query("SELECT `email` FROM `users` WHERE `role` = 'admin' OR `id` = 'admin' OR `role` LIKE '%Super Admin%' LIMIT 1");
            if ($adminStmt) {
                $row = $adminStmt->fetch(PDO::FETCH_ASSOC);
                if (!empty($row['email'])) $adminEmail = $row['email'];
            }
        }

        $requestCode = 'BK-REQ-' . strtoupper(substr(uniqid(), -6));
        $tokenApprove = bin2hex(random_bytes(24));
        $tokenReject = bin2hex(random_bytes(24));
        $nowStr = date('Y-m-d H:i:s');
        $expiresAtStr = date('Y-m-d H:i:s', time() + 3600); // 60 minutes in IST

        $stmt = $pdo->prepare("
            INSERT INTO `backup_download_requests`
            (`request_code`, `requester_id`, `requester_name`, `requester_role`, `requester_ip`, `admin_email`, `token_approve`, `token_reject`, `status`, `expires_at`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?, ?)
        ");
        $stmt->execute([
            $requestCode, $requesterId, $requesterName, $requesterRole, $ip, $adminEmail, $tokenApprove, $tokenReject, $expiresAtStr, $nowStr
        ]);

        $publicBaseUrl = defined('PHP_API_BASE') ? rtrim(PHP_API_BASE, '/') : (defined('APP_URL') ? rtrim(APP_URL, '/') : 'http://localhost:8000');
        if (!empty($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'localhost') === false && strpos($_SERVER['HTTP_HOST'], '127.0.0.1') === false) {
            $publicBaseUrl = 'https://' . $_SERVER['HTTP_HOST'];
        }

        $approveUrl = $publicBaseUrl . '/api.php?action=verify_backup_request&token=' . $tokenApprove;
        $rejectUrl = $publicBaseUrl . '/api.php?action=verify_backup_request&token=' . $tokenReject;

        // Send Email to Super Admin (Support custom subject/notes if provided)
        $customNotes = trim($data['custom_notes'] ?? $data['notes'] ?? '');
        // Clean transactional subject without spam/phishing triggers (e.g. no "Security Authorization", no "Action Required")
        $cleanSubject = !empty($data['custom_subject']) 
            ? trim($data['custom_subject']) 
            : ("GRM CRM: Database Backup Verification Code " . $requestCode);

        $hostDomain = !empty($_SERVER['HTTP_HOST']) ? preg_replace('/^www\./i', '', $_SERVER['HTTP_HOST']) : 'hostingersite.com';
        $fromEmail = "noreply@" . $hostDomain;
        $boundary = "----=_NextPart_" . md5(uniqid((string)time(), true));

        // Plain Text Fallback Body (Clean transactional format)
        $plainText = "Hello Administrator,\n\n"
            . "A request to export a complete database backup has been submitted on GRM Garments CRM.\n\n"
            . "Verification Code: {$requestCode}\n"
            . "Requester: {$requesterName} ({$requesterRole})\n"
            . "Recipient Admin: {$adminEmail}\n"
            . "IP Address: {$ip}\n"
            . "Requested At: " . date('Y-m-d H:i:s') . "\n"
            . "Valid For: 60 Minutes\n\n"
            . "To approve this export:\n{$approveUrl}\n\n"
            . "To decline this request:\n{$rejectUrl}\n\n"
            . "If you did not initiate this request, click Decline to protect your data.\n\n"
            . "GRM Garments CRM - Tirupur, Tamil Nadu\n";

        $notesHtml = !empty($customNotes) ? "<tr><td class='lbl'>Request Note:</td><td class='val'>" . htmlspecialchars($customNotes) . "</td></tr>" : "";

        $htmlMessage = "
<!DOCTYPE html>
<html>
<head>
  <meta charset='UTF-8'>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; background-color: #f8fafc; margin: 0; padding: 24px 12px; color: #1e293b; }
    .email-container { max-width: 520px; margin: 0 auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
    .brand-header { padding: 24px 28px 16px; border-bottom: 1px solid #f1f5f9; }
    .brand-title { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0; }
    .content-body { padding: 28px; font-size: 14px; line-height: 1.6; color: #334155; }
    .code-box { background: #f1f5f9; border-radius: 10px; padding: 14px 18px; margin: 20px 0; text-align: center; }
    .code-label { font-size: 11px; text-transform: uppercase; color: #64748b; font-weight: 700; letter-spacing: 0.5px; }
    .code-val { font-size: 20px; font-weight: 800; color: #0f172a; font-family: monospace; margin-top: 4px; }
    .details-table { width: 100%; border-collapse: collapse; margin: 16px 0; font-size: 13px; }
    .details-table td { padding: 6px 0; }
    .details-table .lbl { color: #64748b; width: 120px; }
    .details-table .val { color: #0f172a; font-weight: 600; }
    .actions-table { width: 100%; border-collapse: separate; border-spacing: 12px 0; margin: 24px 0 16px; }
    .btn-approve { display: block; text-align: center; background: #059669; color: #ffffff !important; padding: 12px 18px; text-decoration: none; border-radius: 10px; font-weight: 700; font-size: 13px; }
    .btn-reject { display: block; text-align: center; background: #f8fafc; color: #64748b !important; border: 1px solid #cbd5e1; padding: 12px 18px; text-decoration: none; border-radius: 10px; font-weight: 600; font-size: 13px; }
    .email-footer { padding: 20px 28px; background: #f8fafc; border-top: 1px solid #f1f5f9; font-size: 11px; color: #94a3b8; text-align: center; }
  </style>
</head>
<body>
  <div class='email-container'>
    <div class='brand-header'>
      <h2 class='brand-title'>GRM Garments CRM</h2>
    </div>
    <div class='content-body'>
      <p style='margin-top:0;'>Hello,</p>
      <p>A request to export a database backup snapshot has been submitted. Please review the details below:</p>
      
      <div class='code-box'>
        <div class='code-label'>Verification Code</div>
        <div class='code-val'>{$requestCode}</div>
      </div>

      <table class='details-table'>
        <tr><td class='lbl'>Requested By:</td><td class='val'>{$requesterName} ({$requesterRole})</td></tr>
        <tr><td class='lbl'>Recipient:</td><td class='val'>{$adminEmail}</td></tr>
        <tr><td class='lbl'>IP Address:</td><td class='val'>{$ip}</td></tr>
        <tr><td class='lbl'>Time:</td><td class='val'>" . date('Y-m-d H:i:s') . "</td></tr>
        <tr><td class='lbl'>Valid For:</td><td class='val'>60 Minutes</td></tr>
        {$notesHtml}
      </table>

      <table class='actions-table'>
        <tr>
          <td style='width:50%;'>
            <a href='{$approveUrl}' class='btn-approve' target='_blank'>Approve Backup</a>
          </td>
          <td style='width:50%;'>
            <a href='{$rejectUrl}' class='btn-reject' target='_blank'>Decline Request</a>
          </td>
        </tr>
      </table>

      <p style='font-size: 11px; color: #64748b; margin-top: 20px; line-height: 1.5;'>
        If you did not initiate this request, click Decline Request to lock export access.
      </p>
    </div>
    <div class='email-footer'>
      GRM Garments CRM &bull; Tirupur, Tamil Nadu &bull; Automated System Notification
    </div>
  </div>
</body>
</html>
";

        $mailSent = false;
        $mailMethod = 'NONE';
        $mailError = null;

        // 1. Try Authenticated Socket SMTP (SPF & DKIM verified; no unauthenticated mail() fallback)
        $smtpRes = sendDirectSmtpMail($adminEmail, $cleanSubject, $htmlMessage, $plainText);
        if (!empty($smtpRes['success'])) {
            $mailSent = true;
            $mailMethod = 'SMTP';
        } else {
            $mailError = $smtpRes['error'] ?? 'SMTP delivery failed.';
            $mailMethod = 'SMTP_FAILED';
            error_log("[GRM CRM Backup Email] SMTP delivery failed for {$adminEmail}: {$mailError}");
        }

        // 2. Dispatch Instant WhatsApp Security Authorization Link to Super Admin Phone
        $waSent = false;
        $waAdminPhone = null;
        try {
            // Find active Super Admin phone number from users table or config
            $adminUserStmt = $pdo->prepare("SELECT `phone` FROM `users` WHERE `role` IN ('Super Admin', 'admin') AND `status` = 'active' AND `phone` IS NOT NULL AND `phone` != '' ORDER BY id ASC LIMIT 1");
            $adminUserStmt->execute();
            $adminRow = $adminUserStmt->fetch(PDO::FETCH_ASSOC);
            $waAdminPhone = !empty($adminRow['phone']) ? $adminRow['phone'] : '';

            $cleanWaPhone = preg_replace('/[^0-9]/', '', $waAdminPhone);
            if (strlen($cleanWaPhone) === 10) {
                $cleanWaPhone = '91' . $cleanWaPhone;
            }

            $waAlertMsg = "🔒 *[GRM CRM SECURITY GATE]*
*Database Backup Download Authorization Request*

"
                . "A complete database export has been requested.
"
                . "• *Request Code:* `{$requestCode}`
"
                . "• *Requested By:* {$requesterName} ({$requesterRole})
"
                . "• *Target Admin:* {$adminEmail}
"
                . "• *Valid For:* 60 Minutes

"
                . "✅ *1-CLICK APPROVE:*
{$approveUrl}

"
                . "🚫 *REJECT & BLOCK:*
{$rejectUrl}

"
                . "_If you did not request this, click REJECT immediately to lock export access._";

            $bRes = curlBridgePost('/api/send', [
                'phone' => $cleanWaPhone,
                'text' => $waAlertMsg
            ], 6);

            if (!empty($bRes['http_code']) && $bRes['http_code'] >= 200 && $bRes['http_code'] < 300) {
                $waSent = true;
            }
        } catch (Exception $waEx) {
            error_log("WhatsApp backup authorization alert error: " . $waEx->getMessage());
        }

        echo json_encode([
            "success" => true,
            "status" => "success",
            "request_code" => $requestCode,
            "admin_email" => $adminEmail,
            "mail_sent" => (bool)$mailSent,
            "mail_method" => $mailMethod,
            "mail_error" => $mailError,
            "wa_sent" => (bool)$waSent,
            "wa_admin_phone" => $waAdminPhone,
            "expires_in_minutes" => 60,
            "approve_url" => $approveUrl,
            "reject_url" => $rejectUrl,
            "approve_url_preview" => $approveUrl,
            "reject_url_preview" => $rejectUrl
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["success" => false, "status" => "error", "message" => $e->getMessage(), "error" => $e->getMessage()]);
    }
    exit;
}

// 2. CHECK BACKUP REQUEST STATUS (Polled by CRM Modal)
if ($action === 'check_backup_request_status') {
    header('Content-Type: application/json');
    $code = trim($_GET['request_code'] ?? '');
    if (empty($code)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "request_code required"]);
        exit;
    }
    try {
        if (!$pdo) throw new Exception("Database unavailable");
        $stmt = $pdo->prepare("SELECT * FROM `backup_download_requests` WHERE `request_code` = ? LIMIT 1");
        $stmt->execute([$code]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$req) {
            echo json_encode(["status" => "not_found", "request_status" => "NOT_FOUND"]);
            exit;
        }

        // Check if expired with timezone-resilient safeguards
        $now = time();
        $createdTs = !empty($req['created_at']) ? strtotime($req['created_at']) : 0;
        $expiresTs = !empty($req['expires_at']) ? strtotime($req['expires_at']) : 0;

        // A request cannot expire if created within the last 60 minutes (3600 seconds)
        $isExpired = false;
        if ($expiresTs > 0 && $expiresTs < $now) {
            if ($createdTs > 0 && ($now - $createdTs) < 3600) {
                // Safeguard against server clock skew / UTC timezone mismatch
                $isExpired = false;
            } else {
                $isExpired = true;
            }
        }

        if ($req['status'] === 'PENDING' && $isExpired) {
            $pdo->prepare("UPDATE `backup_download_requests` SET `status` = 'EXPIRED' WHERE `id` = ?")->execute([$req['id']]);
            $req['status'] = 'EXPIRED';
        }

        // Accurately compute remaining seconds for modal countdown
        $remainingSecs = 0;
        if ($req['status'] === 'PENDING') {
            if ($expiresTs > $now) {
                $remainingSecs = max(0, $expiresTs - $now);
            } elseif ($createdTs > 0) {
                $remainingSecs = max(0, 3600 - ($now - $createdTs));
            } else {
                $remainingSecs = 3600;
            }
        }

        echo json_encode([
            "success" => true,
            "status" => "success",
            "request_code" => $req['request_code'],
            "request_status" => $req['status'],
            "requestStatus" => $req['status'],
            "remaining_seconds" => $remainingSecs,
            "download_token" => ($req['status'] === 'APPROVED') ? $req['download_token'] : null,
            "action_at" => $req['action_at'],
            "action_by" => $req['action_by'],
            "admin_email" => $req['admin_email'],
            "requester_name" => $req['requester_name'],
            "requester_role" => $req['requester_role'],
            "download_count" => (int)($req['download_count'] ?? 0)
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["success" => false, "status" => "error", "message" => $e->getMessage(), "error" => $e->getMessage()]);
    }
    exit;
}

// 3. VERIFY BACKUP REQUEST (Webhook accessed when Admin clicks email button)
if ($action === 'verify_backup_request') {
    // Explicitly set text/html so browser never renders raw source code with Pretty-print
    header('Content-Type: text/html; charset=UTF-8');
    $isPost = ($_SERVER['REQUEST_METHOD'] === 'POST');
    $token = trim($isPost ? ($_POST['token'] ?? '') : ($_GET['token'] ?? ''));

    function renderVerifyHtmlPage($title, $icon, $themeColor, $message, $meta = []) {
        $metaHtml = '';
        foreach ($meta as $k => $v) {
            $metaHtml .= '<div class="meta-row"><span class="meta-lbl">' . htmlspecialchars($k) . ':</span><span class="meta-val">' . htmlspecialchars((string)$v) . '</span></div>';
        }
        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$title} — GRM CRM</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&family=Material+Symbols+Outlined" rel="stylesheet">
  <style>
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: 'Plus Jakarta Sans', sans-serif; background: #0f172a; color: #0f172a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; }
    .card { width: 100%; max-width: 460px; background: #ffffff; border-radius: 24px; box-shadow: 0 25px 50px rgba(0,0,0,0.5); overflow: hidden; text-align: center; }
    .header { background: {$themeColor}; color: #ffffff; padding: 32px 20px; }
    .icon { font-size: 56px; }
    .title { font-size: 20px; font-weight: 800; margin-top: 10px; }
    .body { padding: 28px 24px; font-size: 13px; color: #334155; line-height: 1.6; }
    .meta-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 14px; padding: 14px; margin: 18px 0; text-align: left; font-size: 12px; }
    .meta-row { display: flex; justify-content: space-between; margin-bottom: 7px; }
    .meta-lbl { color: #64748b; font-weight: 600; }
    .meta-val { color: #0f172a; font-weight: 700; font-family: monospace; }
    .footer { padding: 16px; background: #f1f5f9; font-size: 11px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
  </style>
</head>
<body>
  <div class="card">
    <div class="header">
      <span class="material-symbols-outlined icon">{$icon}</span>
      <h2 class="title">{$title}</h2>
    </div>
    <div class="body">
      <p>{$message}</p>
      <div class="meta-box">
        {$metaHtml}
      </div>
      <p style="font-size: 11px; color: #64748b;">You can safely close this browser tab.</p>
    </div>
    <div class="footer">
      GRM Garments CRM &bull; Security &amp; Access Control Shield
    </div>
  </div>
</body>
</html>
HTML;
    }

    if (empty($token)) {
        renderVerifyHtmlPage("Invalid Request", "error", "#dc2626", "The verification token is missing or malformed.", ["Error" => "Missing Token"]);
        exit;
    }

    try {
        if (!$pdo) {
            renderVerifyHtmlPage("Database Error", "error", "#dc2626", "Database connection is currently unavailable.", ["Error" => "No Database Connection"]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM `backup_download_requests` WHERE `token_approve` = ? OR `token_reject` = ? LIMIT 1");
        $stmt->execute([$token, $token]);
        $req = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$req) {
            renderVerifyHtmlPage("Token Invalid", "warning", "#64748b", "This verification link is invalid or has already expired / been used.", ["Notice" => "Token Not Found"]);
            exit;
        }

        $isApprove = ($token === $req['token_approve']);
        $now = time();
        $createdTs = !empty($req['created_at']) ? strtotime($req['created_at']) : 0;
        $expiresTs = !empty($req['expires_at']) ? strtotime($req['expires_at']) : 0;

        // Timezone-resilient expiration check: Cannot expire within 60 minutes of creation
        $isExpired = false;
        if ($expiresTs > 0 && $expiresTs < $now) {
            if ($createdTs > 0 && ($now - $createdTs) < 3600) {
                $isExpired = false;
            } else {
                $isExpired = true;
            }
        }

        // Allow approval if PENDING, OR if marked EXPIRED by timezone skew within valid window
        $canProcess = ($req['status'] === 'PENDING') || ($req['status'] === 'EXPIRED' && !$isExpired);

        if ($canProcess) {
            if ($isExpired) {
                $pdo->prepare("UPDATE `backup_download_requests` SET `status` = 'EXPIRED' WHERE `id` = ?")->execute([$req['id']]);
                $req['status'] = 'EXPIRED';
            } elseif (!$isPost) {
                $actionLabel = $isApprove ? 'Confirm Approve Backup' : 'Confirm Decline Request';
                $themeColor = $isApprove ? '#059669' : '#dc2626';
                $safeToken = htmlspecialchars($token, ENT_QUOTES, 'UTF-8');
                $safeCode = htmlspecialchars($req['request_code'], ENT_QUOTES, 'UTF-8');
                $safeRequester = htmlspecialchars($req['requester_name'] . ' (' . $req['requester_role'] . ')', ENT_QUOTES, 'UTF-8');
                echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$actionLabel} — GRM CRM</title>
  <style>
    body { font-family: system-ui, -apple-system, sans-serif; background: #0f172a; color: #0f172a; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; margin: 0; }
    .card { width: 100%; max-width: 440px; background: #fff; border-radius: 20px; padding: 28px; box-shadow: 0 20px 45px rgba(0,0,0,0.45); text-align: center; }
    .btn { width: 100%; padding: 14px; border: 0; border-radius: 12px; background: {$themeColor}; color: #fff; font-size: 15px; font-weight: 700; cursor: pointer; margin-top: 16px; }
    .meta { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px; margin: 16px 0; text-align: left; font-size: 13px; }
  </style>
</head>
<body>
  <div class="card">
    <h2 style="margin-top:0;">{$actionLabel}</h2>
    <p style="color:#475569;font-size:14px;">Please confirm this database backup action:</p>
    <div class="meta">
      <div><strong>Request Code:</strong> {$safeCode}</div>
      <div><strong>Requested By:</strong> {$safeRequester}</div>
    </div>
    <form method="POST" action="api.php?action=verify_backup_request">
      <input type="hidden" name="token" value="{$safeToken}">
      <button type="submit" class="btn">{$actionLabel}</button>
    </form>
  </div>
</body>
</html>
HTML;
                exit;
            } elseif ($isApprove) {
                $downloadToken = bin2hex(random_bytes(24));
                $newExpiresAt = date('Y-m-d H:i:s', time() + 3600); // Fresh 60-minute download validity
                $nowStr = date('Y-m-d H:i:s');
                $pdo->prepare("UPDATE `backup_download_requests` SET `status` = 'APPROVED', `download_token` = ?, `expires_at` = ?, `action_at` = ?, `action_by` = ? WHERE `id` = ?")
                    ->execute([$downloadToken, $newExpiresAt, $nowStr, $req['admin_email'], $req['id']]);
                $req['status'] = 'APPROVED';
                $req['download_token'] = $downloadToken;

                // Audit log: Admin approval
                try {
                    $audit = $pdo->prepare("INSERT INTO `audit_logs` (`user`, `actor`, `action`, `action_type`, `module`, `category`, `details`, `description`, `timestamp_str`, `ip_address`, `created_at`) VALUES (?, ?, 'BACKUP_DOWNLOAD_APPROVED', 'BACKUP_DOWNLOAD_APPROVED', 'SECURITY', 'SECURITY', ?, ?, ?, ?, NOW())");
                    $desc = "Approved database backup download for staff: {$req['requester_name']} ({$req['requester_role']}) - Request Code: {$req['request_code']}";
                    $audit->execute([$req['admin_email'], $req['admin_email'], $desc, $desc, $nowStr, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
                } catch (Exception $ae) {}
            } else {
                $nowStr = date('Y-m-d H:i:s');
                $pdo->prepare("UPDATE `backup_download_requests` SET `status` = 'REJECTED', `download_token` = NULL, `action_at` = ?, `action_by` = ? WHERE `id` = ?")
                    ->execute([$nowStr, $req['admin_email'], $req['id']]);
                $req['status'] = 'REJECTED';

                // Audit log: Admin rejection
                try {
                    $audit = $pdo->prepare("INSERT INTO `audit_logs` (`user`, `actor`, `action`, `action_type`, `module`, `category`, `details`, `description`, `timestamp_str`, `ip_address`, `created_at`) VALUES (?, ?, 'BACKUP_DOWNLOAD_REJECTED', 'BACKUP_DOWNLOAD_REJECTED', 'SECURITY', 'SECURITY', ?, ?, ?, ?, NOW())");
                    $desc = "REJECTED and BLOCKED database backup download requested by staff: {$req['requester_name']} ({$req['requester_role']}) - Request Code: {$req['request_code']}";
                    $audit->execute([$req['admin_email'], $req['admin_email'], $desc, $desc, $nowStr, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
                } catch (Exception $ae) {}
            }
        }

        if ($req['status'] === 'APPROVED') {
            $directDownloadBtn = '';
            if (!empty($req['download_token'])) {
                $directUrl = "api.php?action=backup_db&download_token=" . urlencode($req['download_token']);
                $safeUrlJs = htmlspecialchars(json_encode($directUrl), ENT_QUOTES, 'UTF-8');
                $directDownloadBtn = "<div style='margin-top:18px;'><button type='button' onclick='(function(btn){var orig=btn.innerHTML;btn.disabled=true;btn.innerHTML=\"⏳ Downloading...\";fetch({$safeUrlJs}).then(function(r){if(!r.ok)throw new Error(\"HTTP \"+r.status);var cd=r.headers.get(\"Content-Disposition\")||\"\";var m=cd.match(/filename=\"?([^\";]+)\"?/i);var fn=m?m[1]:\"grm_crm_backup.json\";return r.blob().then(function(b){return{b:b,fn:fn};});}).then(function(d){var u=URL.createObjectURL(d.b);var a=document.createElement(\"a\");a.href=u;a.download=d.fn;document.body.appendChild(a);a.click();document.body.removeChild(a);setTimeout(function(){URL.revokeObjectURL(u);},1000);btn.innerHTML=\"✅ Downloaded!\";btn.disabled=false;setTimeout(function(){btn.innerHTML=orig;},3000);}).catch(function(){var f=document.createElement(\"iframe\");f.style.display=\"none\";f.src={$safeUrlJs};document.body.appendChild(f);btn.innerHTML=orig;btn.disabled=false;});})(this)' style='display:inline-block;padding:12px 24px;background:#059669;color:#ffffff;border:none;cursor:pointer;font-weight:700;border-radius:12px;font-size:13px;box-shadow:0 10px 15px -3px rgba(5,150,105,0.3);'>📥 Download Backup File (.json) Now</button></div>";
            }
            renderVerifyHtmlPage(
                "Backup Download Approved",
                "check_circle",
                "#059669",
                "You have successfully <strong>APPROVED</strong> this database backup request. The requester's CRM window will immediately begin downloading the backup file." . $directDownloadBtn,
                [
                    "Request Code" => $req['request_code'],
                    "Staff Requester" => $req['requester_name'] . " (" . $req['requester_role'] . ")",
                    "Authorized By Admin" => $req['admin_email'],
                    "Status" => "APPROVED",
                    "Recorded Time" => $req['created_at']
                ]
            );
        } elseif ($req['status'] === 'REJECTED') {
            renderVerifyHtmlPage(
                "Backup Download Blocked",
                "block",
                "#dc2626",
                "You have <strong>REJECTED &amp; BLOCKED</strong> this backup download request. Access to the database backup file has been forbidden.",
                [
                    "Request Code" => $req['request_code'],
                    "Staff Requester" => $req['requester_name'] . " (" . $req['requester_role'] . ")",
                    "Blocked By Admin" => $req['admin_email'],
                    "Status" => "REJECTED",
                    "Recorded Time" => $req['created_at']
                ]
            );
        } else {
            renderVerifyHtmlPage(
                "Request Expired",
                "history_toggle_off",
                "#d97706",
                "This authorization request is currently marked as <strong>EXPIRED</strong>. Please initiate a fresh backup authorization request from the CRM panel.",
                [
                    "Request Code" => $req['request_code'],
                    "Staff Requester" => $req['requester_name'],
                    "Status" => "EXPIRED",
                    "Recorded Time" => $req['created_at']
                ]
            );
        }
    } catch (Exception $e) {
        renderVerifyHtmlPage("System Error", "error", "#dc2626", "An unexpected error occurred: " . htmlspecialchars($e->getMessage()), ["Error" => "Exception"]);
    }
    exit;
}

// 4. DOWNLOAD DATABASE BACKUP FILE (Guarded by Approved Token)
if ($action === 'backup_db') {
    $downloadToken = trim($_GET['download_token'] ?? '');
    $isAuthorized = false;
    $authReq = null;

    if (!empty($downloadToken)) {
        try {
            $authStmt = $pdo->prepare("SELECT * FROM `backup_download_requests` WHERE `download_token` = ? AND `status` = 'APPROVED' LIMIT 1");
            $authStmt->execute([$downloadToken]);
            $authReq = $authStmt->fetch(PDO::FETCH_ASSOC);
            if ($authReq) {
                $now = time();
                $expTs = !empty($authReq['expires_at']) ? strtotime($authReq['expires_at']) : 0;
                $actTs = !empty($authReq['action_at']) ? strtotime($authReq['action_at']) : 0;
                $createdTs = !empty($authReq['created_at']) ? strtotime($authReq['created_at']) : 0;

                // Authorized if expires_at is in future OR approved within last 2 hours OR created within last 2 hours
                if (($expTs > $now) || ($actTs > 0 && ($now - $actTs) < 7200) || ($createdTs > 0 && ($now - $createdTs) < 7200)) {
                    $isAuthorized = true;
                    $newCount = intval($authReq['download_count'] ?? 0) + 1;
                    $nowStr = date('Y-m-d H:i:s');
                    $pdo->prepare("UPDATE `backup_download_requests` SET `download_count` = ?, `downloaded_at` = ? WHERE `id` = ?")->execute([$newCount, $nowStr, $authReq['id']]);

                    // Audit log: Track which admin authorized, which staff downloaded, and total download count
                    try {
                        $audit = $pdo->prepare("INSERT INTO `audit_logs` (`user`, `actor`, `action`, `action_type`, `module`, `category`, `details`, `description`, `timestamp_str`, `ip_address`, `created_at`) VALUES (?, ?, 'BACKUP_DOWNLOADED', 'DATABASE_BACKUP_EXPORTED', 'BACKUP', 'SECURITY', ?, ?, ?, ?, NOW())");
                        $desc = "Database backup downloaded by staff: {$authReq['requester_name']} ({$authReq['requester_role']}) - Authorized by Admin: {$authReq['action_by']} (Download #{$newCount}, Request Code: {$authReq['request_code']})";
                        $audit->execute([$authReq['requester_name'], $authReq['requester_name'], $desc, $desc, $nowStr, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1']);
                    } catch (Exception $ae) {}
                }
            }
        } catch (Exception $e) {}
    }

    if (!$isAuthorized) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode([
            "status" => "error",
            "message" => "Admin Email Authorization Required: Database backup cannot be downloaded without Super Admin email approval or authorization has expired/been rejected."
        ]);
        exit;
    }
    try {
        $stateResponse = [];
        $tables = [
            'users', 'whatsapp_accounts', 'customers', 'queries', 
            'messages', 'products', 'orders', 'followups', 
            'categories', 'subcategories', 'attributes', 'dnd_records', 'audit_logs'
        ];
        
        $totalRecordCount = 0;
        foreach ($tables as $t) {
            $check = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetch();
            if ($check) {
                $stmt = $pdo->query("SELECT * FROM `$t`");
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stateResponse[$t] = $rows;
                $totalRecordCount += count($rows);
            }
        }

        // Bundle uploaded product/media images into backup JSON
        $mediaFiles = [];
        $uploadsDir = __DIR__ . '/uploads';
        if (is_dir($uploadsDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadsDir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $fileInfo) {
                if (!$fileInfo->isFile()) continue;
                $ext = strtolower($fileInfo->getExtension());
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'], true)) continue;
                $relPath = 'uploads/' . str_replace('\\', '/', substr($fileInfo->getPathname(), strlen($uploadsDir) + 1));
                $rawBytes = @file_get_contents($fileInfo->getPathname());
                if ($rawBytes !== false) {
                    $mediaFiles[$relPath] = base64_encode($rawBytes);
                }
            }
        }

        $backupData = [
            "version" => "2.5.0",
            "backup_date" => date("Y-m-d H:i:s"),
            "generator" => "GRM_CRM_MYSQL_BACKUP_ENGINE",
            "database" => DB_NAME,
            "total_records" => $totalRecordCount,
            "tables" => $stateResponse,
            "media_files" => $mediaFiles
        ];

        // Audit log the backup event
        try {
            $audit = $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `description`, `created_at`) VALUES ('DATABASE_BACKUP_EXPORTED', 'BACKUP', 'Super Admin', ?, NOW())");
            $audit->execute(["Downloaded complete MySQL database snapshot ($totalRecordCount records)"]);
        } catch (Exception $ae) {}

        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="grm_crm_backup_' . date("Ymd_His") . '.json"');
        echo json_encode($backupData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "Database backup failed: " . $e->getMessage()]);
        exit;
    }
}

if ($action === 'backup_zip') {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "PHP ZipArchive extension is not enabled on this server."]);
        exit;
    }
    try {
        $tables = [
            'users', 'whatsapp_accounts', 'customers', 'queries',
            'messages', 'products', 'orders', 'followups',
            'categories', 'subcategories', 'attributes', 'dnd_records', 'audit_logs'
        ];
        $stateResponse = [];
        $totalRecordCount = 0;
        $cloudinaryRefCount = 0;

        foreach ($tables as $t) {
            $check = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($t))->fetch();
            if ($check) {
                $rows = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
                $stateResponse[$t] = $rows;
                $totalRecordCount += count($rows);
                if ($t === 'products') {
                    foreach ($rows as $r) {
                        if (!empty($r['image']) && str_contains($r['image'], 'res.cloudinary.com')) {
                            $cloudinaryRefCount++;
                        }
                    }
                }
            }
        }

        $dbPayload = [
            "version" => "2.6.0",
            "backup_date" => date("Y-m-d H:i:s"),
            "generator" => "GRM_CRM_ZIP_BACKUP_ENGINE",
            "database" => DB_NAME,
            "total_records" => $totalRecordCount,
            "tables" => $stateResponse
        ];

        $tmpZip = tempnam(sys_get_temp_dir(), 'grm_bk_') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new Exception("Failed to create temporary ZIP archive.");
        }

        $zip->addFromString('CRM_BACKUP/database.json', json_encode($dbPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $manifestFiles = [];
        $allowedDirs = ['products', 'profiles', 'documents'];
        foreach ($allowedDirs as $subDir) {
            $dirPath = __DIR__ . '/uploads/' . $subDir;
            if (!is_dir($dirPath)) continue;
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dirPath, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $fileInfo) {
                if (!$fileInfo->isFile()) continue;
                $ext = strtolower($fileInfo->getExtension());
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'pdf'], true)) continue;
                $relPath = 'uploads/' . $subDir . '/' . str_replace('\\', '/', substr($fileInfo->getPathname(), strlen($dirPath) + 1));
                $zip->addFile($fileInfo->getPathname(), 'CRM_BACKUP/' . $relPath);
                $manifestFiles[] = [
                    'path' => $relPath,
                    'size' => $fileInfo->getSize(),
                    'sha256' => hash_file('sha256', $fileInfo->getPathname())
                ];
            }
        }

        $manifest = [
            'version' => '2.6.0',
            'backup_date' => date('Y-m-d H:i:s'),
            'database' => DB_NAME,
            'total_records' => $totalRecordCount,
            'cloudinary_references' => $cloudinaryRefCount,
            'local_media_count' => count($manifestFiles),
            'files' => $manifestFiles
        ];
        $zip->addFromString('CRM_BACKUP/backup_manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="grm_crm_backup_' . date("Ymd_His") . '.zip"');
        header('Content-Length: ' . filesize($tmpZip));
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(["status" => "error", "message" => "ZIP backup failed: " . $e->getMessage()]);
        exit;
    }
}

if ($action === 'restore_zip') {
    header('Content-Type: application/json');
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "PHP ZipArchive extension is not enabled."]);
        exit;
    }
    if (empty($_FILES['backup_file']['tmp_name']) || !is_uploaded_file($_FILES['backup_file']['tmp_name'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "No ZIP backup file uploaded."]);
        exit;
    }

    $zip = new ZipArchive();
    if ($zip->open($_FILES['backup_file']['tmp_name']) !== true) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Corrupted or invalid ZIP archive."]);
        exit;
    }

    $dbJson = $zip->getFromName('CRM_BACKUP/database.json');
    if ($dbJson === false) {
        $zip->close();
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid CRM ZIP backup: CRM_BACKUP/database.json not found."]);
        exit;
    }

    if (strncmp($dbJson, "\xEF\xBB\xBF", 3) === 0) {
        $dbJson = substr($dbJson, 3);
    }
    $payload = json_decode($dbJson, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload) || empty($payload['tables'])) {
        $zip->close();
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Invalid database.json inside ZIP: " . json_last_error_msg()]);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");
        $restoredTables = [];
        $totalRestoredRows = 0;

        foreach ($payload['tables'] as $tableName => $rows) {
            if (!is_array($rows)) continue;
            $check = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($tableName))->fetch();
            if (!$check) continue;
            $pdo->exec("DELETE FROM `$tableName`;");
            if (!empty($rows)) {
                $tableColsStmt = $pdo->query("SHOW COLUMNS FROM `$tableName`");
                $existingCols = $tableColsStmt ? $tableColsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
                $cols = array_values(array_intersect(array_keys($rows[0]), $existingCols));
                if (!empty($cols)) {
                    $colList = implode("`, `", array_map(function($c) { return str_replace('`', '', $c); }, $cols));
                    $placeholders = implode(", ", array_fill(0, count($cols), "?"));
                    $insertStmt = $pdo->prepare("INSERT INTO `$tableName` (`$colList`) VALUES ($placeholders)");
                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($cols as $col) {
                            $values[] = $row[$col] ?? null;
                        }
                        $insertStmt->execute($values);
                        $totalRestoredRows++;
                    }
                }
            }
            $restoredTables[] = $tableName;
        }

        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
        $pdo->commit();

        $restoredMediaCount = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = $zip->getNameIndex($i);
            if (strpos($entryName, 'CRM_BACKUP/uploads/') !== 0 || str_ends_with($entryName, '/')) continue;
            if (strpos($entryName, '..') !== false) continue;
            $relPath = substr($entryName, strlen('CRM_BACKUP/'));
            $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'pdf'], true)) continue;
            $contents = $zip->getFromIndex($i);
            if ($contents === false) continue;
            $destPath = __DIR__ . '/' . $relPath;
            if (!is_dir(dirname($destPath))) {
                @mkdir(dirname($destPath), 0755, true);
            }
            if (@file_put_contents($destPath, $contents) !== false) {
                $restoredMediaCount++;
            }
        }
        $zip->close();

        echo json_encode([
            "status" => "success",
            "message" => "ZIP backup restored successfully!",
            "restored_tables" => $restoredTables,
            "total_rows" => $totalRestoredRows,
            "restored_media_files" => $restoredMediaCount
        ]);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
        $zip->close();
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "ZIP restore failed: " . $e->getMessage()]);
        exit;
    }
}

if ($action === 'restore_db') {
    header('Content-Type: application/json');

    // Read raw JSON body or uploaded file
    $rawInput = file_get_contents('php://input');
    if (($rawInput === false || $rawInput === '') && isset($_FILES['backup_file']['tmp_name']) && is_uploaded_file($_FILES['backup_file']['tmp_name'])) {
        $rawInput = file_get_contents($_FILES['backup_file']['tmp_name']);
    }

    if ($rawInput === false || trim($rawInput) === '') {
        $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
        $postMax = ini_get('post_max_size');
        http_response_code(400);
        if ($contentLength > 0) {
            echo json_encode([
                "status" => "error",
                "message" => "Backup payload was empty or truncated by server limits (Content-Length: {$contentLength} bytes, PHP post_max_size: {$postMax})."
            ]);
        } else {
            echo json_encode(["status" => "error", "message" => "Empty backup payload received."]);
        }
        exit;
    }

    // Strip UTF-8 BOM if present
    if (strncmp($rawInput, "\xEF\xBB\xBF", 3) === 0) {
        $rawInput = substr($rawInput, 3);
    }

    $payload = json_decode($rawInput, true);
    if (json_last_error() === JSON_ERROR_UTF16) {
        // Replace unpaired UTF-16 surrogate escapes (e.g. truncated WhatsApp emojis like \uD83D)
        $sanitized = preg_replace(
            '/\\\\u(d[89ab][0-9a-f]{2})(?!\\\\u[d][cdef][0-9a-f]{2})|(?<!\\\\u[d][89ab][0-9a-f]{2})\\\\u(d[cdef][0-9a-f]{2})/i',
            '\\uFFFD',
            $rawInput
        );
        if ($sanitized !== null) {
            $payload = json_decode($sanitized, true);
        }
    }
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Invalid backup JSON payload: " . json_last_error_msg()
        ]);
        exit;
    }

    $hasTables = isset($payload['tables']) && is_array($payload['tables']);
    $hasData = (isset($payload['data']) && is_array($payload['data'])) || (isset($payload['crm_state']) && is_array($payload['crm_state']));
    if (!$hasTables && !$hasData) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Invalid CRM backup structure: missing 'tables', 'data', or 'crm_state'."
        ]);
        exit;
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0;");

        $restoredTables = [];
        $totalRestoredRows = 0;

        // Path A: MySQL Table Dump Format
        if (isset($payload['tables']) && is_array($payload['tables'])) {
            foreach ($payload['tables'] as $tableName => $rows) {
                if (!is_array($rows)) continue;

                $check = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($tableName))->fetch();
                if (!$check) continue;

                // Truncate table cleanly
                $pdo->exec("DELETE FROM `$tableName`;");

                if (!empty($rows)) {
                    $tableColsStmt = $pdo->query("SHOW COLUMNS FROM `$tableName`");
                    $existingCols = $tableColsStmt ? $tableColsStmt->fetchAll(PDO::FETCH_COLUMN) : [];
                    $cols = array_values(array_intersect(array_keys($rows[0]), $existingCols));
                    if (empty($cols)) {
                        $restoredTables[] = $tableName;
                        continue;
                    }
                    $colList = implode("`, `", array_map(function($c) { return str_replace('`', '', $c); }, $cols));
                    $placeholders = implode(", ", array_fill(0, count($cols), "?"));

                    $insertStmt = $pdo->prepare("INSERT INTO `$tableName` (`$colList`) VALUES ($placeholders)");

                    foreach ($rows as $row) {
                        $values = [];
                        foreach ($cols as $col) {
                            $values[] = $row[$col] ?? null;
                        }
                        $insertStmt->execute($values);
                        $totalRestoredRows++;
                    }
                }
                $restoredTables[] = $tableName;
            }
        }
        // Path B: Client CRM_STATE Format
        elseif (isset($payload['data']) && is_array($payload['data'])) {
            $data = $payload['data'];

            // 1. Customers
            if (isset($data['customers']) && is_array($data['customers'])) {
                $pdo->exec("DELETE FROM `customers`;");
                $cStmt = $pdo->prepare("INSERT INTO `customers` (`id`, `name`, `whatsapp`, `phone`, `email`, `address`, `tags_json`, `is_dnd`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($data['customers'] as $c) {
                    $tags = isset($c['tags']) ? json_encode($c['tags']) : '[]';
                    $cStmt->execute([
                        $c['id'] ?? ('cust_' . time()),
                        $c['name'] ?? 'Customer',
                        $c['whatsapp'] ?? ($c['phone'] ?? ''),
                        $c['phone'] ?? ($c['whatsapp'] ?? ''),
                        $c['email'] ?? null,
                        $c['address'] ?? null,
                        $tags,
                        !empty($c['isDND']) ? 1 : 0,
                        $c['createdAt'] ?? date('Y-m-d H:i:s')
                    ]);
                    $totalRestoredRows++;
                }
                $restoredTables[] = 'customers';
            }

            // 2. Orders
            if (isset($data['orders']) && is_array($data['orders'])) {
                $pdo->exec("DELETE FROM `orders`;");
                $oStmt = $pdo->prepare("INSERT INTO `orders` (`id`, `query_id`, `customer_id`, `customer_name`, `customer_phone`, `shipping_address`, `items_json`, `grand_total`, `cod_advance`, `cod_balance_due`, `payment_method`, `payment_status`, `upi_transaction_id`, `order_status`, `staff_id`, `staff_name`, `created_by`, `tracking_number`, `courier_name`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($data['orders'] as $o) {
                    $itemsJson = isset($o['items']) ? json_encode($o['items']) : (isset($o['items_json']) ? $o['items_json'] : '[]');
                    $oStmt->execute([
                        $o['id'] ?? ('WA-' . date('Y') . '-' . rand(100000, 999999)),
                        $o['queryId'] ?? ($o['query_id'] ?? 'N/A'),
                        $o['customerId'] ?? ($o['customer_id'] ?? ''),
                        $o['customerName'] ?? ($o['customer_name'] ?? 'Customer'),
                        $o['customerPhone'] ?? ($o['customer_phone'] ?? ''),
                        $o['shippingAddress'] ?? ($o['shipping_address'] ?? ''),
                        $itemsJson,
                        floatval($o['grandTotal'] ?? ($o['grand_total'] ?? 0)),
                        floatval($o['codAdvance'] ?? ($o['cod_advance'] ?? 0)),
                        floatval($o['codBalanceDue'] ?? ($o['cod_balance_due'] ?? 0)),
                        $o['paymentMethod'] ?? ($o['payment_method'] ?? 'COD'),
                        $o['paymentStatus'] ?? ($o['payment_status'] ?? 'PENDING'),
                        $o['upiTransactionId'] ?? ($o['upi_transaction_id'] ?? null),
                        $o['orderStatus'] ?? ($o['order_status'] ?? 'PLACED'),
                        $o['staffId'] ?? ($o['staff_id'] ?? 'staff_01'),
                        $o['staffName'] ?? ($o['staff_name'] ?? 'Staff'),
                        $o['createdBy'] ?? ($o['created_by'] ?? 'Staff'),
                        $o['trackingNumber'] ?? ($o['tracking_number'] ?? null),
                        $o['courierName'] ?? ($o['courier_name'] ?? null),
                        $o['createdAt'] ?? ($o['created_at'] ?? date('Y-m-d H:i:s'))
                    ]);
                    $totalRestoredRows++;
                }
                $restoredTables[] = 'orders';
            }

            // 3. Messages / Conversations
            if (isset($data['conversations']) && is_array($data['conversations'])) {
                $pdo->exec("DELETE FROM `messages`;");
                $mStmt = $pdo->prepare("INSERT INTO `messages` (`customer_id`, `sender`, `message_text`, `media_url`, `media_type`, `direction`, `status`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                foreach ($data['conversations'] as $custId => $convMsgs) {
                    if (!is_array($convMsgs)) continue;
                    foreach ($convMsgs as $m) {
                        $direction = ($m['sender'] === 'staff' || !empty($m['isBot'])) ? 'outbound' : 'inbound';
                        $mStmt->execute([
                            $custId,
                            $m['sender'] ?? 'customer',
                            $m['text'] ?? '',
                            $m['media_url'] ?? null,
                            $m['type'] ?? 'text',
                            $direction,
                            $m['status'] ?? 'DELIVERED',
                            isset($m['timestamp']) ? date('Y-m-d H:i:s', is_numeric($m['timestamp']) ? (int)($m['timestamp']/1000) : time()) : date('Y-m-d H:i:s')
                        ]);
                        $totalRestoredRows++;
                    }
                }
                $restoredTables[] = 'messages';
            }
        }

        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");

        // Log restore event in audit_logs
        try {
            $auditStmt = $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `description`, `created_at`) VALUES ('DATABASE_RESTORED', 'BACKUP', 'Super Admin', ?, NOW())");
            $auditStmt->execute(["Restored database snapshot into " . DB_NAME . " (" . count($restoredTables) . " tables, $totalRestoredRows rows). Tables: " . implode(', ', $restoredTables)]);
        } catch (Exception $ae) {}

        $pdo->commit();

        // Restore bundled media/product images if present
        $restoredMediaCount = 0;
        if (isset($payload['media_files']) && is_array($payload['media_files'])) {
            foreach ($payload['media_files'] as $relPath => $b64Content) {
                if (!is_string($relPath) || !is_string($b64Content)) continue;
                $relPath = str_replace('\\', '/', ltrim($relPath, '/'));
                if (strpos($relPath, 'uploads/') !== 0 || strpos($relPath, '..') !== false) continue;
                $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'], true)) continue;
                $decoded = base64_decode($b64Content, true);
                if ($decoded === false) continue;
                $destPath = __DIR__ . '/' . $relPath;
                $destDir = dirname($destPath);
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0755, true);
                }
                if (@file_put_contents($destPath, $decoded) !== false) {
                    $restoredMediaCount++;
                }
            }
        }

        echo json_encode([
            "status" => "success",
            "message" => "Database successfully restored into MySQL (" . DB_NAME . ")!",
            "database" => DB_NAME,
            "restored_tables" => $restoredTables,
            "total_rows" => $totalRestoredRows,
            "restored_media_files" => $restoredMediaCount
        ]);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1;");
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Database restore failed: " . $e->getMessage()]);
        exit;
    }
}

// =========================================================================
// CALL & NUMBER MASKING TELEPHONY ENGINE (MYSQL PERSISTENCE & ATOMIC DISPATCH)
// =========================================================================
function notifySocketBridge($event, $data = []) {
    $configFile = __DIR__ . '/whatsapp_account_config.json';
    $bridgeBase = defined('BRIDGE_URL') ? rtrim(BRIDGE_URL, '/') : '';
    if (file_exists($configFile)) {
        $cfg = json_decode(file_get_contents($configFile), true);
        if (!empty($cfg['bridge_url'])) {
            $bridgeBase = rtrim($cfg['bridge_url'], '/');
        }
    }
    if (defined('BRIDGE_URL') && !empty(BRIDGE_URL)) {
        $bridgeBase = rtrim(BRIDGE_URL, '/');
    }

    $endpoints = [];
    if (!empty($bridgeBase)) {
        $endpoints[] = $bridgeBase . '/api/calls/event';
    }
    // Bridge endpoint resolved strictly from .env BRIDGE_URL
    $payload = json_encode(['event' => $event, 'data' => $data]);
    foreach ($endpoints as $ep) {
        $ch = @curl_init($ep);
        if ($ch) {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, getBridgeAuthHeaders());
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 500);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 300);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            @curl_exec($ch);
            $code = @curl_getinfo($ch, CURLINFO_HTTP_CODE);
            @curl_close($ch);
            if ($code >= 200 && $code < 300) break;
        }
    }
}

if ($action === 'get_masking_settings') {
    header('Content-Type: application/json');
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        if (shouldRunRuntimeDDL()) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
                `id` INT PRIMARY KEY DEFAULT 1,
                `call_module_enabled` TINYINT(1) DEFAULT 1,
                `call_masking_enabled` TINYINT(1) DEFAULT 1,
                `chat_masking_enabled` TINYINT(1) DEFAULT 1,
                `call_timeout_seconds` INT DEFAULT 30,
                `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
                `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
                `eligible_staff_ids` TEXT,
                `recording_enabled` TINYINT(1) DEFAULT 1,
                `simultaneous_ring_limit` INT DEFAULT 5,
                `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            try {
                $colCheck = $pdo->query("SHOW COLUMNS FROM `masking_settings` LIKE 'call_module_enabled'")->fetch();
                if (!$colCheck) {
                    $pdo->exec("ALTER TABLE `masking_settings` ADD COLUMN `call_module_enabled` TINYINT(1) DEFAULT 1 AFTER `id`");
                }
            } catch (Exception $ce) {}
        }
        $stmt = $pdo->query("SELECT * FROM `masking_settings` ORDER BY `id` ASC LIMIT 1");
        $settings = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$settings) {
            $pdo->exec("INSERT INTO `masking_settings` (`id`, `call_module_enabled`, `call_masking_enabled`, `chat_masking_enabled`, `call_timeout_seconds`, `fallback_strategy`, `virtual_company_number`, `eligible_staff_ids`, `recording_enabled`, `simultaneous_ring_limit`, `updated_by`) VALUES (1, 1, 1, 1, 30, 'RETURN_TO_POOL', '+91 97896 60115', 'staff_01,staff_02,staff_03', 1, 5, 'Super Admin')");
            $settings = $pdo->query("SELECT * FROM `masking_settings` WHERE `id` = 1")->fetch(PDO::FETCH_ASSOC);
        }

        // Live Call Metrics (safe fallback if call_sessions table is not yet initialized)
        $metrics = [
            "incoming_calls" => 0,
            "active_calls" => 0,
            "answered_calls" => 0,
            "completed_calls" => 0,
            "missed_calls" => 0,
            "total_calls" => 0
        ];
        try {
            $metrics = [
                "incoming_calls" => (int)$pdo->query("SELECT COUNT(*) FROM `call_sessions` WHERE `status` = 'RINGING' AND `started_at` >= DATE_SUB(NOW(), INTERVAL 35 SECOND)")->fetchColumn(),
                "active_calls" => (int)$pdo->query("SELECT COUNT(*) FROM `call_sessions` WHERE `status` IN ('CONNECTED', 'CLAIMED', 'ASSIGNED')")->fetchColumn(),
                "answered_calls" => (int)$pdo->query("SELECT COUNT(*) FROM `call_sessions` WHERE `status` IN ('CLAIMED', 'CONNECTED', 'COMPLETED')")->fetchColumn(),
                "completed_calls" => (int)$pdo->query("SELECT COUNT(*) FROM `call_sessions` WHERE `status` = 'COMPLETED'")->fetchColumn(),
                "missed_calls" => (int)$pdo->query("SELECT COUNT(*) FROM `call_sessions` WHERE `status` IN ('MISSED', 'TIMEOUT', 'REJECTED')")->fetchColumn(),
                "total_calls" => (int)$pdo->query("SELECT COUNT(*) FROM `call_sessions`")->fetchColumn()
            ];
        } catch (Exception $me) {}

        // Fetch staff members with availability and eligibility
        $staffStmt = $pdo->query("SELECT `id`, `name`, `role`, `avatar`, `status` FROM `users` WHERE `status` = 'active'");
        $staffList = $staffStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($staffList)) {
            $staffList = [
                ["id" => "admin", "name" => "Super Admin", "role" => "admin", "avatar" => "SA", "status" => "active"]
            ];
        }

        $eligibleArray = array_filter(array_map('trim', explode(',', $settings['eligible_staff_ids'] ?? '')));
        $busyStaffIds = $pdo->query("SELECT DISTINCT `assigned_staff_id` FROM `call_sessions` WHERE `status` IN ('CONNECTED', 'CLAIMED', 'ASSIGNED') AND `assigned_staff_id` IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);

        $processedStaff = [];
        $availableCount = 0;
        $busyCount = 0;

        foreach ($staffList as $st) {
            $isEligible = in_array($st['id'], $eligibleArray) || in_array('all', $eligibleArray);
            $isBusy = in_array($st['id'], $busyStaffIds);
            if ($isBusy) $busyCount++;
            else $availableCount++;

            $processedStaff[] = [
                "id" => $st['id'],
                "name" => $st['name'],
                "role" => $st['role'],
                "avatar" => $st['avatar'] ?? strtoupper(substr($st['name'], 0, 2)),
                "is_eligible" => $isEligible,
                "is_busy" => $isBusy,
                "status" => $isBusy ? 'BUSY' : 'AVAILABLE'
            ];
        }

        $metrics["available_staff"] = $availableCount;
        $metrics["busy_staff"] = $busyCount;

        echo json_encode([
            "status" => "success",
            "settings" => $settings,
            "metrics" => $metrics,
            "staff" => $processedStaff
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'save_masking_settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        if (shouldRunRuntimeDDL()) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
                `id` INT PRIMARY KEY DEFAULT 1,
                `call_module_enabled` TINYINT(1) DEFAULT 1,
                `call_masking_enabled` TINYINT(1) DEFAULT 1,
                `chat_masking_enabled` TINYINT(1) DEFAULT 1,
                `call_timeout_seconds` INT DEFAULT 30,
                `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
                `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
                `eligible_staff_ids` TEXT,
                `recording_enabled` TINYINT(1) DEFAULT 1,
                `simultaneous_ring_limit` INT DEFAULT 5,
                `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
                `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            try {
                $colCheck = $pdo->query("SHOW COLUMNS FROM `masking_settings` LIKE 'call_module_enabled'")->fetch();
                if (!$colCheck) {
                    $pdo->exec("ALTER TABLE `masking_settings` ADD COLUMN `call_module_enabled` TINYINT(1) DEFAULT 1 AFTER `id`");
                }
            } catch (Exception $ce) {}
        }

        $existing = $pdo->query("SELECT * FROM `masking_settings` WHERE `id` = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        $callModule = array_key_exists('call_module_enabled', $data) ? ($data['call_module_enabled'] ? 1 : 0) : (isset($existing['call_module_enabled']) ? (int)$existing['call_module_enabled'] : 1);
        $callMasking = array_key_exists('call_masking_enabled', $data) ? ($data['call_masking_enabled'] ? 1 : 0) : (isset($existing['call_masking_enabled']) ? (int)$existing['call_masking_enabled'] : 1);
        $chatMasking = array_key_exists('chat_masking_enabled', $data) ? ($data['chat_masking_enabled'] ? 1 : 0) : (isset($existing['chat_masking_enabled']) ? (int)$existing['chat_masking_enabled'] : 1);
        $timeout = array_key_exists('call_timeout_seconds', $data) ? intval($data['call_timeout_seconds']) : intval($existing['call_timeout_seconds'] ?? 30);
        $strategy = array_key_exists('fallback_strategy', $data) ? $data['fallback_strategy'] : ($existing['fallback_strategy'] ?? 'RETURN_TO_POOL');
        $virtualNum = array_key_exists('virtual_company_number', $data) ? trim($data['virtual_company_number']) : ($existing['virtual_company_number'] ?? '+91 97896 60115');
        $recording = array_key_exists('recording_enabled', $data) ? ($data['recording_enabled'] ? 1 : 0) : (isset($existing['recording_enabled']) ? (int)$existing['recording_enabled'] : 1);
        $ringLimit = array_key_exists('simultaneous_ring_limit', $data) ? intval($data['simultaneous_ring_limit']) : intval($existing['simultaneous_ring_limit'] ?? 5);
        $eligibleStaff = array_key_exists('eligible_staff_ids', $data)
            ? (is_array($data['eligible_staff_ids']) ? implode(',', $data['eligible_staff_ids']) : $data['eligible_staff_ids'])
            : ($existing['eligible_staff_ids'] ?? 'staff_01,staff_02,staff_03');
        $updatedBy = $data['updated_by'] ?? 'Super Admin';

        $stmt = $pdo->prepare("
            INSERT INTO `masking_settings` (`id`, `call_module_enabled`, `call_masking_enabled`, `chat_masking_enabled`, `call_timeout_seconds`, `fallback_strategy`, `virtual_company_number`, `eligible_staff_ids`, `recording_enabled`, `simultaneous_ring_limit`, `updated_by`)
            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `call_module_enabled` = VALUES(`call_module_enabled`),
                `call_masking_enabled` = VALUES(`call_masking_enabled`),
                `chat_masking_enabled` = VALUES(`chat_masking_enabled`),
                `call_timeout_seconds` = VALUES(`call_timeout_seconds`),
                `fallback_strategy` = VALUES(`fallback_strategy`),
                `virtual_company_number` = VALUES(`virtual_company_number`),
                `eligible_staff_ids` = VALUES(`eligible_staff_ids`),
                `recording_enabled` = VALUES(`recording_enabled`),
                `simultaneous_ring_limit` = VALUES(`simultaneous_ring_limit`),
                `updated_by` = VALUES(`updated_by`)
        ");
        $stmt->execute([$callModule, $callMasking, $chatMasking, $timeout, $strategy, $virtualNum, $eligibleStaff, $recording, $ringLimit, $updatedBy]);

        try {
            $auditStmt = $pdo->prepare("INSERT INTO `audit_logs` (`action_type`, `category`, `actor`, `description`, `created_at`) VALUES ('CALL_MASKING_UPDATED', 'TELEPHONY', ?, ?, NOW())");
            $auditStmt->execute([$updatedBy, "Updated Call & Number Masking settings. Module: " . ($callModule ? 'ACTIVE' : 'INACTIVE') . ", Virtual DID: $virtualNum, Call Masking: " . ($callMasking ? 'ON' : 'OFF') . ", Ring Timeout: {$timeout}s"]);
        } catch (Exception $ae) {}

        $updatedSettings = $pdo->query("SELECT * FROM `masking_settings` WHERE `id` = 1")->fetch(PDO::FETCH_ASSOC);
        echo json_encode(["status" => "success", "message" => "Call masking settings saved successfully!", "settings" => $updatedSettings]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_incoming_calls') {
    header('Content-Type: application/json');
    $calls = [];
    try {
        if ($pdo) {
            try {
                $modRow = $pdo->query("SELECT `call_module_enabled` FROM `masking_settings` WHERE `id` = 1")->fetch(PDO::FETCH_ASSOC);
                if ($modRow && isset($modRow['call_module_enabled']) && (int)$modRow['call_module_enabled'] === 0) {
                    echo json_encode(["status" => "success", "incoming_calls" => [], "server_time" => time(), "module_disabled" => true]);
                    exit;
                }
            } catch (Exception $me) {}
            // 1. Auto-expire any stale calls (> 45 seconds old) from RINGING to MISSED
            $pdo->query("
                UPDATE `call_sessions`
                SET `status` = 'MISSED',
                    `outcome` = 'MISSED',
                    `ended_at` = IFNULL(`ended_at`, NOW())
                WHERE `status` = 'RINGING' 
                  AND TIMESTAMPDIFF(SECOND, `started_at`, NOW()) > 45
            ");

            // 2. Only return genuine fresh ringing calls within the last 45 seconds
            $stmt = $pdo->query("
                SELECT * FROM `call_sessions` 
                WHERE `status` = 'RINGING' 
                  AND TIMESTAMPDIFF(SECOND, `started_at`, NOW()) <= 45
                ORDER BY `started_at` DESC 
                LIMIT 5
            ");
            $rawCalls = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rawCalls as $rc) {
                $rc['call_id'] = $rc['id'];
                $rc['epoch'] = !empty($rc['started_at']) ? strtotime($rc['started_at']) : time();
                $calls[] = $rc;
            }
        }
    } catch (Exception $e) {}

    // DB-only incoming calls (flat live_incoming_calls.json fallback removed)
    echo json_encode([
        "status" => "success",
        "incoming_calls" => $calls,
        "server_time" => time(),
        "server_time_ms" => round(microtime(true) * 1000)
    ]);
    exit;
}

// DISMISS / DECLINE CALL (Marks ringing call as MISSED so it stops ringing for all users)
if ($action === 'dismiss_call' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    $callId = trim($data['call_id'] ?? '');

    if (!empty($callId) && $pdo) {
        try {
            $pdo->prepare("
                UPDATE `call_sessions`
                SET `status` = 'MISSED',
                    `outcome` = 'MISSED',
                    `ended_at` = IFNULL(`ended_at`, NOW())
                WHERE `id` = ? AND `status` = 'RINGING'
            ")->execute([$callId]);
        } catch (Exception $e) {}
    }
    echo json_encode(["status" => "success", "message" => "Call dismissed"]);
    exit;
}

// ATOMIC CALL ACCEPTANCE (RULE 2: FIRST SUCCESSFUL ACCEPTANCE WINS)
if ($action === 'accept_call' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    $callId = trim($data['call_id'] ?? '');
    $staffId = trim($data['staff_id'] ?? '');
    $staffName = trim($data['staff_name'] ?? 'Staff Member');

    if (empty($callId) || empty($staffId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "call_id and staff_id are required."]);
        exit;
    }

    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->beginTransaction();

        // ROW-LEVEL LOCKING: Exclusively lock the call row for this transaction
        $checkStmt = $pdo->prepare("SELECT `id`, `assigned_staff_id`, `assigned_staff_name`, `status`, `started_at` FROM `call_sessions` WHERE `id` = ? FOR UPDATE");
        $checkStmt->execute([$callId]);
        $current = $checkStmt->fetch(PDO::FETCH_ASSOC);

        if ($current && !empty($current['assigned_staff_id']) && $current['assigned_staff_id'] !== $staffId) {
            // TRUE CONFLICT: Another staff member claimed this call first
            $pdo->rollBack();
            http_response_code(409); // 409 Conflict
            echo json_encode([
                "status" => "conflict",
                "message" => "This call has already been assigned to " . ($current['assigned_staff_name'] ?? 'another staff member') . ".",
                "assigned_to" => $current['assigned_staff_name'] ?? 'Another Staff Member',
                "call_status" => $current['status'] ?? 'CLAIMED'
            ]);
            exit;
        }

        if ($current) {
            // ATOMIC CLAIM: Assign call to this worker and transition status to CLAIMED
            $updateStmt = $pdo->prepare("
                UPDATE `call_sessions`
                SET `assigned_staff_id` = ?,
                    `assigned_staff_name` = ?,
                    `status` = 'CLAIMED',
                    `answered_at` = IFNULL(`answered_at`, NOW()),
                    `outcome` = 'CLAIMED'
                WHERE `id` = ?
            ");
            $updateStmt->execute([$staffId, $staffName, $callId]);
        } else {
            // Call session record created on demand for incoming event
            $insStmt = $pdo->prepare("
                INSERT INTO `call_sessions` (
                    `id`, `provider_call_id`, `customer_id`, `customer_name`, `customer_phone`,
                    `masked_phone`, `virtual_number`, `assigned_staff_id`, `assigned_staff_name`,
                    `status`, `started_at`, `answered_at`, `outcome`
                ) VALUES (?, ?, 'cust_caller', 'WhatsApp Caller', '+91 97896 60115', '+91 97*** 60115', '+91 95009 04638', ?, ?, 'CLAIMED', NOW(), NOW(), 'CLAIMED')
            ");
            $insStmt->execute([$callId, 'INBOUND-' . uniqid(), $staffId, $staffName]);
        }

        // Winner gets recorded into call_assignments and call_activity_logs
        $assignStmt = $pdo->prepare("
            INSERT INTO `call_assignments` (`call_session_id`, `staff_id`, `staff_name`, `assignment_status`)
            VALUES (?, ?, ?, 'ACCEPTED')
        ");
        $assignStmt->execute([$callId, $staffId, $staffName]);

        $logStmt = $pdo->prepare("
            INSERT INTO `call_activity_logs` (`call_session_id`, `actor_id`, `actor_name`, `action`)
            VALUES (?, ?, ?, 'CALL_ACCEPTED')
        ");
        $logStmt->execute([$callId, $staffId, $staffName]);

        $pdo->commit();

        $custPhone = $current['customer_phone'] ?? '';
        $cleanId = preg_replace('/[^a-zA-Z0-9]/', '', $callId);
        $roomToken = !empty($current['voice_room_token']) ? $current['voice_room_token'] : ('vrm_' . $cleanId);

        // Broadcast to all other staff members via Socket.IO so their Accept button immediately disables
        // and trigger immediate WhatsApp ringing cut & pickup message dispatch on bridge
        notifySocketBridge('call:claimed', [
            'call_id' => $callId,
            'assigned_staff_id' => $staffId,
            'assigned_staff_name' => $staffName,
            'customer_phone' => $custPhone,
            'customer_name' => $current['customer_name'] ?? 'WhatsApp Caller',
            'voice_room_token' => $roomToken,
            'status' => 'CLAIMED'
        ]);

        echo json_encode([
            "status" => "success",
            "message" => "Call successfully assigned to you!",
            "call_id" => $callId,
            "staff_id" => $staffId,
            "staff_name" => $staffName,
            "call_status" => "CLAIMED"
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'release_call' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    $callId = trim($data['call_id'] ?? '');
    $reason = trim($data['reason'] ?? 'REASSIGNED');
    $targetStaffId = trim($data['target_staff_id'] ?? '');
    $targetStaffName = trim($data['target_staff_name'] ?? '');

    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->beginTransaction();

        if (!empty($targetStaffId)) {
            $stmt = $pdo->prepare("
                UPDATE `call_sessions`
                SET `assigned_staff_id` = ?, `assigned_staff_name` = ?, `status` = 'CONNECTED'
                WHERE `id` = ?
            ");
            $stmt->execute([$targetStaffId, $targetStaffName, $callId]);
            $newStatus = 'CONNECTED';
        } else {
            $stmt = $pdo->prepare("
                UPDATE `call_sessions`
                SET `assigned_staff_id` = NULL, `assigned_staff_name` = NULL, `status` = 'RINGING'
                WHERE `id` = ?
            ");
            $stmt->execute([$callId]);
            $newStatus = 'RINGING';
        }

        $pdo->prepare("UPDATE `call_assignments` SET `released_at` = NOW(), `assignment_status` = 'RELEASED' WHERE `call_session_id` = ? AND `released_at` IS NULL")->execute([$callId]);

        $pdo->prepare("INSERT INTO `call_activity_logs` (`call_session_id`, `actor_id`, `actor_name`, `action`) VALUES (?, 'admin', 'Super Admin', ?)")->execute([$callId, "CALL_RELEASED: $reason"]);

        $pdo->commit();

        notifySocketBridge('call:released', [
            'call_id' => $callId,
            'status' => $newStatus,
            'target_staff_id' => $targetStaffId,
            'target_staff_name' => $targetStaffName
        ]);

        echo json_encode(["status" => "success", "message" => "Call released/reassigned successfully", "new_status" => $newStatus]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'end_call' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    $callId = trim($data['call_id'] ?? '');
    $duration = intval($data['duration_seconds'] ?? 0);
    $outcome = trim($data['outcome'] ?? 'COMPLETED');
    $notes = trim($data['outcome_notes'] ?? '');

    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        if ($duration <= 0 && !empty($callId)) {
            $startStmt = $pdo->prepare("SELECT `started_at` FROM `call_sessions` WHERE `id` = ?");
            $startStmt->execute([$callId]);
            $startTime = $startStmt->fetchColumn();
            if ($startTime) {
                $duration = max(1, time() - strtotime($startTime));
            }
        }
        $stmt = $pdo->prepare("
            UPDATE `call_sessions`
            SET `status` = 'COMPLETED',
                `ended_at` = NOW(),
                `duration_seconds` = ?,
                `outcome` = ?,
                `outcome_notes` = ?
            WHERE `id` = ?
        ");
        $stmt->execute([$duration, $outcome, $notes, $callId]);

        // Persist staff notes into call_staff_notes table
        if (!empty($notes)) {
            try {
                $staffInfoStmt = $pdo->prepare("SELECT `assigned_staff_id`, `assigned_staff_name` FROM `call_sessions` WHERE `id` = ?");
                $staffInfoStmt->execute([$callId]);
                $staffInfo = $staffInfoStmt->fetch(PDO::FETCH_ASSOC);
                $noteStaffId = $staffInfo['assigned_staff_id'] ?? 'staff_01';
                $noteStaffName = $staffInfo['assigned_staff_name'] ?? 'Staff Member';

                $noteStmt = $pdo->prepare("
                    INSERT INTO `call_staff_notes` (`note_id`, `call_id`, `staff_id`, `staff_name`, `note_summary`)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $noteStmt->execute(['NOTE-' . uniqid(), $callId, $noteStaffId, $noteStaffName, $notes]);
            } catch (Exception $e) {}
        }

        $pdo->prepare("UPDATE `call_assignments` SET `released_at` = NOW() WHERE `call_session_id` = ? AND `released_at` IS NULL")->execute([$callId]);

        $pdo->prepare("INSERT INTO `call_activity_logs` (`call_session_id`, `actor_id`, `actor_name`, `action`) VALUES (?, 'system', 'Telephony', 'CALL_COMPLETED')")->execute([$callId]);

        // Update customer chat timeline
        try {
            $sessStmt = $pdo->prepare("SELECT `customer_id`, `customer_name`, `customer_phone`, `assigned_staff_name` FROM `call_sessions` WHERE `id` = ?");
            $sessStmt->execute([$callId]);
            $sData = $sessStmt->fetch(PDO::FETCH_ASSOC);
            if ($sData && !empty($sData['customer_id'])) {
                $durMin = floor($duration / 60);
                $durSec = $duration % 60;
                $durFormatted = sprintf("%02d:%02d", $durMin, $durSec);
                $chatNotice = "📞 [Call Completed] Duration: $durFormatted • Outcome: $outcome" . (!empty($notes) ? " • Notes: $notes" : "");

                $msgStmt = $pdo->prepare("
                    INSERT INTO `messages` (
                        `customer_id`, `sender`, `sender_name`, `sender_phone`,
                        `direction`, `text`, `message_text`, `media_type`,
                        `account_id`, `source`, `time_str`, `timestamp_epoch`, `status`
                    ) VALUES (?, 'staff', ?, ?, 'outbound', ?, ?, 'call_event', 'account_1', 'CRM_CALL_MASKING', ?, ?, 'DELIVERED')
                ");
                $nowTs = time();
                $timeStr = date('h:i A');
                $staffN = $sData['assigned_staff_name'] ?? 'Staff Member';
                $custPhone = $sData['customer_phone'] ?? '';
                $msgStmt->execute([
                    $sData['customer_id'], $staffN, $custPhone,
                    $chatNotice, $chatNotice, $timeStr, $nowTs
                ]);

                // Update customers last_message and last_message_at
                $pdo->prepare("UPDATE `customers` SET `last_message` = ?, `last_message_at` = NOW() WHERE `id` = ?")->execute([$chatNotice, $sData['customer_id']]);
            }
        } catch (Exception $e) {}

        notifySocketBridge('call:ended', [
            'call_id' => $callId,
            'status' => 'COMPLETED',
            'duration_seconds' => $duration
        ]);

        echo json_encode(["status" => "success", "message" => "Call completed successfully"]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'initiate_outbound_call' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $callId = 'CALL-' . rand(1000, 9999);
        $custName = trim($data['customer_name'] ?? 'Customer');
        $rawPhone = trim($data['customer_phone'] ?? '');
        $customerId = trim($data['customer_id'] ?? '');
        $staffId = trim($data['staff_id'] ?? 'admin');
        $staffName = trim($data['staff_name'] ?? 'Super Admin');
        
        $cleanDigits = preg_replace('/[^0-9]/', '', $rawPhone);
        $maskedPhone = (strlen($cleanDigits) >= 10) 
            ? '+91 ' . substr($cleanDigits, -10, 2) . '*** ' . substr($cleanDigits, -5)
            : $rawPhone;

        $settings = $pdo->query("SELECT * FROM `masking_settings` WHERE `id` = 1")->fetch(PDO::FETCH_ASSOC);
        if ($settings && isset($settings['call_module_enabled']) && (int)$settings['call_module_enabled'] === 0) {
            echo json_encode(["status" => "disabled", "message" => "Call & Number Masking module is currently disabled by Admin."]);
            exit;
        }
        $virtualNum = $settings['virtual_company_number'] ?? '+91 97896 60115';

        $stmt = $pdo->prepare("
            INSERT INTO `call_sessions` (
                `id`, `provider_call_id`, `customer_id`, `customer_name`, `customer_phone`, 
                `masked_phone`, `virtual_number`, `assigned_staff_id`, `assigned_staff_name`,
                `status`, `started_at`, `answered_at`, `outcome`
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'CONNECTED', NOW(), NOW(), 'CONNECTED')
        ");
        $stmt->execute([
            $callId, 'OUT-' . uniqid(), $customerId, $custName, $rawPhone,
            $maskedPhone, $virtualNum, $staffId, $staffName
        ]);

        $callData = [
            'call_id' => $callId,
            'id' => $callId,
            'customer_id' => $customerId,
            'customer_name' => $custName,
            'customer_phone' => $rawPhone,
            'masked_phone' => $maskedPhone,
            'virtual_number' => $virtualNum,
            'assigned_staff_id' => $staffId,
            'assigned_staff_name' => $staffName,
            'status' => 'CONNECTED',
            'started_at' => date('Y-m-d H:i:s')
        ];

        notifySocketBridge('call:active', $callData);

        echo json_encode([
            "status" => "success",
            "message" => "Outbound call session registered in Call Masking Control Hub",
            "call" => $callData
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'simulate_incoming_call' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $callId = !empty($data['call_id']) ? trim($data['call_id']) : ('CALL-' . rand(1000, 9999));
        $custName = trim($data['customer_name'] ?? '');
        $rawPhone = trim($data['customer_phone'] ?? '+91 97896 60115');
        $customerId = $data['customer_id'] ?? null;
        
        $cleanDigits = preg_replace('/[^0-9]/', '', $rawPhone);
        
        // Intelligent Customer Resolution: Match phone digits against customers table
        if (empty($custName) || $custName === 'WhatsApp Caller' || $custName === 'Customer') {
            $last10 = (strlen($cleanDigits) >= 10) ? substr($cleanDigits, -10) : $cleanDigits;
            if (!empty($last10)) {
                $cStmt = $pdo->prepare("SELECT `id`, `name` FROM `customers` WHERE `phone` LIKE ? OR `whatsapp` LIKE ? LIMIT 1");
                $cStmt->execute(["%$last10%", "%$last10%"]);
                $matchedCust = $cStmt->fetch(PDO::FETCH_ASSOC);
                if ($matchedCust && !empty($matchedCust['name'])) {
                    $custName = $matchedCust['name'];
                    if (empty($customerId)) $customerId = $matchedCust['id'];
                }
            }
        }
        if (empty($custName)) $custName = 'WhatsApp Caller';

        $maskedPhone = (strlen($cleanDigits) >= 10) 
            ? '+91 ' . substr($cleanDigits, -10, 2) . '*** ' . substr($cleanDigits, -5)
            : $rawPhone;

        $settings = $pdo->query("SELECT * FROM `masking_settings` WHERE `id` = 1")->fetch(PDO::FETCH_ASSOC);
        if ($settings && isset($settings['call_module_enabled']) && (int)$settings['call_module_enabled'] === 0) {
            echo json_encode(["status" => "disabled", "message" => "Call & Number Masking module is currently disabled by Admin."]);
            exit;
        }
        $virtualNum = $settings['virtual_company_number'] ?? '';
        $eligibleStaff = $settings['eligible_staff_ids'] ?? 'staff_05,admin,all';
        $eligibleArr = array_filter(array_map('trim', explode(',', $eligibleStaff)));
        
        // Ensure active staff from users table are always included
        try {
            $allActiveStaff = $pdo->query("SELECT `id` FROM `users` WHERE `status` = 'active'")->fetchAll(PDO::FETCH_COLUMN);
            $eligibleArr = array_unique(array_merge($eligibleArr, $allActiveStaff, ['all', 'admin', 'staff_05']));
        } catch (Exception $e) {}

        $cleanCallId = preg_replace('/[^a-zA-Z0-9]/', '', $callId);
        $voiceRoomToken = !empty($data['voice_room_token']) ? trim($data['voice_room_token']) : ('vrm_' . $cleanCallId);

        // Insert or update existing call_session record
        $stmt = $pdo->prepare("
            INSERT INTO `call_sessions` (
                `id`, `provider_call_id`, `customer_id`, `customer_name`, `customer_phone`, 
                `masked_phone`, `virtual_number`, `status`, `voice_room_token`, `voice_room_id`, `started_at`, `outcome`
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 'RINGING', ?, ?, NOW(), 'PENDING')
            ON DUPLICATE KEY UPDATE 
                `customer_name` = VALUES(`customer_name`),
                `customer_phone` = VALUES(`customer_phone`),
                `masked_phone` = VALUES(`masked_phone`),
                `voice_room_token` = VALUES(`voice_room_token`),
                `voice_room_id` = VALUES(`voice_room_id`),
                `status` = 'RINGING',
                `started_at` = NOW()
        ");
        $stmt->execute([
            $callId, 'SIM-' . uniqid(), $customerId, $custName, $rawPhone, $maskedPhone, $virtualNum, $voiceRoomToken, $voiceRoomToken
        ]);

        $nowMs = round(microtime(true) * 1000);
        $callData = [
            'call_id' => $callId,
            'id' => $callId,
            'customer_id' => $customerId,
            'customer_name' => $custName,
            'customer_phone' => $rawPhone,
            'masked_phone' => $maskedPhone,
            'virtual_number' => $virtualNum,
            'status' => 'RINGING',
            'voice_room_token' => $voiceRoomToken,
            'is_video' => !empty($data['is_video']),
            'started_at' => date('Y-m-d H:i:s'),
            'timestamp' => $nowMs,
            'epoch' => time(),
            'timeout_seconds' => intval($settings['call_timeout_seconds'] ?? 30),
            'eligible_staff_ids' => array_values($eligibleArr)
        ];

        // If manually simulated from CRM (not forwarded from real bridge event), broadcast via bridge
        if (empty($data['account_id'])) {
            notifySocketBridge('call:incoming', $callData);
        }

        echo json_encode([
            "status" => "success",
            "message" => "Incoming call simulated and broadcasted to eligible staff!",
            "call" => $callData
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_call_sessions') {
    header('Content-Type: application/json');
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $limit = min(100, max(1, intval($_GET['limit'] ?? 50)));
        $stmt = $pdo->prepare("SELECT * FROM `call_sessions` ORDER BY `created_at` DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $sessions = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Dynamically compute duration for completed or active sessions
        foreach ($sessions as &$s) {
            $dur = intval($s['duration_seconds'] ?? 0);
            if ($dur <= 0 && !empty($s['started_at'])) {
                $startTs = strtotime($s['started_at']);
                if (!empty($s['ended_at'])) {
                    $endTs = strtotime($s['ended_at']);
                    if ($endTs > $startTs) $dur = $endTs - $startTs;
                } elseif ($s['status'] === 'CONNECTED') {
                    $dur = max(1, time() - $startTs);
                }
            }
            $s['duration_seconds'] = $dur;
        }
        unset($s);

        echo json_encode(["status" => "success", "sessions" => $sessions]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'get_call_details') {
    header('Content-Type: application/json');
    $callId = trim($_GET['call_id'] ?? '');
    if (empty($callId)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "call_id is required."]);
        exit;
    }
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $stmt = $pdo->prepare("SELECT * FROM `call_sessions` WHERE `id` = ?");
        $stmt->execute([$callId]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$session) {
            http_response_code(404);
            echo json_encode(["status" => "error", "message" => "Call session not found."]);
            exit;
        }

        // Compute duration if not persisted
        $dur = intval($session['duration_seconds'] ?? 0);
        if ($dur <= 0 && !empty($session['started_at'])) {
            $startTs = strtotime($session['started_at']);
            if (!empty($session['ended_at'])) {
                $endTs = strtotime($session['ended_at']);
                if ($endTs > $startTs) $dur = $endTs - $startTs;
            } elseif ($session['status'] === 'CLAIMED' || $session['status'] === 'CONNECTED') {
                $dur = max(1, time() - $startTs);
            }
        }
        $session['duration_seconds'] = $dur;

        // Fetch staff assignment history
        $assignments = [];
        try {
            $assignStmt = $pdo->prepare("SELECT * FROM `call_assignments` WHERE `call_session_id` = ? ORDER BY `assigned_at` ASC");
            $assignStmt->execute([$callId]);
            $assignments = $assignStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $assignments = [];
        }

        // Fetch call activity logs
        $activityLogs = [];
        try {
            $logStmt = $pdo->prepare("SELECT * FROM `call_activity_logs` WHERE `call_session_id` = ? ORDER BY `created_at` ASC");
            $logStmt->execute([$callId]);
            $activityLogs = $logStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $activityLogs = [];
        }

        // Fetch staff notes
        $staffNotes = [];
        try {
            $noteStmt = $pdo->prepare("SELECT * FROM `call_staff_notes` WHERE `call_id` = ? ORDER BY `created_at` ASC");
            $noteStmt->execute([$callId]);
            $staffNotes = $noteStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            // Auto-create call_staff_notes table if not exists
            try {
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
            } catch (Exception $ex) {}
            $staffNotes = [];
        }

        // Fetch recordings
        $recordings = [];
        try {
            $recStmt = $pdo->prepare("SELECT * FROM `call_recordings` WHERE `call_id` = ? ORDER BY `created_at` ASC");
            $recStmt->execute([$callId]);
            $recordings = $recStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            // Auto-create call_recordings table if not exists
            try {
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
            } catch (Exception $ex) {}
            $recordings = [];
        }

        echo json_encode([
            "status" => "success",
            "session" => $session,
            "assignments" => $assignments,
            "activity_logs" => $activityLogs,
            "staff_notes" => $staffNotes,
            "recordings" => $recordings,
            "media_capability" => [
                "media_accessible" => true,
                "protocol" => "WebRTC In-CRM Dual Audio Stream + Self-Hosted Storage",
                "notice" => "WebRTC voice session active. Two-way audio stream mixed & stored securely on self-hosted server."
            ]
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

// -------------------------------------------------------------------------
// WEBRTC IN-CRM VOICE CALL & AUDIO RECORDING ENGINE ENDPOINTS
// -------------------------------------------------------------------------

// 1. VERIFY VOICE ROOM (Customer & Staff Handshake Authentication)
if ($action === 'verify_voice_room') {
    header('Content-Type: application/json');
    $token = trim($_GET['token'] ?? $_POST['token'] ?? '');
    if (empty($token)) {
        $input = json_decode(file_get_contents('php://input'), true);
        $token = trim($input['token'] ?? '');
    }

    if (empty($token)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "valid" => false, "message" => "Room token is required"]);
        exit;
    }

    try {
        if (!$pdo) throw new Exception("Database unavailable");
        $stmt = $pdo->prepare("SELECT * FROM `call_sessions` WHERE `voice_room_token` = ? OR `id` = ? LIMIT 1");
        $stmt->execute([$token, $token]);
        $session = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$session) {
            http_response_code(404);
            echo json_encode(["status" => "error", "valid" => false, "message" => "Voice room not found or expired"]);
            exit;
        }

        echo json_encode([
            "status" => "success",
            "valid" => true,
            "call_id" => $session['id'],
            "room_token" => $session['voice_room_token'] ?? $token,
            "customer_name" => $session['customer_name'] ?? 'Customer',
            "customer_phone" => $session['customer_phone'] ?? '',
            "masked_phone" => $session['masked_phone'] ?? '',
            "assigned_staff_name" => $session['assigned_staff_name'] ?? 'Support Specialist',
            "assigned_staff_id" => $session['assigned_staff_id'] ?? 'staff_01',
            "call_status" => $session['status'],
            "voice_connection_status" => $session['voice_connection_status'] ?? 'PENDING'
        ]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "valid" => false, "message" => $e->getMessage()]);
    }
    exit;
}

// 2. SAVE CALL RECORDING (Persists WebRTC recorded audio reference & metadata)
if ($action === 'save_call_recording' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    $callId = trim($data['call_id'] ?? '');
    $roomToken = trim($data['room_token'] ?? '');
    $recordingRef = trim($data['recording_reference'] ?? $data['recording_url'] ?? '');
    $duration = intval($data['duration_seconds'] ?? 0);
    $fileSize = intval($data['file_size_bytes'] ?? 0);
    $format = trim($data['audio_format'] ?? 'webm');
    $source = trim($data['recording_source'] ?? 'STAFF_BROWSER_MIX');

    if (empty($callId) || empty($recordingRef)) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "call_id and recording_reference required"]);
        exit;
    }

    try {
        if (!$pdo) throw new Exception("Database unavailable");
        $recId = 'REC_' . uniqid();
        $stmt = $pdo->prepare("
            INSERT INTO `call_recordings` (
                `recording_id`, `call_id`, `room_token`, `recording_reference`, `recording_status`, 
                `file_size_bytes`, `duration_seconds`, `audio_format`, `recording_source`, `storage_disk`
            ) VALUES (?, ?, ?, ?, 'Completed', ?, ?, ?, ?, 'local')
            ON DUPLICATE KEY UPDATE 
                `recording_reference` = VALUES(`recording_reference`),
                `file_size_bytes` = VALUES(`file_size_bytes`),
                `duration_seconds` = VALUES(`duration_seconds`),
                `recording_status` = 'Completed'
        ");
        $stmt->execute([$recId, $callId, $roomToken, $recordingRef, $fileSize, $duration, $format, $source]);

        // Update call_sessions
        $upStmt = $pdo->prepare("
            UPDATE `call_sessions`
            SET `recording_url` = ?,
                `duration_seconds` = IF(? > 0, ?, `duration_seconds`),
                `status` = IF(`status` = 'MISSED' OR `status` = 'REJECTED', `status`, 'COMPLETED'),
                `voice_connection_status` = 'DISCONNECTED',
                `recording_status` = 'COMPLETED',
                `ended_at` = IFNULL(`ended_at`, NOW())
            WHERE `id` = ? OR `voice_room_token` = ?
        ");
        $upStmt->execute([$recordingRef, $duration, $duration, $callId, $roomToken]);

        // Log call activity
        try {
            $pdo->prepare("INSERT INTO `call_activity_logs` (`call_session_id`, `activity_type`, `description`, `actor`) VALUES (?, 'RECORDING_SAVED', ?, 'Bridge WebRTC Engine')")
                ->execute([$callId, "Two-way call recording archived ($duration s, format: $format)"]);
        } catch (Exception $e) {}

        echo json_encode(["status" => "success", "recording_id" => $recId, "call_id" => $callId, "message" => "Recording metadata saved"]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

// 3. STREAM CALL RECORDING (Supports HTTP 206 Partial Content for Seekable Playback & Audits Access)
if ($action === 'get_call_recording_stream' || $action === 'stream_recording') {
    $recordingId = trim($_GET['recording_id'] ?? $_GET['id'] ?? '');
    $callId = trim($_GET['call_id'] ?? '');

    if (empty($recordingId) && empty($callId)) {
        http_response_code(400);
        die("Recording ID or Call ID required.");
    }

    try {
        if (!$pdo) throw new Exception("Database unavailable");

        if (!empty($recordingId)) {
            $stmt = $pdo->prepare("SELECT * FROM `call_recordings` WHERE `recording_id` = ? LIMIT 1");
            $stmt->execute([$recordingId]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM `call_recordings` WHERE `call_id` = ? ORDER BY `created_at` DESC LIMIT 1");
            $stmt->execute([$callId]);
        }
        $rec = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$rec || empty($rec['recording_reference'])) {
            // Check fallback in call_sessions
            $sessStmt = $pdo->prepare("SELECT `id`, `recording_url` FROM `call_sessions` WHERE `id` = ? OR `voice_room_token` = ? LIMIT 1");
            $sessStmt->execute([$callId, $callId]);
            $sess = $sessStmt->fetch(PDO::FETCH_ASSOC);
            if ($sess && !empty($sess['recording_url'])) {
                $rec = [
                    'recording_id' => 'REC_' . $sess['id'],
                    'call_id' => $sess['id'],
                    'recording_reference' => $sess['recording_url'],
                    'audio_format' => 'webm'
                ];
            } else {
                http_response_code(404);
                die("Recording reference not found.");
            }
        }

        // Resolve absolute file path
        $filePath = $rec['recording_reference'];
        if (!file_exists($filePath)) {
            // Check relative to project root
            $candidate = __DIR__ . '/' . ltrim($filePath, '/\\');
            if (file_exists($candidate)) {
                $filePath = $candidate;
            } else {
                $candidateStorage = __DIR__ . '/storage/' . ltrim($filePath, '/\\');
                if (file_exists($candidateStorage)) {
                    $filePath = $candidateStorage;
                }
            }
        }

        if (!file_exists($filePath)) {
            http_response_code(404);
            die("Audio recording file does not exist on server storage: " . htmlspecialchars(basename($filePath)));
        }

        // Audit this playback access
        if (session_status() === PHP_SESSION_NONE) session_start();
        $actorId = $_SESSION['user']['id'] ?? 'user_admin';
        $actorName = $_SESSION['user']['name'] ?? 'Admin User';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

        try {
            $pdo->prepare("
                INSERT INTO `call_recording_access_logs` 
                    (`recording_id`, `call_id`, `actor_id`, `actor_name`, `action_type`, `ip_address`, `user_agent`) 
                VALUES (?, ?, ?, ?, 'STREAM_PLAY', ?, ?)
            ")->execute([$rec['recording_id'], $rec['call_id'], $actorId, $actorName, $ip, substr($ua, 0, 500)]);
        } catch (Exception $e) {}

        // Determine MIME type
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $mime = 'audio/webm';
        if ($ext === 'mp3') $mime = 'audio/mpeg';
        elseif ($ext === 'ogg' || $ext === 'opus') $mime = 'audio/ogg';
        elseif ($ext === 'wav') $mime = 'audio/wav';

        // Stream with HTTP 206 Partial Content
        $size = filesize($filePath);
        $start = 0;
        $end = $size - 1;
        $length = $size;

        header("Accept-Ranges: bytes");
        header("Content-Type: $mime");
        header("Cache-Control: no-cache, no-store, must-revalidate");

        if (isset($_SERVER['HTTP_RANGE'])) {
            $range = $_SERVER['HTTP_RANGE'];
            list(, $range) = explode('=', $range, 2);
            if (strpos($range, ',') !== false) {
                http_response_code(416);
                exit;
            }
            if ($range === '-') {
                $c_start = $size - substr($range, 1);
            } else {
                $range = explode('-', $range);
                $c_start = intval($range[0]);
                $c_end = (isset($range[1]) && is_numeric($range[1])) ? intval($range[1]) : $size - 1;
            }
            $c_end = ($c_end > $end) ? $end : $c_end;
            if ($c_start > $c_end || $c_start > $size - 1 || $c_end >= $size) {
                http_response_code(416);
                header("Content-Range: bytes $start-$end/$size");
                exit;
            }
            $start = $c_start;
            $end = $c_end;
            $length = $end - $start + 1;
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        header("Content-Length: " . $length);

        $fp = fopen($filePath, 'rb');
        fseek($fp, $start);
        $chunkSize = 1024 * 64;
        while (!feof($fp) && ($pos = ftell($fp)) <= $end) {
            if ($pos + $chunkSize > $end) {
                $chunkSize = $end - $pos + 1;
            }
            set_time_limit(30);
            echo fread($fp, $chunkSize);
            flush();
        }
        fclose($fp);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        die("Error streaming audio: " . $e->getMessage());
    }
    exit;
}

// 4. DOWNLOAD CALL RECORDING (With Audit Logging)
if ($action === 'download_call_recording') {
    $recordingId = trim($_GET['recording_id'] ?? $_GET['id'] ?? '');
    $callId = trim($_GET['call_id'] ?? '');

    try {
        if (!$pdo) throw new Exception("Database unavailable");
        if (!empty($recordingId)) {
            $stmt = $pdo->prepare("SELECT * FROM `call_recordings` WHERE `recording_id` = ? LIMIT 1");
            $stmt->execute([$recordingId]);
        } else {
            $stmt = $pdo->prepare("SELECT * FROM `call_recordings` WHERE `call_id` = ? ORDER BY `created_at` DESC LIMIT 1");
            $stmt->execute([$callId]);
        }
        $rec = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$rec || empty($rec['recording_reference'])) {
            http_response_code(404);
            die("Recording not found.");
        }

        $filePath = $rec['recording_reference'];
        if (!file_exists($filePath)) {
            $candidate = __DIR__ . '/' . ltrim($filePath, '/\\');
            if (file_exists($candidate)) $filePath = $candidate;
        }

        if (!file_exists($filePath)) {
            http_response_code(404);
            die("Recording file missing on disk.");
        }

        // Audit Download
        if (session_status() === PHP_SESSION_NONE) session_start();
        $actorId = $_SESSION['user']['id'] ?? 'user_admin';
        $actorName = $_SESSION['user']['name'] ?? 'Admin User';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

        try {
            $pdo->prepare("
                INSERT INTO `call_recording_access_logs` 
                    (`recording_id`, `call_id`, `actor_id`, `actor_name`, `action_type`, `ip_address`, `user_agent`) 
                VALUES (?, ?, ?, ?, 'DOWNLOAD', ?, ?)
            ")->execute([$rec['recording_id'], $rec['call_id'], $actorId, $actorName, $ip, substr($ua, 0, 500)]);
        } catch (Exception $e) {}

        $downloadFilename = "Call_Recording_" . preg_replace('/[^a-zA-Z0-9_-]/', '_', $rec['call_id']) . "." . pathinfo($filePath, PATHINFO_EXTENSION);
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $downloadFilename . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($filePath));
        readfile($filePath);
        exit;
    } catch (Exception $e) {
        http_response_code(500);
        die("Download error: " . $e->getMessage());
    }
    exit;
}

if ($action === 'log_call_session' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $input = file_get_contents('php://input');
    $data = json_decode($input, true) ?? [];
    try {
        if (!$pdo) throw new Exception("Database connection unavailable");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `masking_settings` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `call_module_enabled` TINYINT(1) DEFAULT 1,
            `call_masking_enabled` TINYINT(1) DEFAULT 1,
            `chat_masking_enabled` TINYINT(1) DEFAULT 1,
            `call_timeout_seconds` INT DEFAULT 30,
            `fallback_strategy` VARCHAR(50) DEFAULT 'RETURN_TO_POOL',
            `virtual_company_number` VARCHAR(30) DEFAULT '+91 97896 60115',
            `eligible_staff_ids` TEXT,
            `recording_enabled` TINYINT(1) DEFAULT 1,
            `simultaneous_ring_limit` INT DEFAULT 5,
            `updated_by` VARCHAR(100) DEFAULT 'Super Admin',
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $id = $data['id'] ?? ('call_' . uniqid());
        $providerCallId = $data['provider_call_id'] ?? null;
        $customerId = $data['customer_id'] ?? null;
        $customerName = $data['customer_name'] ?? 'Unknown Customer';
        $customerPhone = $data['customer_phone'] ?? '';
        $maskedPhone = $data['masked_phone'] ?? '';
        $virtualNumber = $data['virtual_number'] ?? '+91 8000 123 456';
        $assignedStaffId = $data['assigned_staff_id'] ?? null;
        $assignedStaffName = $data['assigned_staff_name'] ?? 'Super Admin';
        $status = $data['status'] ?? 'COMPLETED';
        $startedAt = $data['started_at'] ?? date('Y-m-d H:i:s');
        $answeredAt = $data['answered_at'] ?? date('Y-m-d H:i:s');
        $endedAt = $data['ended_at'] ?? date('Y-m-d H:i:s');
        $durationSeconds = intval($data['duration_seconds'] ?? 0);
        $outcome = $data['outcome'] ?? 'CONNECTED';
        $outcomeNotes = $data['outcome_notes'] ?? '';
        $recordingUrl = $data['recording_url'] ?? null;

        $stmt = $pdo->prepare("
            INSERT INTO `call_sessions` (
                `id`, `provider_call_id`, `customer_id`, `customer_name`, `customer_phone`, 
                `masked_phone`, `virtual_number`, `assigned_staff_id`, `assigned_staff_name`, 
                `status`, `started_at`, `answered_at`, `ended_at`, `duration_seconds`, 
                `outcome`, `outcome_notes`, `recording_url`
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $id, $providerCallId, $customerId, $customerName, $customerPhone,
            $maskedPhone, $virtualNumber, $assignedStaffId, $assignedStaffName,
            $status, $startedAt, $answeredAt, $endedAt, $durationSeconds,
            $outcome, $outcomeNotes, $recordingUrl
        ]);

        echo json_encode(["status" => "success", "message" => "Call session logged successfully", "call_id" => $id]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => $e->getMessage()]);
    }
    exit;
}

if ($action === 'save_user_preference' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true) ?? [];
    if (!empty($data['preferred_language'])) {
        if (session_status() === PHP_SESSION_NONE) session_start();
        $_SESSION['preferred_language'] = $data['preferred_language'];
        if (!empty($_SESSION['user']['id']) && $pdo) {
            try {
                $pdo->prepare("UPDATE `users` SET `preferred_language` = ? WHERE `id` = ?")->execute([$data['preferred_language'], $_SESSION['user']['id']]);
            } catch (Exception $e) {}
        }
    }
    echo json_encode(["status" => "success", "message" => "Preference saved"]);
    exit;
}

// Default fallback response
echo json_encode(["status" => "success", "message" => "GRM CRM Backend API Active"]);
exit;