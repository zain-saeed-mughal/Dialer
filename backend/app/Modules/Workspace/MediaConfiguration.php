<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MediaConfiguration
{
    public static function validateAndActivate(int $organization, string $kind, array $fields, ?int $recordId): array
    {
        if ($kind === 'agent-scripts') {
            $fields['status'] ??= 'Active';
            $fields['default_script'] ??= 'No';
            $fields['scope'] ??= 'Organization';
            $fields['campaign_ids'] ??= [];

            if (($fields['scope'] === 'Campaign') && $fields['campaign_ids'] === []) {
                self::invalid('campaign_ids', 'Choose at least one campaign for campaign-scoped scripts.');
            }
            $checksum = hash('sha256', (string) ($fields['wording'] ?? ''));
            $fields['script_content_checksum'] = $checksum;
            $previousContent = null;
            if ($recordId !== null) {
                $previous = ConfigurationRecord::where('organization_id', $organization)->where('kind', $kind)->whereKey($recordId)->first();
                $previousContent = $previous?->fields['wording'] ?? null;
            }
            if ($previousContent !== null && $previousContent !== (string) ($fields['wording'] ?? '')) {
                ConfigurationRecord::where('organization_id', $organization)
                    ->where('kind', 'audio-library')->whereNull('deleted_at')
                    ->whereRaw("(fields->>'script_id')::bigint = ?", [$recordId])
                    ->each(function (ConfigurationRecord $record): void {
                        $recordFields = $record->fields;
                        $recordFields['recording_status'] = 'Outdated';
                        $record->fields = $recordFields;
                        $record->save();
                    });
            }
            if (($fields['status'] === 'Active') && isset($fields['voice_recording_id'])) {
                $valid = ConfigurationRecord::where('organization_id', $organization)
                    ->where('kind', 'audio-library')->whereKey($fields['voice_recording_id'])->exists();
                if (!$valid) self::invalid('voice_recording_id', 'Choose a voice recording from this organization.');
            }
            if (($fields['status'] === 'Active') && ($fields['default_script'] === 'Yes')) {
                self::clearOtherDefaults($organization, $kind, $recordId, $fields, 'default_script', 'call_event');
            }
        }

        if ($kind === 'audio-library') {
            $fields['status'] ??= 'Active';
            $fields['default_voice'] ??= 'No';
            $fields['language'] ??= 'English';
            if (($fields['default_voice'] === 'Yes') && ($fields['status'] === 'Active')) {
                self::clearOtherDefaults($organization, $kind, $recordId, $fields, 'default_voice', 'voice_profile');
            }
        }

        if ($kind === 'soundboards') {
            $fields['status'] ??= 'Active';
            $fields['default_sound'] ??= 'No';
            $fields['loop_enabled'] ??= 'No';
            $fields['volume'] ??= 100;
            $fields['priority'] ??= 50;
            if (($fields['default_sound'] === 'Yes') && ($fields['status'] === 'Active')) {
                self::clearOtherDefaults($organization, $kind, $recordId, $fields, 'default_sound', 'call_event');
            }
        }

        return $fields;
    }

    public static function resolve(int $organization, string $event, ?int $campaignId = null): array
    {
        $script = ConfigurationRecord::where('organization_id', $organization)
            ->where('kind', 'agent-scripts')->whereNull('deleted_at')
            ->whereRaw("fields->>'status' = 'Active'")
            ->whereRaw("fields->>'call_event' = ?", [$event])
            ->where(function ($scope) use ($campaignId) {
                $scope->whereRaw("fields->>'scope' = 'Organization'");
                if ($campaignId !== null) {
                    $scope->orWhereRaw("(fields->>'scope' = 'Campaign' AND fields->'campaign_ids' @> ?::jsonb)", [json_encode([$campaignId])]);
                }
            })
            ->orderByRaw("CASE WHEN fields->>'scope'='Campaign' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN fields->>'default_script'='Yes' THEN 0 ELSE 1 END")
            ->orderByDesc('version')->orderByDesc('id')->first();

        $recording = null;
        $recordingWarning = null;
        if ($script !== null) {
            $recordingId = $script->fields['voice_recording_id'] ?? null;
            if ($recordingId !== null) {
                $recording = ConfigurationRecord::where('organization_id', $organization)
                    ->where('kind', 'audio-library')->whereKey($recordingId)
                    ->whereNull('deleted_at')->whereRaw("fields->>'status' = 'Active'")->first();
            }
            if ($recording === null) {
                $recordingWarning = 'Active script has no valid active voice recording.';
            }
        } else {
            $recordingWarning = 'No active script is configured for this call event.';
        }

        $sound = ConfigurationRecord::where('organization_id', $organization)
            ->where('kind', 'soundboards')->whereNull('deleted_at')
            ->whereRaw("fields->>'status' = 'Active'")
            ->whereRaw("fields->>'call_event' = ?", [$event])
            ->where(function ($scope) use ($campaignId) {
                $scope->whereRaw("fields->>'scope' = 'Organization'");
                if ($campaignId !== null) {
                    $scope->orWhereRaw("(fields->>'scope' = 'Campaign' AND fields->'campaign_ids' @> ?::jsonb)", [json_encode([$campaignId])]);
                }
            })
            ->orderByRaw("CASE WHEN fields->>'scope'='Campaign' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN fields->>'default_sound'='Yes' THEN 0 ELSE 1 END")
            ->orderByRaw("COALESCE((fields->>'priority')::int,50) ASC")
            ->orderByDesc('version')->orderByDesc('id')->first();

        return [
            'event' => $event,
            'campaign_id' => $campaignId,
            'script' => $script === null ? null : [
                'id' => $script->id,
                'name' => $script->name,
                'version' => $script->version,
                'content' => $script->fields['wording'] ?? '',
                'category' => $script->fields['category'] ?? 'Custom Script',
            ],
            'recording' => $recording === null ? null : [
                'id' => $recording->id,
                'name' => $recording->name,
                'asset_ref' => $recording->fields['asset_ref'] ?? null,
                'format' => $recording->fields['asterisk_format'] ?? null,
            ],
            'sound' => $sound === null ? null : [
                'id' => $sound->id,
                'name' => $sound->name,
                'destination' => $sound->fields['playback_destination'] ?? 'Customer',
                'mode' => $sound->fields['playback_mode'] ?? 'Once',
                'loop' => $sound->fields['loop_enabled'] ?? 'No',
                'volume' => (int) ($sound->fields['volume'] ?? 100),
            ],
            'warnings' => array_values(array_filter([$recordingWarning, $sound === null ? 'No configured sound is available for this event.' : null])),
            'playback' => $recording !== null ? 'authorized_local_preview' : 'safe_no_playback',
        ];
    }

    private static function clearOtherDefaults(int $organization, string $kind, ?int $recordId, array $fields, string $defaultKey, string $discriminator): void
    {
        $query = ConfigurationRecord::where('organization_id', $organization)->where('kind', $kind)->whereNull('deleted_at');
        if ($recordId !== null) $query->where('id', '<>', $recordId);

        foreach ($query->get() as $row) {
            $other = $row->fields;
            if (($other[$defaultKey] ?? 'No') !== 'Yes') continue;
            $sameDiscriminator = ($other[$discriminator] ?? null) === ($fields[$discriminator] ?? null);
            $sameScope = ($kind !== 'agent-scripts') || (($other['scope'] ?? 'Organization') === ($fields['scope'] ?? 'Organization'));
            if ($sameDiscriminator && $sameScope) {
                $other[$defaultKey] = 'No';
                $row->fields = $other;
                $row->save();
            }
        }
    }

    private static function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages(['fields.' . $field => [$message]]);
    }
}
