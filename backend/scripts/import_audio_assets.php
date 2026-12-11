<?php

declare(strict_types=1);

function printUsage(string $script): void
{
    fwrite(STDOUT, "Usage: php {$script} --organization=<id> [--ffmpeg=/path/to/ffmpeg]\n");
}

function parseArguments(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } elseif (str_starts_with($argument, '--organization=')) {
            $options['organization'] = substr($argument, strlen('--organization='));
        } elseif (str_starts_with($argument, '--ffmpeg=')) {
            $options['ffmpeg'] = substr($argument, strlen('--ffmpeg='));
        } else {
            throw new InvalidArgumentException("Unknown argument: {$argument}");
        }
    }
    return $options;
}

try {
    $options = parseArguments($argv);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    printUsage(basename($argv[0]));
    exit(2);
}
if ($options['help'] ?? false) {
    printUsage(basename($argv[0]));
    exit(0);
}
if (!isset($options['organization']) || !preg_match('/^[1-9][0-9]*$/', $options['organization'])) {
    fwrite(STDERR, "Missing or invalid --organization=<id>.\n");
    printUsage(basename($argv[0]));
    exit(2);
}

$root = dirname(__DIR__, 2);
$sourceDirectory = $root . DIRECTORY_SEPARATOR . 'audio-assets';
$outputDirectory = $sourceDirectory . DIRECTORY_SEPARATOR . 'asterisk-wav';
$env = [];
foreach (file($root . '/backend/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
    [$key, $value] = explode('=', $line, 2);
    $env[trim($key)] = trim($value, " \t\n\r\0\x0B\"'");
}
if (($env['APP_ENV'] ?? '') !== 'local' || ($env['DB_CONNECTION'] ?? '') !== 'pgsql' || !in_array(strtolower((string) ($env['DB_HOST'] ?? '')), ['localhost', '127.0.0.1', '::1'], true) || ($env['DB_PORT'] ?? '') !== '5432' || ($env['DB_DATABASE'] ?? '') !== 'custom-dialer') {
    throw new RuntimeException('Refusing to write outside the local custom-dialer PostgreSQL target.');
}

$discoverFfmpeg = static function (array $options): string {
    $configured = $options['ffmpeg'] ?? getenv('FFMPEG_PATH');
    if (is_string($configured) && $configured !== '') {
        if (is_file($configured)) return $configured;
        throw new RuntimeException("FFmpeg was not found at {$configured}.");
    }
    foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory) {
        if ($directory === '') continue;
        foreach (DIRECTORY_SEPARATOR === '\\' ? ['ffmpeg.exe', 'ffmpeg'] : ['ffmpeg'] as $name) {
            $candidate = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
            if (is_file($candidate)) return $candidate;
        }
    }
    throw new RuntimeException('FFmpeg was not found. Set FFMPEG_PATH or pass --ffmpeg=/path/to/ffmpeg.');
};
$ffmpeg = $discoverFfmpeg($options);

