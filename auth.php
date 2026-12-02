<?php
/**
 * GRM WHATSAPP CRM — AUTHENTICATION BACKEND API
 * Handles Login, Session Validation, Role-Based Access Checks, and Logout with MySQL Integration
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
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0, post-check=0, pre-check=0");
header("Pragma: no-cache");
header("Expires: Sat, 26 Jul 1997 05:00:00 GMT");

// Secure Dynamic CORS configuration
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!empty($origin)) {
    $allowedOrigin = false;
    $originHost = parse_url($origin, PHP_URL_HOST);
    $serverHost = $_SERVER['HTTP_HOST'] ?? '';
    if ($originHost === $serverHost || strpos($serverHost, (string)$originHost) !== false || $originHost === 'localhost' || $originHost === '127.0.0.1' || strpos((string)$originHost, 'hostingersite.com') !== false) {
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
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-Requested-With, X-User-Id, X-CRM-Auth-User");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/config/db.php';

$action = $_GET['action'] ?? 'check_session';

/**
 * Build normalized user session payload from a database user row.
 */
function buildSessionUserPayload(array $dbUser): array {
    return [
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
}

/**
 * Check whether a database user account is active and permitted to sign in.
 */
function isUserAccountActive(array $dbUser): bool {
    $status = strtolower(trim((string)($dbUser['status'] ?? 'active')));
    return !in_array($status, ['disabled', 'inactive', 'deleted', 'suspended', 'blocked'], true);
}

/**
 * Ensure the remember_tokens table exists.
 */
function ensureRememberTokensTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `remember_tokens` (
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Set or clear the opaque remember-me cookie with secure attributes.
 */
function setRememberMeCookie(string $value, int $expires): void {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    setcookie('GRM_REMEMBER_USER', $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
}

/**
 * Issue a new opaque remember-me token, store its SHA-256 hash in DB, and set cookie.
 */
function issueRememberMeToken(PDO $pdo, string $userId): void {
    ensureRememberTokensTable($pdo);
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);
    $expiresAtTs = time() + (86400 * 30);
    $expiresAt = date('Y-m-d H:i:s', $expiresAtTs);

    $stmt = $pdo->prepare("INSERT INTO `remember_tokens` (`user_id`, `token_hash`, `expires_at`) VALUES (?, ?, ?)");
    $stmt->execute([$userId, $tokenHash, $expiresAt]);

    setRememberMeCookie($rawToken, $expiresAtTs);
}

// =========================================================================
// 1. LOGIN ENDPOINT (POST)
// =========================================================================
if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    // Support Form POST as well
    $username = trim($data['username'] ?? ($_POST['username'] ?? ''));
    $password = trim($data['password'] ?? ($_POST['password'] ?? ''));
    $remember = !empty($data['remember']) || !empty($_POST['remember']);

    if (empty($username) || empty($password)) {
        http_response_code(400);
        echo json_encode([
            "status" => "error",
            "message" => "Please enter both username and password."
        ]);
        exit;
    }

    $matchedUser = null;

    // A. Check MySQL database (fail closed if unavailable)
    $pdo = getDBConnection();
    if (!$pdo) {
        http_response_code(503);
        echo json_encode([
            "status" => "error",
            "message" => "Authentication service unavailable."
        ]);
        exit;
    }

    try {
        $stmt = $pdo->prepare("SELECT * FROM `users` WHERE LOWER(`username`) = LOWER(?) OR LOWER(`id`) = LOWER(?) OR LOWER(`email`) = LOWER(?) LIMIT 1");
        $stmt->execute([$username, $username, $username]);
        $dbUser = $stmt->fetch();

        if ($dbUser && isUserAccountActive($dbUser)) {
            $isPassValid = password_verify($password, $dbUser['password']);
            if (!$isPassValid && $dbUser['password'] === $password) {
                $isPassValid = true;
                // Auto-upgrade legacy plaintext password to secure Bcrypt hash
                try {
                    $newHash = password_hash($password, PASSWORD_BCRYPT);
                    $upStmt = $pdo->prepare("UPDATE `users` SET `password` = ? WHERE `id` = ?");
                    $upStmt->execute([$newHash, $dbUser['id']]);
                } catch (Exception $e) {}
            }

            if ($isPassValid) {
                $matchedUser = buildSessionUserPayload($dbUser);
            }
        }
    } catch (Exception $e) {
        error_log("DB Auth query error: " . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            "status" => "error",
            "message" => "Authentication failed."
        ]);
        exit;
    }

    if ($matchedUser) {
        // Prevent session fixation
        session_regenerate_id(true);
        $_SESSION['user'] = $matchedUser;
        $_SESSION['logged_in_at'] = time();

        if ($remember) {
            try {
                issueRememberMeToken($pdo, (string)$matchedUser['id']);
            } catch (Exception $e) {
                error_log("Remember-me token issue error: " . $e->getMessage());
            }
        }

        echo json_encode([
            "status" => "success",
            "message" => "Login authenticated successfully.",
            "user" => $matchedUser,
            "redirect_url" => "index.html"
        ]);
        exit;
    } else {
        http_response_code(401);
        echo json_encode([
            "status" => "error",
            "message" => "Invalid username or password."
        ]);
        exit;
    }
}

