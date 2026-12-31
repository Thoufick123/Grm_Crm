<?php
/**
 * GRM WHATSAPP CRM — MAIN APPLICATION DASHBOARD (PHP + HTML INTEGRATION)
 * Enforces server-side authentication, loads initial database state, and renders the application view.
 */
date_default_timezone_set('Asia/Kolkata');
ini_set('session.gc_maxlifetime', 2592000); // 30-day session duration
session_set_cookie_params([
    'lifetime' => 2592000,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax'
]);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
// Prevent caching of the main CRM HTML wrapper so dynamic asset versioning is always applied
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: Sat, 26 Jul 1997 05:00:00 GMT");
require_once __DIR__ . '/config/db.php';

$pdo = getDBConnection();

// Server-Side Authentication Verification (opaque hashed remember_tokens only; reject forgeable Base64 cookies)
if (empty($_SESSION['user'])) {
    $authenticatedViaToken = false;
    if (!empty($_COOKIE['GRM_REMEMBER_USER']) && $pdo) {
        $rawToken = trim((string)$_COOKIE['GRM_REMEMBER_USER']);
        if (preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
            try {
                $tokenHash = hash('sha256', $rawToken);
                $rtStmt = $pdo->prepare("
                    SELECT u.*
                    FROM `remember_tokens` rt
                    INNER JOIN `users` u ON u.id = rt.user_id
                    WHERE rt.token_hash = ?
                      AND rt.revoked_at IS NULL
                      AND rt.expires_at > NOW()
                    LIMIT 1
                ");
                $rtStmt->execute([$tokenHash]);
                $dbUser = $rtStmt->fetch(PDO::FETCH_ASSOC);
                if ($dbUser && !in_array(strtolower(trim((string)($dbUser['status'] ?? 'active'))), ['disabled', 'inactive', 'deleted', 'suspended', 'blocked'], true)) {
                    session_regenerate_id(true);
                    $_SESSION['user'] = [
                        'id' => $dbUser['id'],
                        'username' => $dbUser['username'],
                        'name' => $dbUser['name'],
                        'role' => ($dbUser['id'] === 'admin' || $dbUser['role'] === 'admin') ? 'admin' : $dbUser['id'],
                        'title' => $dbUser['role'],
                        'avatar' => !empty($dbUser['avatar']) ? $dbUser['avatar'] : strtoupper(substr((string)$dbUser['name'], 0, 2)),
                        'staff_id' => $dbUser['id'],
                        'email' => $dbUser['email'] ?? null,
                        'phone' => $dbUser['phone'] ?? null,
                        'status' => $dbUser['status'] ?? 'active'
                    ];
                    $authenticatedViaToken = true;
                }
            } catch (Exception $e) {
                error_log("Remember-me validation error in index.php: " . $e->getMessage());
            }
        }
        if (!$authenticatedViaToken) {
            setcookie('GRM_REMEMBER_USER', '', [
                'expires' => time() - 3600,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
        }
    }
    if (!$authenticatedViaToken) {
        header("Location: login.php");
        exit;
    }
}

$currentUser = is_array($_SESSION['user']) ? $_SESSION['user'] : [];
$isAdmin = (($currentUser['role'] ?? '') === 'admin' || ($currentUser['id'] ?? '') === 'admin');

// Load configured WhatsApp account for initial render
$waPhone = '+91 86680 07593';
$brandName = 'GRM Garments Business Hub';

$configFile = __DIR__ . '/whatsapp_account_config.json';
if (file_exists($configFile)) {
    $cfg = json_decode(file_get_contents($configFile), true);
    if (!empty($cfg['phone_number'])) {
        $waPhone = $cfg['phone_number'];
        $brandName = $cfg['brand_name'] ?? $brandName;
    }
}

if ($pdo) {
    try {
        $stmt = $pdo->query("SELECT * FROM `whatsapp_accounts` WHERE `account_slot` = 'account_1' LIMIT 1");
        $wa = $stmt->fetch();
        if ($wa && !empty($wa['phone_number'])) {
            $waPhone = $wa['phone_number'];
            $brandName = $wa['brand_name'] ?: $brandName;
        }
    } catch (Exception $e) {}
}

// Load the complete HTML application from index.html (single source of truth for full UI, sidebar, headers & modals)
$html = file_get_contents(__DIR__ . '/index.html');

// Cache-bust versioned frontend assets using filemtime so browsers cache unchanged files (304 / instant load)
// yet immediately fetch updates whenever any file changes.
// Serve minified crm_app.min.js automatically when available (falls back cleanly to crm_app.js)
$useMinJs = file_exists(__DIR__ . '/crm_app.min.js') && filesize(__DIR__ . '/crm_app.min.js') > 100000;
if ($useMinJs) {
    $minVer = filemtime(__DIR__ . '/crm_app.min.js');
    $updatedMin = preg_replace('#crm_app\.js(\?v=[^"\']*)?#', 'crm_app.min.js?v=' . $minVer, $html);
    if ($updatedMin !== null) {
        $html = $updatedMin;
    }
}

$assetPaths = [
    'crm_app.js',
    'css/style.min.css',
    'fonts/material-symbols.css',
    'assets/js/voice-recorder.js',
    'assets/js/crm-voice.js',
];
foreach ($assetPaths as $relPath) {
    if ($useMinJs && $relPath === 'crm_app.js') continue;
    $fullPath = __DIR__ . '/' . $relPath;
    $ver = file_exists($fullPath) ? filemtime($fullPath) : time();
    $updatedHtml = preg_replace('#' . preg_quote($relPath, '#') . '(\?v=[^"\']*)?#', $relPath . '?v=' . $ver, $html);
    if ($updatedHtml !== null) {
        $html = $updatedHtml;
    }
}

// Inject the server-side authentication session script and URLs directly from .env (single source of truth) into <head>
$bridgeUrl = defined('BRIDGE_URL') ? rtrim(BRIDGE_URL, '/') : '';
$appUrl = defined('APP_URL') ? rtrim(APP_URL, '/') : 'http://localhost:8000';
$phpApiBase = defined('PHP_API_BASE') ? rtrim(PHP_API_BASE, '/') : $appUrl;

// Issue short-lived HMAC-signed per-user token for Node.js Bridge HTTP & Socket.IO auth (never exposes raw secret)
$bridgeClientToken = '';
$bridgeSecret = (string)(getenv('BRIDGE_RECEIPT_SECRET') ?: (getenv('BRIDGE_INTERNAL_SECRET') ?: ($_ENV['BRIDGE_RECEIPT_SECRET'] ?? ($_ENV['BRIDGE_INTERNAL_SECRET'] ?? ''))));
if ($bridgeSecret === '' && is_readable(__DIR__ . '/.env')) {
    $envLines = @file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (is_array($envLines)) {
        foreach ($envLines as $envLine) {
            $envLine = trim($envLine);
            if ($envLine === '' || $envLine[0] === '#') continue;
            if (preg_match('/^(BRIDGE_RECEIPT_SECRET|BRIDGE_INTERNAL_SECRET)\s*=\s*(.*)$/', $envLine, $m)) {
                $val = trim($m[2], " \t\n\r\0\x0B\"'");
                if ($val !== '') {
                    $bridgeSecret = $val;
                    break;
                }
            }
        }
    }
}
if ($bridgeSecret !== '' && !empty($currentUser['id'])) {
    $tokenTs = time();
    $tokenUid = (string)$currentUser['id'];
    $tokenSig = hash_hmac('sha256', $tokenUid . '|' . $tokenTs, $bridgeSecret);
    $bridgeClientToken = base64_encode($tokenUid . '|' . $tokenTs . '|' . $tokenSig);
}

$sessionScript = '<script>
  (function() {
    var bUrl = ' . json_encode($bridgeUrl) . ';
    window.BRIDGE_URL = bUrl;
    window.APP_URL = ' . json_encode($appUrl) . ';
    window.PHP_API_BASE = ' . json_encode($phpApiBase) . ';
    window.BRIDGE_AUTH_TOKEN = ' . json_encode($bridgeClientToken) . ';
    try {
      localStorage.setItem("GRM_BRIDGE_URL", bUrl);
    } catch(e) {}
  })();
  window.PHP_USER_SESSION = ' . json_encode($currentUser) . ';
  try {
    localStorage.setItem("GRM_CRM_SESSION", JSON.stringify(window.PHP_USER_SESSION));
  } catch(e) {}
</script>';

// Replace </head> with session script + </head>
$html = str_replace('</head>', $sessionScript . "\n</head>", $html);

echo $html;
