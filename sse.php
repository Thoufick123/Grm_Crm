<?php
/**
 * GRM WHATSAPP CRM — REAL-TIME SERVER-SENT EVENTS (SSE) STREAM
 * Replaces 2.5s short-polling with low-latency (< 50ms) push notifications.
 *
 * Capabilities:
 * 1. Pushes inbound WhatsApp messages instantly as they arrive.
 * 2. Pushes live query assignments and lead status updates.
 * 3. Pushes ringing incoming calls in real time.
 * 4. Pushes periodic heartbeat ping every 10s to keep proxies alive.
 * 5. Safely releases PHP session lock immediately to prevent blocking normal app requests.
 * 6. Disables output buffering and FastCGI/Nginx buffering.
 * 7. Gracefully recycles stream after 25s for shared hosting / Apache slot efficiency.
 */

// Handle Cross-Origin if bridge and web front run on separate origins/ports
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header("Access-Control-Allow-Credentials: true");
    header("Access-Control-Max-Age: 86400");
}
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        header("Access-Control-Allow-Methods: GET, OPTIONS");
    }
    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
    exit(0);
}

// 1. SSE Required Stream Headers
header('Content-Type: text/event-stream; charset=UTF-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no'); // Tell Nginx / FastCGI not to buffer the stream
if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}
@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
@set_time_limit(35);

// 2. CRUCIAL: Release session lock immediately
// Prevents PHP file session locking from halting concurrent user clicks/API calls
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// 3. Clear all active PHP output buffers
while (ob_get_level() > 0) {
    @ob_end_flush();
}
@ob_implicit_flush(true);

// 4. Resolve starting timestamp epoch
$since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
if (isset($_SERVER['HTTP_LAST_EVENT_ID']) && !empty($_SERVER['HTTP_LAST_EVENT_ID'])) {
    $since = max($since, (int)$_SERVER['HTTP_LAST_EVENT_ID']);
}
if ($since <= 0) {
    $since = time() - 3;
}

// 5. Connect to database & prepare file paths
require_once __DIR__ . '/config/db.php';
$pdo = function_exists('getDBConnection') ? getDBConnection() : null;
$messagesFile = __DIR__ . '/live_messages_queue.json';
$callsFile = __DIR__ . '/live_incoming_calls.json';
$cUpdatesFile = __DIR__ . '/live_customer_updates.json';
$lastCUpdatesMtime = file_exists($cUpdatesFile) ? (int)filemtime($cUpdatesFile) : 0;
$accUpdatesFile = __DIR__ . '/live_account_updates.json';
$lastAccUpdatesMtime = file_exists($accUpdatesFile) ? (int)filemtime($accUpdatesFile) : 0;
$assignsFile = __DIR__ . '/live_assignments_queue.json';
$lastAssignsMtime = file_exists($assignsFile) ? (int)filemtime($assignsFile) : 0;
$autoAssignSettingsFile = __DIR__ . '/live_auto_assign_settings.json';
$lastAutoAssignMtime = file_exists($autoAssignSettingsFile) ? (int)filemtime($autoAssignSettingsFile) : 0;

// Tell browser's EventSource to reconnect automatically in 1.5s if stream disconnects
echo "retry: 1500\n\n";
echo ": sse_connected at " . date('Y-m-d H:i:s') . "\n\n";
flush();

$startTime = time();
$lastPingTime = time();
$lastDbCheckTime = 0; // Run DB delta check immediately once, then every 3s
$maxExecutionSeconds = isset($maxExecutionSeconds) ? (int)$maxExecutionSeconds : 18; // Recycled every 18s to quickly release PHP workers on shared hosting

$lastQueueMtime = file_exists($messagesFile) ? (int)filemtime($messagesFile) : 0;
$lastCallsMtime = file_exists($callsFile) ? (int)filemtime($callsFile) : 0;

// Track emitted message IDs during this connection to prevent duplicates
$emittedMsgUids = [];
$emittedAsgnUids = [];
$emittedStatusKeys = [];
$statusQueueFile = __DIR__ . '/live_status_updates.json';