// =========================================================================
// 2. CHECK SESSION ENDPOINT (GET)
// =========================================================================
if ($action === 'check_session') {
    $pdo = getDBConnection();

    if (!empty($_SESSION['user']['id'])) {
        if ($pdo) {
            try {
                $stmt = $pdo->prepare("SELECT * FROM `users` WHERE `id` = ? LIMIT 1");
                $stmt->execute([$_SESSION['user']['id']]);
                $dbUser = $stmt->fetch();
                if ($dbUser && isUserAccountActive($dbUser)) {
                    $freshUser = buildSessionUserPayload($dbUser);
                    $_SESSION['user'] = $freshUser;
                    echo json_encode([
                        "status" => "success",
                        "authenticated" => true,
                        "user" => $freshUser
                    ]);
                    exit;
                }
            } catch (Exception $e) {
                error_log("Session user validation error: " . $e->getMessage());
            }
        }
        // User deleted, disabled, or DB unavailable: fail closed
        $_SESSION = [];
        echo json_encode([
            "status" => "error",
            "authenticated" => false,
            "message" => "Session is no longer valid."
        ]);
        exit;
    }

    // Check opaque remember-me cookie (reject legacy Base64 cookies)
    if (!empty($_COOKIE['GRM_REMEMBER_USER']) && $pdo) {
        $rawToken = trim((string)$_COOKIE['GRM_REMEMBER_USER']);
        if (preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
            try {
                ensureRememberTokensTable($pdo);
                $tokenHash = hash('sha256', $rawToken);
                $stmt = $pdo->prepare("
                    SELECT rt.id AS token_id, u.*
                    FROM `remember_tokens` rt
                    INNER JOIN `users` u ON u.id = rt.user_id
                    WHERE rt.token_hash = ?
                      AND rt.revoked_at IS NULL
                      AND rt.expires_at > NOW()
                    LIMIT 1
                ");
                $stmt->execute([$tokenHash]);
                $row = $stmt->fetch();

                if ($row && isUserAccountActive($row)) {
                    // Rotate token: revoke used token and issue a fresh one
                    $revStmt = $pdo->prepare("UPDATE `remember_tokens` SET `revoked_at` = NOW(), `last_used_at` = NOW() WHERE `id` = ?");
                    $revStmt->execute([$row['token_id']]);

                    $freshUser = buildSessionUserPayload($row);
                    session_regenerate_id(true);
                    $_SESSION['user'] = $freshUser;
                    $_SESSION['logged_in_at'] = time();

                    issueRememberMeToken($pdo, (string)$freshUser['id']);

                    echo json_encode([
                        "status" => "success",
                        "authenticated" => true,
                        "user" => $freshUser
                    ]);
                    exit;
                }
            } catch (Exception $e) {
                error_log("Remember-me validation error: " . $e->getMessage());
            }
        }
        // Invalid, expired, revoked, or legacy cookie: clear it
        setRememberMeCookie('', time() - 3600);
    }

    echo json_encode([
        "status" => "error",
        "authenticated" => false,
        "message" => "No active session found."
    ]);
    exit;
}

// =========================================================================
// 3. LOGOUT ENDPOINT (POST/GET)
// =========================================================================
if ($action === 'logout') {
    if (!empty($_COOKIE['GRM_REMEMBER_USER'])) {
        $rawToken = trim((string)$_COOKIE['GRM_REMEMBER_USER']);
        if (preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
            $pdo = getDBConnection();
            if ($pdo) {
                try {
                    ensureRememberTokensTable($pdo);
                    $tokenHash = hash('sha256', $rawToken);
                    $stmt = $pdo->prepare("UPDATE `remember_tokens` SET `revoked_at` = NOW() WHERE `token_hash` = ? AND `revoked_at` IS NULL");
                    $stmt->execute([$tokenHash]);
                } catch (Exception $e) {
                    error_log("Remember-me revoke error: " . $e->getMessage());
                }
            }
        }
    }

    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    setRememberMeCookie('', time() - 3600);
    session_destroy();

    echo json_encode([
        "status" => "success",
        "message" => "Logged out successfully.",
        "redirect_url" => "login.html"
    ]);
    exit;
}

// Default response
echo json_encode(["status" => "error", "message" => "Invalid auth action requested"]);
exit;
