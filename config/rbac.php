<?php
/**
 * GRM WHATSAPP CRM — CENTRALIZED RBAC & STAFF DATA ISOLATION LAYER
 *
 * Deny-by-default backend authorization helpers.
 * Never trusts client-provided user IDs or headers (e.g., X-User-Id).
 * Always derives identity from the verified PHP session.
 */

if (!function_exists('rbac_json_error')) {
    function rbac_json_error(int $statusCode, string $code, string $message): void {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status' => 'error',
            'code' => $code,
            'message' => $message
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('getCurrentUser')) {
    /**
     * Returns the authenticated user array from the PHP session, or null.
     * Never defaults to admin. Never reads client headers.
     */
    function getCurrentUser(): ?array {
        if (empty($_SESSION['user']) || !is_array($_SESSION['user'])) {
            return null;
        }
        $user = $_SESSION['user'];
        if (empty($user['id'])) {
            return null;
        }
        return $user;
    }
}

if (!function_exists('requireAuthenticatedUser')) {
    /**
     * Requires a verified PHP session user. Terminates with HTTP 401 if missing.
     */
    function requireAuthenticatedUser(): array {
        $user = getCurrentUser();
        if ($user === null) {
            rbac_json_error(401, 'UNAUTHORIZED', 'Authentication required. Please log in to access CRM data.');
        }
        return $user;
    }
}

if (!function_exists('isSuperAdmin')) {
    /**
     * Checks if the user is a Super Admin based on session identity.
     */
    function isSuperAdmin(?array $user = null): bool {
        $u = $user ?? getCurrentUser();
        if ($u === null) {
            return false;
        }
        $id = strtolower(trim((string)($u['id'] ?? '')));
        $role = strtolower(trim((string)($u['role'] ?? '')));
        $title = strtolower(trim((string)($u['title'] ?? '')));

        if ($id === 'admin' || $role === 'admin' || $role === 'super admin' || $title === 'super admin' || $title === 'super_admin') {
            return true;
        }
        if (strpos($title, 'admin manager') !== false || strpos($role, 'admin manager') !== false) {
            return true;
        }
        return false;
    }
}

if (!function_exists('isSubAdmin')) {
    /**
     * Checks if the user holds the role-based Sub Admin tier:
     * sees ALL CRM data like Super Admin, while still obeying the Role Permissions matrix.
     */
    function isSubAdmin(?array $user = null): bool {
        $u = $user ?? getCurrentUser();
        if ($u === null) {
            return false;
        }
        if (isSuperAdmin($u)) {
            return false;
        }
        $role = strtolower(trim((string)($u['role'] ?? '')));
        $title = strtolower(trim((string)($u['title'] ?? '')));
        $subAdminLabels = ['sub admin', 'sub_admin', 'subadmin'];
        return in_array($role, $subAdminLabels, true) || in_array($title, $subAdminLabels, true);
    }
}

if (!function_exists('isAdmin')) {
    /**
     * Checks if the user holds Admin, Sub Admin, or Super Admin data-scope privileges.
     */
    function isAdmin(?array $user = null): bool {
        $u = $user ?? getCurrentUser();
        if ($u === null) {
            return false;
        }
        if (isSuperAdmin($u) || isSubAdmin($u)) {
            return true;
        }
        $role = strtolower(trim((string)($u['role'] ?? '')));
        $title = strtolower(trim((string)($u['title'] ?? '')));
        return ($role === 'admin' || $title === 'admin');
    }
}

if (!function_exists('isStaff')) {
    /**
     * Checks if the user is an ordinary staff member (non-admin).
     */
    function isStaff(?array $user = null): bool {
        $u = $user ?? getCurrentUser();
        if ($u === null) {
            return false;
        }
        return !isAdmin($u);
    }
}

if (!function_exists('requireRole')) {
    /**
     * Requires the authenticated user to match one of the allowed role tiers:
     * 'super_admin', 'admin', or 'staff'. Terminates with HTTP 403 otherwise.
     */
    function requireRole(array $roles): array {
        $user = requireAuthenticatedUser();
        $normalized = array_map(static function ($r) {
            return strtolower(trim((string)$r));
        }, $roles);

        $allowed = false;
        if (in_array('super_admin', $normalized, true) && isSuperAdmin($user)) {
            $allowed = true;
        } elseif (in_array('admin', $normalized, true) && isAdmin($user)) {
            $allowed = true;
        } elseif (in_array('staff', $normalized, true) && isStaff($user)) {
            $allowed = true;
        }

        if (!$allowed) {
            rbac_json_error(403, 'FORBIDDEN', 'You do not have permission to perform this action.');
        }
        return $user;
    }
}

if (!function_exists('getStaffScope')) {
    /**
     * Returns the SQL ownership scope for the current authenticated user.
     * For admins/super admins: ['isAdmin' => true, 'staffId' => 'admin', ...]
     * For staff: ['isAdmin' => false, 'staffId' => '<exact user.id>', ...]
     */
    function getStaffScope(?array $user = null): array {
        $u = $user ?? requireAuthenticatedUser();
        $staffId = trim((string)($u['id'] ?? ''));
        $admin = isAdmin($u);

        return [
            'isAdmin' => $admin,
            'isSuperAdmin' => isSuperAdmin($u),
            'staffId' => $staffId,
            'username' => trim((string)($u['username'] ?? '')),
            'role' => trim((string)($u['role'] ?? ''))
        ];
    }
}

if (!function_exists('canAssignRecord')) {
    /**
     * Only Admin / Super Admin can assign or reassign records.
     */
    function canAssignRecord(?array $user = null): bool {
        return isAdmin($user);
    }
}

if (!function_exists('canViewRecord')) {
    /**
     * Verifies if the authenticated user may view a DB record using exact ID ownership.
     * Unassigned or NULL records are NOT visible to ordinary staff.
     */
    function canViewRecord(array $record, ?array $user = null, array $ownerKeys = ['assigned_to', 'staff_id']): bool {
        $u = $user ?? getCurrentUser();
        if ($u === null) {
            return false;
        }
        if (isAdmin($u)) {
            return true;
        }
        $uid = strtolower(trim((string)$u['id']));
        if ($uid === '') {
            return false;
        }
        foreach ($ownerKeys as $key) {
            if (!array_key_exists($key, $record) || $record[$key] === null) {
                continue;
            }
            $owner = strtolower(trim((string)$record[$key]));
            if ($owner !== '' && $owner !== 'unassigned' && $owner === $uid) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('canEditRecord')) {
    function canEditRecord(array $record, ?array $user = null, array $ownerKeys = ['assigned_to', 'staff_id']): bool {
        return canViewRecord($record, $user, $ownerKeys);
    }
}

if (!function_exists('canDeleteRecord')) {
    /**
     * Deletion is restricted to Admins/Super Admins by default.
     */
    function canDeleteRecord(array $record, ?array $user = null): bool {
        $u = $user ?? getCurrentUser();
        if ($u === null) {
            return false;
        }
        return isAdmin($u);
    }
}
