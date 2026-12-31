<?php
/**
 * GRM WHATSAPP CRM — REAL-TIME SERVER-SENT EVENTS (SSE) STREAM (MYSQL-ONLY)
 * Powered by the monotonic auto-increment `crm_realtime_events` table cursor
 * plus a lightweight throttled DB safety-net check for direct inserts/calls.
 *
 * Zero flat-file `live_*.json` polling • Zero 1-second timestamp skipping.
 */

date_default_timezone_set('Asia/Kolkata');

if (isset($_SERVER['HTTP_ORIGIN'])) {
    $origin = trim((string)$_SERVER['HTTP_ORIGIN']);
    $originHost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
    $serverHost = strtolower((string)explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]);
    $isLocalOrigin = in_array($originHost, ['localhost', '127.0.0.1', '::1'], true);
    if ($originHost !== '' && ($originHost === $serverHost || $isLocalOrigin)) {
        header("Access-Control-Allow-Origin: {$origin}");
        header("Access-Control-Allow-Credentials: true");
        header("Access-Control-Max-Age: 86400");
    }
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

// Require verified PHP session before opening event stream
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
if (empty($_SESSION['user']) || empty($_SESSION['user']['id'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['status' => 'error', 'code' => 'UNAUTHORIZED', 'message' => 'Authentication required.']);
    exit;
}

// 1. SSE Required Stream Headers
header('Content-Type: text/event-stream; charset=UTF-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');
if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}
@ini_set('zlib.output_compression', '0');
@ini_set('implicit_flush', '1');
@set_time_limit(35);

// 2. CRUCIAL: Release session lock immediately
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// 3. Clear all active PHP output buffers
while (ob_get_level() > 0) {
    @ob_end_flush();
}
@ob_implicit_flush(true);

// 4. Resolve cursors (epoch for legacy message safety-net, monotonic BIGINT id for outbox)
$since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
if ($since <= 0) {
    $since = time() - 3;
}
$lastEventId = isset($_GET['last_event_id']) ? (int)$_GET['last_event_id'] : 0;
if (!empty($_SERVER['HTTP_LAST_EVENT_ID'])) {
    $hdrId = (int)$_SERVER['HTTP_LAST_EVENT_ID'];
    // Ignore legacy epoch-sized Last-Event-ID headers (> 1,000,000,000) when initializing auto-increment cursor
    if ($hdrId > 0 && $hdrId < 1000000000) {
        $lastEventId = max($lastEventId, $hdrId);
    }
}

// 5. Connect strictly to MySQL
require_once __DIR__ . '/config/db.php';
$pdo = function_exists('getDBConnection') ? getDBConnection() : null;

// On fresh connect without last_event_id, start at current MAX(id) so we only push new live events
if ($pdo && $lastEventId <= 0) {
    try {
        $maxRow = $pdo->query("SELECT COALESCE(MAX(`id`), 0) FROM `crm_realtime_events`")->fetchColumn();
        $lastEventId = (int)$maxRow;
    } catch (\Throwable $e) {
        $lastEventId = 0;
    }
}

echo "retry: 1500\n\n";
echo ": sse_connected db_only=1 last_event_id={$lastEventId} at " . date('Y-m-d H:i:s') . "\n\n";
flush();

$startTime = time();
$lastPingTime = time();
$lastDbSafetyCheck = 0;
$maxExecutionSeconds = 10; // Fast recycle when running as fallback (primary live push runs on Node.js Socket.IO)

$emittedMsgUids = [];
$emittedStatusKeys = [];
$outboxAvailable = true;