while (true) {
    // Break immediately if browser closed tab or aborted connection
    if (connection_aborted()) {
        break;
    }

    $currentTime = time();
    $maxEpoch = $since;
    $newMessages = [];
    $assignments = [];
    $incomingCalls = [];
    $updatedCustomers = [];

    clearstatcache(true, $messagesFile);
    clearstatcache(true, $assignsFile);
    clearstatcache(true, $callsFile);
    clearstatcache(true, $cUpdatesFile);
    clearstatcache(true, $accUpdatesFile);
    clearstatcache(true, $statusQueueFile);

    // --- CHECK 1: New Inbound Messages from live_messages_queue.json ---
    if (file_exists($messagesFile)) {
        $curQueueMtime = (int)filemtime($messagesFile);
        if ($curQueueMtime >= $lastQueueMtime || ($curQueueMtime >= ($since - 2))) {
            $lastQueueMtime = $curQueueMtime;
            $rawQueue = @file_get_contents($messagesFile);
            $queue = $rawQueue ? json_decode($rawQueue, true) : null;
            if (is_array($queue)) {
                foreach ($queue as $item) {
                    $itemEpoch = (int)($item['timestamp_epoch'] ?? 0);
                    $uid = (string)($item['id'] ?? ($item['message_uid'] ?? ''));
                    if ($itemEpoch > $since && !isset($emittedMsgUids[$uid])) {
                        $newMessages[] = $item;
                        $emittedMsgUids[$uid] = true;
                        if ($itemEpoch > $maxEpoch) {
                            $maxEpoch = $itemEpoch;
                        }
                    }
                }
            }
        }
    }

    // --- CHECK 1B: Real-time Query / Lead Assignments from live_assignments_queue.json ---
    if (file_exists($assignsFile)) {
        $curAssignMtime = (int)filemtime($assignsFile);
        if ($curAssignMtime >= $lastAssignsMtime || ($curAssignMtime >= ($since - 2))) {
            $lastAssignsMtime = $curAssignMtime;
            $rawAsgn = @file_get_contents($assignsFile);
            $asgnQueue = $rawAsgn ? json_decode($rawAsgn, true) : null;
            if (is_array($asgnQueue)) {
                foreach ($asgnQueue as $asgnItem) {
                    $itemEpoch = (int)($asgnItem['timestamp_epoch'] ?? 0);
                    $asgnUid = (string)($asgnItem['id'] ?? ($asgnItem['query_id'] ?? ''));
                    if ($itemEpoch >= ($since - 1) && !isset($emittedAsgnUids[$asgnUid])) {
                        $assignments[] = $asgnItem;
                        $emittedAsgnUids[$asgnUid] = true;
                        if ($itemEpoch > $maxEpoch) {
                            $maxEpoch = $itemEpoch;
                        }
                    }
                }
            }
        }
    }

    // --- CHECK 2: Database Messages & Lead Assignments (throttled to every 3s; file queues remain 200ms instant) ---
    if ($pdo && ($currentTime - $lastDbCheckTime) >= 3) {
        $lastDbCheckTime = $currentTime;
        try {
            // Delta query for new messages
            $mStmt = $pdo->prepare("
                SELECT m.*, c.name as customer_name, c.phone as customer_phone 
                FROM `messages` m
                LEFT JOIN `customers` c ON m.customer_id = c.id
                WHERE (m.timestamp_epoch > :s1 OR (m.created_at IS NOT NULL AND m.created_at >= FROM_UNIXTIME(:s2)))
                ORDER BY m.id ASC LIMIT 25
            ");
            $mStmt->execute([':s1' => $since, ':s2' => $since]);
            $dbMsgs = $mStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($dbMsgs as $dm) {
                $uid = (string)($dm['message_uid'] ?: $dm['id']);
                if (!isset($emittedMsgUids[$uid])) {
                    $emittedMsgUids[$uid] = true;
                    $epoch = !empty($dm['timestamp_epoch']) ? (int)$dm['timestamp_epoch'] : (!empty($dm['created_at']) ? strtotime($dm['created_at']) : time());
                    $newMessages[] = [
                        'id' => $uid,
                        'message_uid' => $uid,
                        'customer_id' => $dm['customer_id'] ?? null,
                        'sender' => $dm['sender'] ?? ($dm['direction'] === 'outbound' ? 'staff' : 'customer'),
                        'sender_name' => $dm['sender_name'] ?: ($dm['customer_name'] ?: 'Customer'),
                        'sender_phone' => $dm['sender_phone'] ?: ($dm['customer_phone'] ?: ''),
                        'sender_jid' => $dm['sender_jid'] ?? null,
                        'message_text' => $dm['message_text'] ?: ($dm['text'] ?: ''),
                        'text' => $dm['message_text'] ?: ($dm['text'] ?: ''),
                        'type' => $dm['media_type'] ?: 'text',
                        'media_url' => $dm['media_url'] ?? null,
                        'duration' => $dm['audio_duration'] ?? null,
                        'account_id' => $dm['account_id'] ?: 'account_1',
                        'received_on_number' => $dm['received_on_number'] ?? '+91 97896 60115',
                        'priority' => 'HIGH',
                        'assigned_to' => 'UNASSIGNED',
                        'source' => $dm['source'] ?: 'REAL_WHATSAPP_LIVE',
                        'timestamp_epoch' => $epoch,
                        'received_at' => $dm['time_str'] ?: (!empty($dm['created_at']) ? date("h:i A", strtotime($dm['created_at'])) : date("h:i A")),
                        'direction' => $dm['direction'] ?? ($dm['sender'] === 'staff' ? 'outbound' : 'inbound'),
                        'is_outbound' => ($dm['direction'] === 'outbound' || $dm['sender'] === 'staff'),
                        'is_bot' => (bool)$dm['is_bot'],
                        'status' => $dm['status'] ?: 'DELIVERED'
                    ];
                    if ($epoch > $maxEpoch) {
                        $maxEpoch = $epoch;
                    }
                }
            }

            // Delta query for query lead assignments updated since last check
            $qStmt = $pdo->prepare("
                SELECT q.id, q.customer_id, q.assigned_to, q.status, c.phone, c.name 
                FROM `queries` q 
                LEFT JOIN `customers` c ON q.customer_id = c.id 
                WHERE q.assigned_to IS NOT NULL 
                  AND q.assigned_to != 'UNASSIGNED' 
                  AND (
                    (q.updated_at IS NOT NULL AND q.updated_at >= FROM_UNIXTIME(:since1)) 
                    OR (q.created_at IS NOT NULL AND q.created_at >= FROM_UNIXTIME(:since2))
                  )
                LIMIT 50
            ");
            $qStmt->execute([':since1' => $since, ':since2' => $since]);
            $qRows = $qStmt->fetchAll(PDO::FETCH_ASSOC);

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

            // Delta query for ringing phone calls
            $cStmt = $pdo->query("
                SELECT * FROM `call_sessions` 
                WHERE `status` = 'RINGING' 
                  AND TIMESTAMPDIFF(SECOND, `started_at`, NOW()) <= 45
                ORDER BY `started_at` DESC 
                LIMIT 3
            ");
            $callRows = $cStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($callRows as $rc) {
                $rc['call_id'] = $rc['id'];
                $rc['epoch'] = !empty($rc['started_at']) ? strtotime($rc['started_at']) : time();
                $incomingCalls[] = $rc;
            }
        } catch (\Throwable $e) {
            // Non-blocking: continue stream on intermittent DB connection glitch
        }
    }

    // --- CHECK 3: Check incoming calls file fallback ---
    if (empty($incomingCalls) && file_exists($callsFile)) {
        $curCallsMtime = (int)filemtime($callsFile);
        if ($curCallsMtime >= $lastCallsMtime || (time() - $curCallsMtime < 45)) {
            $lastCallsMtime = $curCallsMtime;
            $fCalls = @json_decode(@file_get_contents($callsFile), true) ?: [];
            foreach ($fCalls as $fc) {
                $t = isset($fc['started_at']) ? strtotime($fc['started_at']) : time();
                if ((time() - $t) < 45 && ($fc['status'] ?? '') === 'RINGING') {
                    $incomingCalls[] = $fc;
                }
            }
        }
    }

    // --- CHECK 4: Updated Customer Profiles (Multi-User Live Sync) ---
    if (file_exists($cUpdatesFile)) {
        $curCUpdatesMtime = (int)filemtime($cUpdatesFile);
        if ($curCUpdatesMtime >= $lastCUpdatesMtime || ($curCUpdatesMtime >= ($since - 2))) {
            $lastCUpdatesMtime = $curCUpdatesMtime;
            $rawCUpdates = @file_get_contents($cUpdatesFile);
            $cQueue = $rawCUpdates ? json_decode($rawCUpdates, true) : null;
            if (is_array($cQueue)) {
                foreach ($cQueue as $cItem) {
                    $itemEpoch = (int)($cItem['timestamp_epoch'] ?? 0);
                    if ($itemEpoch > $since) {
                        $updatedCustomers[] = $cItem;
                        if ($itemEpoch > $maxEpoch) {
                            $maxEpoch = $itemEpoch;
                        }
                    }
                }
            }
        }
    }

    if ($pdo) {
        try {
            $custStmt = $pdo->prepare("
                SELECT id, code, name, phone, whatsapp, alt_phone, email, gender, age, address, alt_address, notes, customer_type, avatar, updated_at
                FROM `customers`
                WHERE updated_at IS NOT NULL AND updated_at >= FROM_UNIXTIME(:s_cust)
                LIMIT 25
            ");
            $custStmt->execute([':s_cust' => $since]);
            $dbCustUpdates = $custStmt->fetchAll(PDO::FETCH_ASSOC);
            $seenCustIds = array_flip(array_column($updatedCustomers, 'id'));
            foreach ($dbCustUpdates as $dcu) {
                if (!isset($seenCustIds[$dcu['id']])) {
                    $dcu['altPhone'] = $dcu['alt_phone'] ?? '';
                    $dcu['altAddress'] = $dcu['alt_address'] ?? '';
                    $updatedCustomers[] = $dcu;
                    $updEpoch = !empty($dcu['updated_at']) ? strtotime($dcu['updated_at']) : time();
                    if ($updEpoch > $maxEpoch) $maxEpoch = $updEpoch;
                }
            }
        } catch (\Throwable $e) {}
    }

    if ($maxEpoch > $since) {
        $since = $maxEpoch;
    }

    // --- CHECK 4: Real-time Multi-WhatsApp Accounts & Connection State Sync ---
    $updatedAccounts = [];
    if (file_exists($accUpdatesFile)) {
        $curAccMtime = (int)filemtime($accUpdatesFile);
        if ($curAccMtime > $lastAccUpdatesMtime) {
            $lastAccUpdatesMtime = $curAccMtime;
            $waList = [];
            if ($pdo) {
                try {
                    $waStmt = $pdo->query("SELECT * FROM `whatsapp_accounts` ORDER BY `id` ASC");
                    $waList = $waStmt->fetchAll(PDO::FETCH_ASSOC);
                } catch (\Throwable $e) {}
            }
            if (empty($waList)) {
                $cFile = __DIR__ . '/whatsapp_account_config.json';
                if (file_exists($cFile)) {
                    $cData = json_decode(file_get_contents($cFile), true);
                    $waList = $cData['connected_lines'] ?? [];
                }
            }
            if (!empty($waList)) {
                $waList = array_values(array_filter($waList, function($a) {
                    $slot = $a['account_slot'] ?? $a['id'] ?? '';
                    $name = $a['display_name'] ?? ($a['label'] ?? '');
                    if (in_array($slot, ['account_3', 'account_4', 'account_5']) || strpos($slot, 'account_1795') === 0) return false;
                    if (strpos($name, 'Customer Support') !== false || strpos($name, 'Wholesale') !== false || strpos($name, 'VIP Fast-Track') !== false) return false;
                    return true;
                }));
                $updatedAccounts = array_map(function($a) {
                    return [
                        'id' => $a['account_slot'] ?? $a['id'],
                        'account_slot' => $a['account_slot'] ?? $a['id'],
                        'label' => $a['display_name'] ?? ($a['label'] ?? 'WhatsApp Line'),
                        'name' => $a['display_name'] ?? ($a['label'] ?? 'WhatsApp Line'),
                        'phone' => $a['phone_number'] ?? '',
                        'phone_number' => $a['phone_number'] ?? '',
                        'status' => strtoupper($a['status'] ?? 'DISCONNECTED'),
                        'qr_image' => $a['qr_code'] ?? null,
                        'connected_number' => $a['phone_number'] ?? 'Awaiting Link'
                    ];
                }, $waList);
            }
        }
    }

    // --- CHECK 6: Message Status / Read Receipt Updates ---
    if (file_exists($statusQueueFile)) {
        $sq = [];
        $sfp = @fopen($statusQueueFile, 'r');
        if ($sfp) {
            if (@flock($sfp, LOCK_SH)) {
                $rawSq = stream_get_contents($sfp);
                $sq = $rawSq ? (json_decode($rawSq, true) ?: []) : [];
                @flock($sfp, LOCK_UN);
            }
            fclose($sfp);
        }
        $maxStatusEpoch = $since;
        foreach ($sq as $su) {
            $suEpoch = (int)($su['timestamp_epoch'] ?? 0);
            $suUid = (string)($su['message_uid'] ?? '');
            $suWaId = (string)($su['whatsapp_msg_id'] ?? '');
            $suStatus = strtoupper((string)($su['status'] ?? 'SENT'));
            $suKey = $suUid . '|' . $suWaId . '|' . $suStatus . '|' . $suEpoch;
            if ($suEpoch >= ($since - 1) && !isset($emittedStatusKeys[$suKey])) {
                $emittedStatusKeys[$suKey] = true;
                echo "id: {$suEpoch}\n";
                echo "event: message_status_update\n";
                echo "data: " . json_encode([
                    'type' => 'message_status_update',
                    'data' => [
                        'message_uid' => $suUid,
                        'whatsapp_msg_id' => $suWaId,
                        'account_id' => $su['account_id'] ?? 'account_1',
                        'remote_jid' => $su['remote_jid'] ?? null,
                        'status' => $suStatus
                    ]
                ], JSON_UNESCAPED_UNICODE) . "\n\n";
                if ($suEpoch > $maxStatusEpoch) $maxStatusEpoch = $suEpoch;
            }
        }
        if ($maxStatusEpoch > $since) $since = $maxStatusEpoch;
    }

    // --- CHECK 6: Real-time Auto-Assign Settings Sync across Admin Tabs ---
    if (file_exists($autoAssignSettingsFile)) {
        $curAaMtime = (int)filemtime($autoAssignSettingsFile);
        if ($curAaMtime > $lastAutoAssignMtime) {
            $lastAutoAssignMtime = $curAaMtime;
            $rawAa = @file_get_contents($autoAssignSettingsFile);
            $aaData = $rawAa ? json_decode($rawAa, true) : null;
            if (is_array($aaData)) {
                echo "id: " . time() . "\n";
                echo "event: auto_assign_settings_updated\n";
                echo "data: " . json_encode($aaData, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
            }
        }
    }

    // --- EMIT REAL-TIME SSE EVENT WHEN NEW DATA ARRIVES ---
    if (!empty($newMessages) || !empty($assignments) || !empty($incomingCalls) || !empty($updatedCustomers) || !empty($updatedAccounts)) {
        echo "id: {$since}\n";
        echo "event: message\n";
        echo "data: " . json_encode([
            'status' => 'success',
            'messages' => $newMessages,
            'assignments' => $assignments,
            'incoming_calls' => $incomingCalls,
            'updated_customers' => $updatedCustomers,
            'whatsapp_accounts' => $updatedAccounts,
            'server_time' => time()
        ], JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
    }

    // Send keep-alive heartbeat ping every 10 seconds
    if (($currentTime - $lastPingTime) >= 10) {
        echo ": ping " . $currentTime . "\n\n";
        flush();
        $lastPingTime = $currentTime;
    }

    // Recycle after 25s so PHP does not exceed max execution time and Apache stays responsive
    if (($currentTime - $startTime) >= $maxExecutionSeconds) {
        echo ": recycle\n\n";
        flush();
        break;
    }

    // Sleep for 200ms for near-instant (~0s) SSE push latency
    usleep(200000);
}
