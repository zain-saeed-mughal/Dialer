<?php

declare(strict_types=1);

function canonicalFields(array $fields): array
{
    foreach ($fields as $key => $value) {
        if (is_array($value)) $fields[$key] = canonicalFields($value);
    }
    ksort($fields);
    return $fields;
}

function holdUsage(string $script): void
{
    fwrite(STDOUT, "Usage: php {$script} --organization=<id>\n");
}

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help' || $argument === '-h') $options['help'] = true;
    elseif (str_starts_with($argument, '--organization=')) $options['organization'] = substr($argument, strlen('--organization='));
    else {
        fwrite(STDERR, "Unknown argument: {$argument}\n");
        holdUsage(basename($argv[0]));
        exit(2);
    }
}
if ($options['help'] ?? false) { holdUsage(basename($argv[0])); exit(0); }
if (!isset($options['organization']) || !preg_match('/^[1-9][0-9]*$/', $options['organization'])) {
    fwrite(STDERR, "Missing or invalid --organization=<id>.\n");
    holdUsage(basename($argv[0]));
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

if (($env['APP_ENV'] ?? '') !== 'local' || ($env['DB_CONNECTION'] ?? '') !== 'pgsql'
    || !in_array(strtolower((string) ($env['DB_HOST'] ?? '')), ['localhost', '127.0.0.1', '::1'], true)
    || ($env['DB_PORT'] ?? '') !== '5432' || ($env['DB_DATABASE'] ?? '') !== 'custom-dialer') {
    throw new RuntimeException('Refusing to configure outside the local custom-dialer PostgreSQL target.');
}

$pdo = new PDO('pgsql:host=' . $env['DB_HOST'] . ';port=' . $env['DB_PORT'] . ';dbname=' . $env['DB_DATABASE'], $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$identity = $pdo->query('SELECT current_database(), inet_server_port()')->fetch(PDO::FETCH_ASSOC);
if (($identity['current_database'] ?? '') !== 'custom-dialer' || (int) ($identity['inet_server_port'] ?? 0) !== 5432) {
    throw new RuntimeException('Effective database identity mismatch.');
}

$organizationId = (int) $options['organization'];
$organization = $pdo->prepare('SELECT id,name FROM organizations WHERE id=? AND deleted_at IS NULL');
$organization->execute([$organizationId]);
$organizationRow = $organization->fetch(PDO::FETCH_ASSOC);
if (!$organizationRow) throw new RuntimeException('The requested organization does not exist or is inactive.');

$wording = 'Please hold for a moment while we assist you. Thank you for your patience.';
$checksum = hash('sha256', $wording);

$pdo->beginTransaction();
try {
    $recordLookup = $pdo->prepare("SELECT id,fields,version FROM configuration_records WHERE organization_id=? AND kind='audio-library' AND deleted_at IS NULL AND fields->>'asset_ref'='please-hold-briefly' LIMIT 1");
    $recordLookup->execute([$organizationId]);
    $record = $recordLookup->fetch(PDO::FETCH_ASSOC);
    if (!$record) throw new RuntimeException('The Please Hold Briefly audio record was not found.');
    $recordId = (int) $record['id'];

    $scriptLookup = $pdo->prepare("SELECT id,version,fields FROM configuration_records WHERE organization_id=? AND kind='agent-scripts' AND name=? AND deleted_at IS NULL LIMIT 1");
    $scriptLookup->execute([$organizationId, 'Please Hold Briefly']);
    $script = $scriptLookup->fetch(PDO::FETCH_ASSOC);

    $scriptFields = [
        'category' => 'Hold Announcement',
        'language' => 'English',
        'call_event' => 'hold',
        'voice_recording_id' => $recordId,
        'voice_profile_id' => null,
        'scope' => 'Organization',
        'campaign_ids' => [],
        'status' => 'Active',
        'default_script' => 'Yes',
        'recording_status' => 'Current',
        'script_content_checksum' => $checksum,
        'wording' => $wording,
        'offered' => 'Yes',
    ];

    if ($script) {
        $scriptId = (int) $script['id'];
        $scriptVersion = (int) $script['version'];
        $existingScriptFields = json_decode($script['fields'], true, 512, JSON_THROW_ON_ERROR);
        if (canonicalFields($existingScriptFields) !== canonicalFields($scriptFields)) {
            $scriptVersion++;
            $update = $pdo->prepare('UPDATE configuration_records SET fields=?::jsonb,version=?,updated_at=NOW() WHERE id=?');
            $update->execute([json_encode($scriptFields, JSON_UNESCAPED_SLASHES), $scriptVersion, $scriptId]);
        }
    } else {
        $insert = $pdo->prepare("INSERT INTO configuration_records (organization_id,kind,name,fields,version,created_at,updated_at) VALUES (?, 'agent-scripts', ?, ?::jsonb, 1, NOW(), NOW()) RETURNING id,version");
        $insert->execute([$organizationId, 'Please Hold Briefly', json_encode($scriptFields, JSON_UNESCAPED_SLASHES)]);
        $created = $insert->fetch(PDO::FETCH_ASSOC);
        $scriptId = (int) $created['id'];
        $scriptVersion = (int) $created['version'];
    }

    $existingDefaults = $pdo->prepare("SELECT id,fields,version FROM configuration_records WHERE organization_id=? AND kind='agent-scripts' AND id<>? AND deleted_at IS NULL AND fields->>'call_event'='hold'");
    $existingDefaults->execute([$organizationId, $scriptId]);
    foreach ($existingDefaults->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $fields = json_decode($row['fields'], true, 512, JSON_THROW_ON_ERROR);
        if (($fields['scope'] ?? 'Organization') === 'Organization' && ($fields['default_script'] ?? 'No') === 'Yes') {
            $fields['default_script'] = 'No';
            $update = $pdo->prepare('UPDATE configuration_records SET fields=?::jsonb,version=version+1,updated_at=NOW() WHERE id=?');
            $update->execute([json_encode($fields, JSON_UNESCAPED_SLASHES), (int) $row['id']]);
        }
    }

    $recordFields = json_decode($record['fields'], true, 512, JSON_THROW_ON_ERROR);
    $recordFields['purpose'] = 'Hold Announcement';
    $recordFields['voice_profile'] = 'Dialvora Neutral English Voice';
    $recordFields['voice_type'] = 'Neutral English Female';
    $recordFields['gender'] = 'Neutral';
    $recordFields['language'] = 'English';
    $recordFields['accent'] = 'Neutral';
    $recordFields['provider'] = 'Local recorded voice';
    $recordFields['provider_model'] = null;
    $recordFields['script_id'] = $scriptId;
    $recordFields['script_version'] = $scriptVersion;
    $recordFields['script_content_checksum'] = $checksum;
    $recordFields['recording_status'] = 'Current';
    $recordFields['status'] = 'Active';
    $recordFields['default_voice'] = 'Yes';
    $recordFields['campaign_ids'] = [];

    $existingRecordFields = json_decode($record['fields'], true, 512, JSON_THROW_ON_ERROR);
    if (canonicalFields($existingRecordFields) !== canonicalFields($recordFields)) {
        $recordUpdate = $pdo->prepare('UPDATE configuration_records SET fields=?::jsonb,version=version+1,updated_at=NOW() WHERE id=?');
        $recordUpdate->execute([json_encode($recordFields, JSON_UNESCAPED_SLASHES), (int) $record['id']]);
    }

    $globalLookup = $pdo->prepare("SELECT id,fields,version FROM configuration_records WHERE organization_id=? AND kind='global-defaults' AND deleted_at IS NULL ORDER BY version DESC LIMIT 1");
    $globalLookup->execute([$organizationId]);
    $global = $globalLookup->fetch(PDO::FETCH_ASSOC);
    if ($global) {
        $globalFields = json_decode($global['fields'], true, 512, JSON_THROW_ON_ERROR);
        $globalFields['default_hold_script'] = $scriptId;
        $globalLookupFields = json_decode($global['fields'], true, 512, JSON_THROW_ON_ERROR);
        if (canonicalFields($globalLookupFields) !== canonicalFields($globalFields)) {
            $globalUpdate = $pdo->prepare('UPDATE configuration_records SET fields=?::jsonb,version=version+1,updated_at=NOW() WHERE id=?');
            $globalUpdate->execute([json_encode($globalFields, JSON_UNESCAPED_SLASHES), (int) $global['id']]);
        }
    } else {
        $globalFields = ['default_hold_script' => $scriptId];
        $pdo->prepare("INSERT INTO configuration_records (organization_id,kind,name,fields,version,created_at,updated_at) VALUES (?, 'global-defaults', 'Global defaults', ?::jsonb, 1, NOW(), NOW())")
            ->execute([$organizationId, json_encode($globalFields, JSON_UNESCAPED_SLASHES)]);
    }

    $pdo->commit();
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $error;
}

echo json_encode([
    'organization_id' => $organizationId,
    'script_id' => $scriptId,
    'script_name' => 'Please Hold Briefly',
    'script_version' => $scriptVersion,
    'wording' => $wording,
    'recording_id' => (int) $record['id'],
    'voice_profile' => 'Dialvora Neutral English Voice',
    'hold_music_configured' => false,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