while (true) {
    if (connection_aborted()) {
        break;
    }

    $currentTime = time();
    $maxEpoch = $since;
    $newMessages = [];
    $assignments = [];
    $incomingCalls = [];
    $updatedCustomers = [];
    $updatedAccounts = [];
    $pendingStatusEvents = [];
    $needAccountsRefresh = false;

    // --- CHECK 1: O(1) Indexed MySQL Realtime Outbox (Primary Cursor, 250ms latency) ---
    if ($pdo && $outboxAvailable) {
        try {
            $evStmt = $pdo->prepare("
                SELECT `id`, `event_type`, `payload_json`
                FROM `crm_realtime_events`
                WHERE `id` > :last_id
                ORDER BY `id` ASC
                LIMIT 50
            ");
            $evStmt->execute([':last_id' => $lastEventId]);
            $events = $evStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($events as $ev) {
                $eid = (int)$ev['id'];
                if ($eid > $lastEventId) {
                    $lastEventId = $eid;
                }
                $type = (string)$ev['event_type'];
                $payload = json_decode((string)$ev['payload_json'], true);
                if (!is_array($payload)) continue;

                if ($type === 'message_status_update') {
                    $suUid = (string)($payload['message_uid'] ?? '');
                    $suWaId = (string)($payload['whatsapp_msg_id'] ?? '');
                    $suStatus = strtoupper((string)($payload['status'] ?? ''));
                    $suKey = $suUid . '|' . $suWaId . '|' . $suStatus;
                    if ($suStatus !== '' && !isset($emittedStatusKeys[$suKey])) {
                        $emittedStatusKeys[$suKey] = true;
                        $pendingStatusEvents[] = [
                            'event_id' => $eid,
                            'message_uid' => $suUid,
                            'whatsapp_msg_id' => $suWaId,
                            'account_id' => $payload['account_id'] ?? 'account_1',
                            'remote_jid' => $payload['remote_jid'] ?? null,
                            'status' => $suStatus
                        ];
                    }
                } elseif ($type === 'assignment_updated') {
                    $assignments[] = $payload;
                } elseif ($type === 'customer_updated') {
                    $updatedCustomers[] = $payload;
                } elseif ($type === 'accounts_updated') {
                    $needAccountsRefresh = true;
                } elseif ($type === 'auto_assign_settings_updated') {
                    echo "id: {$eid}\n";
                    echo "event: auto_assign_settings_updated\n";
                    echo "data: " . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
                    flush();
                } elseif ($type === 'new_message') {
                    $uid = (string)($payload['message_uid'] ?? ($payload['id'] ?? ''));
                    if ($uid !== '' && !isset($emittedMsgUids[$uid])) {
                        $emittedMsgUids[$uid] = true;
                        $newMessages[] = $payload;
                    }
                }
            }
        } catch (\Throwable $e) {
            if (stripos($e->getMessage(), "doesn't exist") !== false || stripos($e->getMessage(), '42S02') !== false) {
                $outboxAvailable = false;
            }
        }
    }

    // --- CHECK 2: Throttled 2s DB Safety-Net for direct inserts, receipts & ringing calls ---
    if ($pdo && ($currentTime - $lastDbSafetyCheck) >= 2) {
        $lastDbSafetyCheck = $currentTime;
        try {
            // New messages directly in `messages` table (inclusive >= with dedupe avoids same-second skips)
            $mStmt = $pdo->prepare("
                SELECT m.*,
                       c.name as customer_name,
                       c.phone as customer_phone,
                       c.assigned_to as customer_assigned_to,
                       (SELECT q.assigned_to FROM `queries` q
                        WHERE q.customer_id = m.customer_id
                          AND q.assigned_to IS NOT NULL AND q.assigned_to != '' AND UPPER(q.assigned_to) != 'UNASSIGNED'
                        LIMIT 1) AS query_assigned_to
                FROM `messages` m
                LEFT JOIN `customers` c ON m.customer_id = c.id
                WHERE m.timestamp_epoch >= :s1
                ORDER BY m.id ASC
                LIMIT 50
            ");
            $mStmt->execute([':s1' => $since]);
            foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $dm) {
                $uid = (string)($dm['message_uid'] ?: $dm['id']);
                if (!isset($emittedMsgUids[$uid])) {
                    $emittedMsgUids[$uid] = true;
                    $epoch = !empty($dm['timestamp_epoch']) ? (int)$dm['timestamp_epoch'] : (!empty($dm['created_at']) ? strtotime($dm['created_at']) : $currentTime);
                    $cOwn = strtoupper(trim((string)($dm['customer_assigned_to'] ?? '')));
                    $qOwn = strtoupper(trim((string)($dm['query_assigned_to'] ?? '')));
                    $resolvedAssigned = ($cOwn !== '' && $cOwn !== 'UNASSIGNED' && $cOwn !== 'NULL')
                        ? trim((string)$dm['customer_assigned_to'])
                        : (($qOwn !== '' && $qOwn !== 'UNASSIGNED' && $qOwn !== 'NULL') ? trim((string)$dm['query_assigned_to']) : null);
                    $newMessages[] = [
                        'id' => $uid,
                        'message_uid' => $uid,
                        'whatsapp_msg_id' => $dm['whatsapp_msg_id'] ?? null,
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
                        'received_on_number' => $dm['received_on_number'] ?? '',
                        'priority' => 'HIGH',
                        'assigned_to' => $resolvedAssigned,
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

            // Recent outbound read receipts from MySQL (cursor-scoped window avoids replaying 5m of receipts on every 10s recycle)
            $receiptWindowSince = max($since - 5, $currentTime - 30);
            $stStmt = $pdo->prepare("
                SELECT `message_uid`, `whatsapp_msg_id`, `account_id`, `remote_jid`, `status`
                FROM `messages`
                WHERE `direction` = 'outbound'
                  AND UPPER(COALESCE(`status`, '')) IN ('SENT', 'DELIVERED', 'READ', 'PLAYED')
                  AND `timestamp_epoch` >= :receipt_since
                ORDER BY `id` DESC
                LIMIT 50
            ");
            $stStmt->execute([':receipt_since' => $receiptWindowSince]);
            if ($stStmt) {
                foreach ($stStmt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
                    $srUid = (string)($sr['message_uid'] ?? '');
                    $srWaId = (string)($sr['whatsapp_msg_id'] ?? '');
                    $srStatus = strtoupper((string)($sr['status'] ?? ''));
                    $srKey = $srUid . '|' . $srWaId . '|' . $srStatus;
                    if ($srStatus !== '' && !isset($emittedStatusKeys[$srKey])) {
                        $emittedStatusKeys[$srKey] = true;
                        $pendingStatusEvents[] = [
                            'event_id' => $lastEventId,
                            'message_uid' => $srUid,
                            'whatsapp_msg_id' => $srWaId,
                            'account_id' => $sr['account_id'] ?? 'account_1',
                            'remote_jid' => $sr['remote_jid'] ?? null,
                            'status' => $srStatus
                        ];
                    }
                }
            }

            // Ringing phone calls
            $cStmt = $pdo->query("
                SELECT * FROM `call_sessions`
                WHERE `status` = 'RINGING'
                  AND TIMESTAMPDIFF(SECOND, `started_at`, NOW()) <= 45
                ORDER BY `started_at` DESC
                LIMIT 3
            ");
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $rc) {
                $rc['call_id'] = $rc['id'];
                $rc['epoch'] = !empty($rc['started_at']) ? strtotime($rc['started_at']) : $currentTime;
                $incomingCalls[] = $rc;
            }
        } catch (\Throwable $e) {
            // Non-blocking: continue stream on transient DB error
        }
    }

    if ($needAccountsRefresh && $pdo) {
        try {
            $waRows = $pdo->query("SELECT * FROM `whatsapp_accounts` ORDER BY `id` ASC")->fetchAll(PDO::FETCH_ASSOC);
            $updatedAccounts = array_map(function($a) {
                return [
                    'id' => $a['account_slot'] ?? $a['id'],
                    'account_slot' => $a['account_slot'] ?? $a['id'],
                    'label' => $a['display_name'] ?? 'WhatsApp Line',
                    'name' => $a['display_name'] ?? 'WhatsApp Line',
                    'phone' => $a['phone_number'] ?? '',
                    'phone_number' => $a['phone_number'] ?? '',
                    'status' => strtoupper($a['status'] ?? 'DISCONNECTED'),
                    'qr_image' => $a['qr_code'] ?? null,
                    'connected_number' => $a['phone_number'] ?? 'Awaiting Link'
                ];
            }, $waRows);
        } catch (\Throwable $e) {}
    }

    if ($maxEpoch > $since) {
        $since = $maxEpoch;
    }

    // --- EMIT STATUS / READ RECEIPT UPDATES IMMEDIATELY ---
    if (!empty($pendingStatusEvents)) {
        foreach ($pendingStatusEvents as $pe) {
            echo "id: {$pe['event_id']}\n";
            echo "event: message_status_update\n";
            echo "data: " . json_encode([
                'type' => 'message_status_update',
                'last_event_id' => $lastEventId,
                'data' => [
                    'message_uid' => $pe['message_uid'],
                    'whatsapp_msg_id' => $pe['whatsapp_msg_id'],
                    'account_id' => $pe['account_id'],
                    'remote_jid' => $pe['remote_jid'],
                    'status' => $pe['status']
                ]
            ], JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        flush();
    }

    // --- EMIT MAIN DATA EVENT ---
    if (!empty($newMessages) || !empty($assignments) || !empty($incomingCalls) || !empty($updatedCustomers) || !empty($updatedAccounts)) {
        echo "id: {$lastEventId}\n";
        echo "event: message\n";
        echo "data: " . json_encode([
            'status' => 'success',
            'last_event_id' => $lastEventId,
            'messages' => $newMessages,
            'assignments' => $assignments,
            'incoming_calls' => $incomingCalls,
            'updated_customers' => $updatedCustomers,
            'whatsapp_accounts' => $updatedAccounts,
            'server_time' => $currentTime
        ], JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();
    }

    // Keep-alive heartbeat every 10s
    if (($currentTime - $lastPingTime) >= 10) {
        echo ": ping {$currentTime}\n\n";
        flush();
        $lastPingTime = $currentTime;
    }

    if (($currentTime - $startTime) >= $maxExecutionSeconds) {
        echo ": recycle\n\n";
        flush();
        break;
    }

    // 250ms loop against O(1) indexed primary key query
    usleep(250000);
}
