<?php

declare(strict_types=1);

use App\Modules\Workspace\MediaConfiguration;

require dirname(__DIR__) . '/vendor/autoload.php';
$app = require dirname(__DIR__) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function verifyUsage(string $script): void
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
        verifyUsage(basename($argv[0]));
        exit(2);
    }
}
if ($options['help'] ?? false) { verifyUsage(basename($argv[0])); exit(0); }
if (!isset($options['organization']) || !preg_match('/^[1-9][0-9]*$/', $options['organization'])) {
    fwrite(STDERR, "Missing or invalid --organization=<id>.\n");
    verifyUsage(basename($argv[0]));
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

if (($env['APP_ENV'] ?? '') !== 'local' || ($env['DB_CONNECTION'] ?? '') !== 'pgsql' || !in_array(strtolower((string) ($env['DB_HOST'] ?? '')), ['localhost', '127.0.0.1', '::1'], true) || ($env['DB_PORT'] ?? '') !== '5432' || ($env['DB_DATABASE'] ?? '') !== 'custom-dialer') {
    throw new RuntimeException('Refusing verification outside the local custom-dialer PostgreSQL target.');
}

$pdo = new PDO('pgsql:host=' . $env['DB_HOST'] . ';port=' . $env['DB_PORT'] . ';dbname=' . $env['DB_DATABASE'], $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$identity = $pdo->query('SELECT current_database(), inet_server_port()')->fetch(PDO::FETCH_ASSOC);
if ($identity['current_database'] !== 'custom-dialer' || (int) $identity['inet_server_port'] !== 5432) throw new RuntimeException('Database identity mismatch.');

$organizationId = (int) $options['organization'];
$soundboardName = trim((string) ($options['soundboard_name'] ?? 'Default Voice Announcements'));
if ($soundboardName === '') throw new InvalidArgumentException('Soundboard name cannot be empty.');
$organization = $pdo->prepare('SELECT id,name FROM organizations WHERE id=? AND deleted_at IS NULL');
$organization->execute([$organizationId]);
$organization = $organization->fetch(PDO::FETCH_ASSOC);
if (!$organization) throw new RuntimeException('Dialvora Demo is missing.');

$rows = $pdo->prepare("SELECT id,name,fields FROM configuration_records WHERE organization_id=? AND kind='audio-library' AND deleted_at IS NULL ORDER BY id");
$rows->execute([$organizationId]);
$audio = $rows->fetchAll(PDO::FETCH_ASSOC);
if (count($audio) !== 6) throw new RuntimeException('Expected exactly six audio records.');

$clipQuery = $pdo->prepare('SELECT pcm_wave FROM local_audio_clips WHERE record_id=?');
foreach ($audio as $row) {
    $fields = json_decode($row['fields'], true, 512, JSON_THROW_ON_ERROR);
    $mp3Path = $root . '/' . $fields['source_path'];
    $wavPath = $root . '/' . $fields['asterisk_wav_path'];
    if (!is_file($mp3Path) || !is_file($wavPath)) throw new RuntimeException('Missing source or converted file for ' . $row['name']);
    if (filesize($mp3Path) !== (int) $fields['source_bytes']) throw new RuntimeException('MP3 size mismatch for ' . $row['name']);
    if (filesize($wavPath) !== (int) $fields['asterisk_bytes']) throw new RuntimeException('WAV size mismatch for ' . $row['name']);

    $clipQuery->execute([(int) $row['id']]);
    $pcm = base64_decode((string) $clipQuery->fetchColumn(), true);
    if ($pcm === false || strlen($pcm) < 44 || substr($pcm, 0, 4) !== 'RIFF' || substr($pcm, 8, 4) !== 'WAVE') throw new RuntimeException('Invalid PCM blob for ' . $row['name']);

    $formatOffset = strpos($pcm, 'fmt ');
    $dataOffset = strpos($pcm, 'data');
    if ($formatOffset === false || $dataOffset === false) throw new RuntimeException('Incomplete WAV blob for ' . $row['name']);
    $format = unpack('vencoding/vchannels/Vrate/Vbytes/valign/vbits', substr($pcm, $formatOffset + 8, 16));
    if ($format['encoding'] !== 1 || $format['channels'] !== 1 || $format['rate'] !== 8000 || $format['bits'] !== 16) throw new RuntimeException('Non-Asterisk PCM format for ' . $row['name']);

    echo 'PASS|' . $row['name'] . '|duration=' . $fields['duration_seconds'] . '|mp3=' . $fields['source_bytes'] . '|wav=' . $fields['asterisk_bytes'] . PHP_EOL;
}

$board = $pdo->prepare("SELECT id FROM configuration_records WHERE organization_id=? AND kind='soundboards' AND name=? AND deleted_at IS NULL");
$board->execute([$organizationId, $soundboardName]);
$boardId = (int) $board->fetchColumn();
if (!$boardId) throw new RuntimeException('Rehearsal soundboard missing.');
$slots = $pdo->prepare('SELECT clip_id,position FROM soundboard_clip_slots WHERE board_id=? ORDER BY position');
$slots->execute([$boardId]);
$slots = $slots->fetchAll(PDO::FETCH_ASSOC);
$slotIds = array_map('intval', array_column($slots, 'clip_id'));
$expectedIds = array_map('intval', array_column($audio, 'id'));
if (count($slots) !== 6 || $slotIds !== $expectedIds) {
    throw new RuntimeException('Soundboard slots are incomplete or out of order.');
}

echo 'PASS|soundboard=' . $soundboardName . '|id=' . $boardId . '|clips=' . count($slots) . PHP_EOL;
$holdResolution = MediaConfiguration::resolve($organizationId, 'hold', null);
echo 'PASS|media-resolution|event=hold|playback=' . $holdResolution['playback'] . PHP_EOL;
