<?php
/**
 * GRM CRM — Meta WhatsApp Cloud API Webhook Ingestion Engine
 * Handles Meta Webhook Verification and Ingests Live Inbound WhatsApp Messages & Voice Notes
 */
date_default_timezone_set('Asia/Kolkata');
header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");

$configFile = __DIR__ . '/whatsapp_account_config.json';
$logsFile = __DIR__ . '/webhook_logs.json';

// Fetch current configured account
$accountConfig = [
    "phone_number" => "+91 98765 43210",
    "webhook_verify_token" => "GRM_WHATSAPP_SECRET_VERIFY_TOKEN_2026"
];
if (file_exists($configFile)) {
    $accountConfig = json_decode(file_get_contents($configFile), true) ?: $accountConfig;
}

// 1. Meta Webhook Verification Handshake (GET)
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';

    $expectedToken = $accountConfig['webhook_verify_token'] ?? 'GRM_WHATSAPP_SECRET_VERIFY_TOKEN_2026';

    if ($mode === 'subscribe' && $token === $expectedToken) {
        http_response_code(200);
        echo $challenge;
        exit;
    } else {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Invalid verification token"]);
        exit;
    }
}

// 2. Incoming WhatsApp Message Ingestion (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $payload = json_decode($input, true);

    // Handle Baileys Bridge Message Status / Read Receipt Updates (authenticated + monotonic + account/direction-scoped)
    if (is_array($payload) && ($payload['event'] ?? '') === 'message_status') {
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
        if ($configuredSecret === '' || $providedSecret === '' || !hash_equals($configuredSecret, $providedSecret)) {
            http_response_code(401);
            echo json_encode(["status" => "error", "message" => "Unauthorized receipt update"]);
            exit;
        }

        $waMsgId = trim((string)($payload['whatsapp_msg_id'] ?? ''));
        $accountId = trim((string)($payload['account_id'] ?? ''));
        $newStatus = strtoupper(trim((string)($payload['status'] ?? '')));
        $updated = false;
        if ($waMsgId !== '' && $accountId !== '' && in_array($newStatus, ['SENT', 'DELIVERED', 'READ', 'PLAYED'], true)) {
            require_once __DIR__ . '/config/db.php';
            $pdo = function_exists('getDBConnection') ? getDBConnection() : null;
            if ($pdo) {
                $stmt = $pdo->prepare("
                    UPDATE `messages`
                    SET `status` = CASE
                        WHEN ? = 'PLAYED' AND COALESCE(UPPER(`status`), '') IN ('', 'SENDING', 'PENDING', 'SENT', 'DELIVERED', 'READ') THEN 'PLAYED'
                        WHEN ? = 'READ' AND COALESCE(UPPER(`status`), '') IN ('', 'SENDING', 'PENDING', 'SENT', 'DELIVERED') THEN 'READ'
                        WHEN ? = 'DELIVERED' AND COALESCE(UPPER(`status`), '') IN ('', 'SENDING', 'PENDING', 'SENT') THEN 'DELIVERED'
                        WHEN ? = 'SENT' AND COALESCE(UPPER(`status`), '') IN ('', 'SENDING', 'PENDING') THEN 'SENT'
                        ELSE `status`
                    END
                    WHERE `whatsapp_msg_id` = ? AND `account_id` = ? AND `direction` = 'outbound'
                ");
                $stmt->execute([$newStatus, $newStatus, $newStatus, $newStatus, $waMsgId, $accountId]);
                $updated = ($stmt->rowCount() > 0);
                if ($updated && function_exists('publishRealtimeEvent')) {
                    publishRealtimeEvent($pdo, 'message_status_update', [
                        'message_uid' => $waMsgId,
                        'whatsapp_msg_id' => $waMsgId,
                        'account_id' => $accountId,
                        'remote_jid' => $payload['remote_jid'] ?? null,
                        'status' => $newStatus,
                        'timestamp_epoch' => time()
                    ]);
                }
            }
        }
        echo json_encode(["status" => "success", "event" => "message_status", "updated" => $updated]);
        exit;
    }

    // Verify Meta X-Hub-Signature-256 HMAC when META_APP_SECRET is configured
    $metaAppSecret = (string)(getenv('META_APP_SECRET') ?: ($_ENV['META_APP_SECRET'] ?? ''));
    if ($metaAppSecret === '' && is_readable(__DIR__ . '/.env')) {
        $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($envLines)) {
            foreach ($envLines as $envLine) {
                $envLine = trim($envLine);
                if ($envLine === '' || $envLine[0] === '#') continue;
                if (preg_match('/^META_APP_SECRET\s*=\s*(.*)$/', $envLine, $m)) {
                    $metaAppSecret = trim($m[1], " \t\n\r\0\x0B\"'");
                    break;
                }
            }
        }
    }
    if ($metaAppSecret !== '') {
        $sigHeader = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
        $expectedSig = 'sha256=' . hash_hmac('sha256', (string)$input, $metaAppSecret);
        if ($sigHeader === '' || !hash_equals($expectedSig, $sigHeader)) {
            http_response_code(401);
            echo json_encode(["status" => "error", "message" => "Invalid webhook signature"]);
            exit;
        }
    } else {
        error_log("webhook.php warning: META_APP_SECRET is not set; inbound Meta webhook signature not enforced.");
    }

    // Save raw webhook log
    $logEntry = [
        "timestamp" => date("Y-m-d H:i:s"),
        "raw_payload" => $payload
    ];
    @file_put_contents($logsFile, json_encode($logEntry, JSON_PRETTY_PRINT) . PHP_EOL, FILE_APPEND);

    // Parse Standard Meta WhatsApp Cloud API Payload
    $parsedMessages = [];
    if (!empty($payload['entry'])) {
        foreach ($payload['entry'] as $entry) {
            if (!empty($entry['changes'])) {
                foreach ($entry['changes'] as $change) {
                    $value = $change['value'] ?? [];
                    $businessPhone = $value['metadata']['display_phone_number'] ?? $accountConfig['phone_number'];

                    if (!empty($value['messages'])) {
                        foreach ($value['messages'] as $msg) {
                            $from = $msg['from'] ?? '';
                            $senderName = $value['contacts'][0]['profile']['name'] ?? ('WhatsApp Customer ' . substr($from, -4));
                            $msgId = $msg['id'] ?? ('wamid_' . uniqid());
                            $msgType = $msg['type'] ?? 'text';
                            $msgText = '';
                            $mediaUrl = null;

                            if ($msgType === 'text') {
                                $msgText = $msg['text']['body'] ?? '';
                            } elseif ($msgType === 'image') {
                                $msgText = '[Photo Attached] ' . ($msg['image']['caption'] ?? '');
                                $mediaUrl = $msg['image']['id'] ?? null;
                            } elseif ($msgType === 'audio' || $msgType === 'voice') {
                                $msgText = '[Voice Note]';
                                $mediaUrl = $msg['audio']['id'] ?? ($msg['voice']['id'] ?? null);
                                $msgType = 'audio';
                            } else {
                                $msgText = "[{$msgType} message]";
                            }

                            $parsedMessages[] = [
                                "id" => $msgId,
                                "sender_phone" => '+' . ltrim($from, '+'),
                                "sender_name" => $senderName,
                                "destination_business_phone" => $businessPhone,
                                "message_text" => $msgText,
                                "type" => $msgType,
                                "media_url" => $mediaUrl,
                                "timestamp_epoch" => time(),
                                "received_at" => date("Y-m-d H:i:s"),
                                "source" => "META_WEBHOOK"
                            ];
                        }
                    }
                }
            }
        }
    }

    // Publish parsed Meta webhook messages directly to MySQL realtime outbox (no flat live_*.json queue)
    if (!empty($parsedMessages)) {
        require_once __DIR__ . '/config/db.php';
        $pdo = function_exists('getDBConnection') ? getDBConnection() : null;
        if ($pdo && function_exists('publishRealtimeEvent')) {
            foreach ($parsedMessages as $pm) {
                publishRealtimeEvent($pdo, 'new_message', $pm);
            }
        }
    }

    http_response_code(200);
    echo json_encode(["status" => "success", "processed" => count($parsedMessages)]);
    exit;
}
