<?php
/**
 * Admin User Seed Script
 * Run via CLI: php database/seed_admin.php
 */
require_once __DIR__ . '/../config/db.php';

$pdo = getDBConnection();
if (!$pdo) {
    fwrite(STDERR, "Error: Could not connect to the database.\n");
    exit(1);
}

$username = getenv('ADMIN_USERNAME') ?: 'admin';
$password = getenv('ADMIN_PASSWORD') ?: 'admin123';
$hashedPassword = password_hash($password, PASSWORD_BCRYPT);

try {
    $stmt = $pdo->prepare("SELECT id FROM `users` WHERE `id` = 'admin' OR LOWER(`username`) = LOWER(?) LIMIT 1");
    $stmt->execute([$username]);

    if ($stmt->fetch()) {
        echo "Admin user '{$username}' already exists. Skipping seed.\n";
        exit(0);
    }

    $insert = $pdo->prepare(
        "INSERT INTO `users` (`id`, `username`, `password`, `name`, `role`, `avatar`, `status`)
         VALUES ('admin', ?, ?, 'Super Admin', 'admin', 'SA', 'ACTIVE')"
    );
    $insert->execute([$username, $hashedPassword]);

    echo "Admin user '{$username}' seeded successfully.\n";
} catch (Exception $e) {
    fwrite(STDERR, "Seed failed: " . $e->getMessage() . "\n");
    exit(1);
}