$pdo = new PDO('pgsql:host=' . $env['DB_HOST'] . ';port=' . $env['DB_PORT'] . ';dbname=' . $env['DB_DATABASE'], $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$identity = $pdo->query('SELECT current_database(), inet_server_addr(), inet_server_port()')->fetch(PDO::FETCH_ASSOC);
if (($identity['current_database'] ?? '') !== 'custom-dialer' || (int) ($identity['inet_server_port'] ?? 0) !== 5432) {
    throw new RuntimeException('Effective database identity does not match custom-dialer on port 5432.');
}

$organizationId = (int) $options['organization'];
$organization = $pdo->prepare('SELECT id,name FROM organizations WHERE id=? AND deleted_at IS NULL');
$organization->execute([$organizationId]);
$organizationRow = $organization->fetch(PDO::FETCH_ASSOC);
if (!$organizationRow) throw new RuntimeException('The requested organization does not exist or is inactive.');

$assets = [
    'Welcome We re happy .mp3' => [
        'name' => 'Welcome Greeting',
        'purpose' => 'Greeting',
        'notes' => 'Warm welcome prompt for the start of a call or customer journey.',
        'asset_ref' => 'welcome-greeting',
    ],
    'Thank you for callin.mp3' => [
        'name' => 'Call Closing Thank You',
        'purpose' => 'Prompt',
        'notes' => 'Closing prompt thanking the caller for their call.',
        'asset_ref' => 'call-closing-thank-you',
    ],
    'Please wait while we.mp3' => [
        'name' => 'Please Wait While We Connect',
        'purpose' => 'IVR Prompt',
        'notes' => 'IVR hold prompt while the caller is being connected.',
        'asset_ref' => 'please-wait-connect',
    ],
    'Please wait while we (1).mp3' => [
        'name' => 'Please Wait While We Assist',
        'purpose' => 'IVR Prompt',
        'notes' => 'IVR hold prompt while the caller receives assistance.',
        'asset_ref' => 'please-wait-assist',
    ],
    'Please stay on the l.mp3' => [
        'name' => 'Stay on the Line Reminder',
        'purpose' => 'IVR Prompt',
        'notes' => 'Prompt asking the caller to remain on the line while assistance is prepared.',
        'asset_ref' => 'stay-on-the-line',
    ],
    'Please hold for a mo.mp3' => [
        'name' => 'Please Hold Briefly',
        'purpose' => 'IVR Prompt',
        'notes' => 'Short hold prompt for brief queues or agent transfer delays.',
        'asset_ref' => 'please-hold-briefly',
    ],
];

function calculateDurationFromPcmWav(string $wavBytes): float
{
    if (strlen($wavBytes) < 44 || substr($wavBytes, 0, 4) !== 'RIFF' || substr($wavBytes, 8, 4) !== 'WAVE') {
        throw new RuntimeException('Invalid PCM WAV container.');
    }
    $format = null;
    $dataSize = null;
    for ($offset = 12; $offset + 8 <= strlen($wavBytes);) {
        $chunkId = substr($wavBytes, $offset, 4);
        $chunkSize = unpack('Vsize', substr($wavBytes, $offset + 4, 4))['size'];
        if ($offset + 8 + $chunkSize > strlen($wavBytes)) break;
        if ($chunkId === 'fmt ') {
            $format = unpack('vencoding/vchannels/Vrate/Vbytes/valign/vbits', substr($wavBytes, $offset + 8, min(16, $chunkSize)));
        } elseif ($chunkId === 'data') {
            $dataSize = $chunkSize;
        }
        $offset += 8 + $chunkSize + ($chunkSize % 2);
    }
    if (!$format || ($format['encoding'] ?? null) !== 1 || ($format['channels'] ?? null) !== 1 || ($format['bits'] ?? null) !== 16 || ($format['rate'] ?? 0) < 8000) {
        throw new RuntimeException('WAV is not mono 16-bit PCM.');
    }
    $blockAlign = (int) $format['align'];
    $sampleRate = (int) $format['rate'];
    if ($blockAlign < 1 || $sampleRate < 1 || $dataSize === null) throw new RuntimeException('WAV timing metadata is incomplete.');
    return round($dataSize / ($sampleRate * $blockAlign), 2);
}

if (!is_dir($outputDirectory) && !mkdir($outputDirectory, 0775, true) && !is_dir($outputDirectory)) {
    throw new RuntimeException('Could not create Asterisk WAV directory.');
}

$insert = $pdo->prepare('INSERT INTO configuration_records (organization_id, kind, name, fields, version, created_at, updated_at) VALUES (?, ?, ?, ?::jsonb, 1, NOW(), NOW()) RETURNING id');
$clipInsert = $pdo->prepare('INSERT INTO local_audio_clips (record_id, pcm_wave) VALUES (?, ?)');

foreach ([$organizationRow] as $organization) {
    $organizationId = (int) $organization['id'];
    foreach ($assets as $sourceName => $metadata) {
        $sourcePath = $sourceDirectory . DIRECTORY_SEPARATOR . $sourceName;
        if (!is_file($sourcePath)) {
            fwrite(STDERR, "Missing source: {$sourceName}\n");
            continue;
        }

        $existing = $pdo->prepare("SELECT id FROM configuration_records WHERE organization_id = ? AND kind = 'audio-library' AND deleted_at IS NULL AND fields->>'asset_ref' = ? LIMIT 1");
        $existing->execute([$organizationId, $metadata['asset_ref']]);
        $record = $existing->fetch(PDO::FETCH_ASSOC);

        $wavName = pathinfo($sourceName, PATHINFO_FILENAME) . '.wav';
        $wavPath = $outputDirectory . DIRECTORY_SEPARATOR . $wavName;
        if (!is_file($wavPath)) {
            $command = escapeshellarg($ffmpeg)
                . ' -y -hide_banner -loglevel error -i ' . escapeshellarg($sourcePath)
                . ' -ar 8000 -ac 1 -c:a pcm_s16le ' . escapeshellarg($wavPath) . ' 2>&1';
            exec($command, $conversionOutput, $conversionCode);
            if ($conversionCode !== 0 || !is_file($wavPath)) {
                throw new RuntimeException("Could not convert {$sourceName}: " . implode("\n", $conversionOutput));
            }
        }

        $wavBytes = file_get_contents($wavPath);
        if ($wavBytes === false || strlen($wavBytes) > 262144) {
            throw new RuntimeException("Asterisk WAV exceeds the local clip limit: {$sourceName}");
        }

        $durationSeconds = calculateDurationFromPcmWav($wavBytes);

        $fields = [
            'asset_ref' => $metadata['asset_ref'],
            'purpose' => $metadata['purpose'],
            'notes' => $metadata['notes'],
            'source_path' => 'audio-assets/' . $sourceName,
            'asterisk_wav_path' => 'audio-assets/asterisk-wav/' . $wavName,
            'source_format' => 'MP3',
            'asterisk_format' => 'PCM WAV 8 kHz mono 16-bit',
            'source_bytes' => filesize($sourcePath),
            'asterisk_bytes' => filesize($wavPath),
            'duration_seconds' => $durationSeconds,
        ];

        $pdo->beginTransaction();
        try {
            if ($record) {
                $recordId = (int) $record['id'];
                $update = $pdo->prepare("UPDATE configuration_records SET name = ?, fields = ?::jsonb, updated_at = NOW() WHERE id = ?");
                $update->execute([$metadata['name'], json_encode($fields, JSON_UNESCAPED_SLASHES), $recordId]);
                $clipUpsert = $pdo->prepare('INSERT INTO local_audio_clips (record_id, pcm_wave) VALUES (?, ?) ON CONFLICT (record_id) DO UPDATE SET pcm_wave = EXCLUDED.pcm_wave');
                $clipUpsert->execute([$recordId, base64_encode($wavBytes)]);
                echo "updated|{$metadata['name']}|{$recordId}\n";
            } else {
                $insert->execute([$organizationId, 'audio-library', $metadata['name'], json_encode($fields, JSON_UNESCAPED_SLASHES)]);
                $recordId = (int) $insert->fetchColumn();
                $clipInsert->execute([$recordId, base64_encode($wavBytes)]);
                echo "created|{$metadata['name']}|{$recordId}\n";
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }
}
