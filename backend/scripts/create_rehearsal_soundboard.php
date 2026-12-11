<?php

declare(strict_types=1);

function usage(string $script): void
{
    fwrite(STDOUT, "Usage: php {$script} --organization=<id> [--soundboard-name=Name]\n");
}

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help' || $argument === '-h') $options['help'] = true;
    elseif (str_starts_with($argument, '--organization=')) $options['organization'] = substr($argument, strlen('--organization='));
    elseif (str_starts_with($argument, '--soundboard-name=')) $options['soundboard_name'] = substr($argument, strlen('--soundboard-name='));
    else {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        usage(basename($argv[0]));
        exit(2);
    }
}
if ($options['help'] ?? false) { usage(basename($argv[0])); exit(0); }
if (!isset($options['organization']) || !preg_match('/^[1-9][0-9]*$/', $options['organization'])) {
    fwrite(STDERR, "Missing or invalid --organization=<id>.\n");
    usage(basename($argv[0]));
    exit(2);
}

$root = dirname(__DIR__, 2);
$env = [];
foreach (file($root . '/backend/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}

if (($env['APP_ENV'] ?? '') !== 'local' || ($env['DB_CONNECTION'] ?? '') !== 'pgsql' || !in_array(strtolower((string) ($env['DB_HOST'] ?? '')), ['localhost', '127.0.0.1', '::1'], true) || ($env['DB_DATABASE'] ?? '') !== 'custom-dialer' || ($env['DB_PORT'] ?? '') !== '5432') {
    throw new RuntimeException('Refusing to write outside the local custom-dialer PostgreSQL target.');
}

$pdo = new PDO('pgsql:host=' . $env['DB_HOST'] . ';port=' . $env['DB_PORT'] . ';dbname=' . $env['DB_DATABASE'], $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$identity = $pdo->query('SELECT current_database(), inet_server_addr(), inet_server_port()')->fetch(PDO::FETCH_ASSOC);
if (($identity['current_database'] ?? '') !== 'custom-dialer' || (int) ($identity['inet_server_port'] ?? 0) !== 5432) {
    throw new RuntimeException('Effective database identity mismatch.');
}

$organizationId = (int) $options['organization'];
$organization = $pdo->prepare('SELECT id,name FROM organizations WHERE id=? AND deleted_at IS NULL');
$organization->execute([$organizationId]);
if (!$organization->fetchColumn()) throw new RuntimeException('The requested organization does not exist or is inactive.');
$soundboardName = trim((string) ($options['soundboard_name'] ?? 'Default Voice Announcements'));
if ($soundboardName === '') throw new InvalidArgumentException('Soundboard name cannot be empty.');

$audioIds = $pdo->prepare("SELECT id FROM configuration_records WHERE organization_id = ? AND kind = 'audio-library' AND deleted_at IS NULL ORDER BY id");
$audioIds->execute([$organizationId]);
$ids = array_map('intval', $audioIds->fetchAll(PDO::FETCH_COLUMN));
if (count($ids) !== 6) throw new RuntimeException('Expected exactly six imported audio records before creating the rehearsal board.');

$pdo->beginTransaction();
try {
    $boardLookup = $pdo->prepare("SELECT id, version FROM configuration_records WHERE organization_id = ? AND kind = 'soundboards' AND name = ? AND deleted_at IS NULL LIMIT 1");
    $boardLookup->execute([$organizationId, $soundboardName]);
    $board = $boardLookup->fetch(PDO::FETCH_ASSOC);

    $fields = json_encode(['description' => 'Local rehearsal of imported voice announcements', 'columns' => 3, 'layout' => 'Auto', 'campaign_ids' => []], JSON_UNESCAPED_SLASHES);
    if ($board) {
        $boardId = (int) $board['id'];
        $update = $pdo->prepare('UPDATE configuration_records SET fields = ?::jsonb, version = version + 1, updated_at = NOW() WHERE id = ?');
        $update->execute([$fields, $boardId]);
    } else {
        $insert = $pdo->prepare('INSERT INTO configuration_records (organization_id, kind, name, fields, version, created_at, updated_at) VALUES (?, ?, ?, ?::jsonb, 1, NOW(), NOW()) RETURNING id');
        $insert->execute([$organizationId, 'soundboards', $soundboardName, $fields]);
        $boardId = (int) $insert->fetchColumn();
    }

    $pdo->prepare('DELETE FROM soundboard_clip_slots WHERE board_id = ?')->execute([$boardId]);
    $slot = $pdo->prepare('INSERT INTO soundboard_clip_slots (board_id, clip_id, position) VALUES (?, ?, ?)');
    foreach ($ids as $position => $clipId) $slot->execute([$boardId, $clipId, $position]);

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $error;
}

echo json_encode(['organization_id' => $organizationId, 'soundboard_id' => $boardId, 'name' => $soundboardName, 'clip_ids' => $ids], JSON_PRETTY_PRINT) . PHP_EOL;
