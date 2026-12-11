<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$envPath = $root . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . '.env';
$env = [];
foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

if (($env['DB_CONNECTION'] ?? '') !== 'pgsql') {
    throw new RuntimeException('Provisioning requires the PostgreSQL development connection.');
}
if (($env['DB_HOST'] ?? '') !== 'localhost' && ($env['DB_HOST'] ?? '') !== '127.0.0.1') {
    throw new RuntimeException('Provisioning refused: DB_HOST is not the local development host.');
}
if (($env['DB_DATABASE'] ?? '') !== 'custom-dialer') {
    throw new RuntimeException('Provisioning refused: DB_DATABASE is not custom-dialer.');
}
if (($env['DB_PORT'] ?? '') !== '5432') {
    throw new RuntimeException('Provisioning refused: DB_PORT is not 5432.');
}

$pdo = new PDO(
    'pgsql:host=' . $env['DB_HOST'] . ';port=' . $env['DB_PORT'] . ';dbname=' . $env['DB_DATABASE'],
    $env['DB_USERNAME'],
    $env['DB_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$identity = $pdo->query('SELECT current_database(), inet_server_addr(), inet_server_port(), current_user')->fetch(PDO::FETCH_ASSOC);
if (($identity['current_database'] ?? '') !== 'custom-dialer' || (int) ($identity['inet_server_port'] ?? 0) !== 5432) {
    throw new RuntimeException('Provisioning refused because the effective database identity did not match custom-dialer:5432.');
}

$admin = $pdo->prepare("SELECT id, email, name, platform_role, active FROM users WHERE email = ? AND active = true LIMIT 1");
$admin->execute(['superadmin@dialer.test']);
$adminRow = $admin->fetch(PDO::FETCH_ASSOC);
if (!$adminRow || !in_array($adminRow['platform_role'], ['admin', 'super_admin'], true)) {
    throw new RuntimeException('The existing active Super Admin account was not found.');
}

$pdo->beginTransaction();
try {
    $existing = $pdo->prepare('SELECT id FROM organizations WHERE name = ? AND deleted_at IS NULL LIMIT 1');
    $existing->execute(['Dialvora Demo']);
    $organizationId = (int) ($existing->fetchColumn() ?: 0);

    if ($organizationId === 0) {
        $insert = $pdo->prepare('INSERT INTO organizations (name) VALUES (?) RETURNING id');
        $insert->execute(['Dialvora Demo']);
        $organizationId = (int) $insert->fetchColumn();
    }

    $membership = $pdo->prepare("INSERT INTO organization_memberships (organization_id, user_id, role, team_id) VALUES (?, ?, 'owner', NULL) ON CONFLICT (organization_id, user_id) DO UPDATE SET role = 'owner'");
    $membership->execute([$organizationId, (int) $adminRow['id']]);

    $settings = $pdo->prepare('SELECT COALESCE(MAX(version), 0) FROM organization_settings_versions WHERE organization_id = ?');
    $settings->execute([$organizationId]);
    $latest = (int) $settings->fetchColumn();

    $hasKarachiSettings = $pdo->prepare("SELECT 1 FROM organization_settings_versions WHERE organization_id = ? AND timezone = 'Asia/Karachi' AND week_start = 'Monday' ORDER BY version DESC LIMIT 1");
    $hasKarachiSettings->execute([$organizationId]);
    if (!$hasKarachiSettings->fetchColumn()) {
        $insertSettings = $pdo->prepare('INSERT INTO organization_settings_versions (organization_id, version, timezone, week_start, changed_at) VALUES (?, ?, ?, ?, NOW())');
        $insertSettings->execute([$organizationId, $latest + 1, 'Asia/Karachi', 'Monday']);
    }

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $error;
}

echo json_encode([
    'database' => $identity['current_database'],
    'organization_id' => $organizationId,
    'organization_name' => 'Dialvora Demo',
    'slug' => 'dialvora-demo',
    'status' => 'active',
    'timezone' => 'Asia/Karachi',
    'administrator' => $adminRow['email'],
    'membership_role' => 'owner',
    'platform_role_preserved' => $adminRow['platform_role'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
