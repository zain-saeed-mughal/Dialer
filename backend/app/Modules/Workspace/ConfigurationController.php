<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Carriers\CallerIdPool;
use App\Modules\Carriers\InventoryProfiles;
use App\Modules\Carriers\RemoteAnswerTarget;
use App\Modules\Inbound\ConferenceAccess;
use App\Modules\Leads\LeadFieldRules;
use App\Modules\Leads\LeadFilterRules;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Recordings\PcmClip;
use App\Modules\RoutingPolicy\TelephonyPlan;
use App\Modules\RoutingPolicy\TimeConditionSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ConfigurationController
{
    public function __construct(private readonly DirectoryAccess $access, private readonly ConferenceAccess $conferenceAccess) {}

    public function index(ConfigurationRequest $request, int $organization, string $kind): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization);
        $rows = ConfigurationRecord::where('organization_id', $organization)->where('kind', $kind)
            ->orderBy('name')->orderBy('id')->paginate($request->integer('per_page', 25));
        if ($kind === 'conferences') return ApiResponse::page($request, $this->conferenceAccess->records($organization, $rows));
        if ($kind !== 'blacklist') return ApiResponse::page($request,$rows);
        $origins = ConfigurationRecord::where('organization_id',$organization)->where('kind','blacklist-origin')
            ->whereIn('name',$rows->pluck('id')->map(strval(...)))->get()->keyBy('name');
        return ApiResponse::page($request,$rows,fn ($row)=>[...$row->toArray(),'recorded_at'=>$row->created_at->toISOString(),
            'source'=>$origins->get($row->id)?->fields['source']??'operator','added_by'=>$origins->get($row->id)?->fields['added_by']??null]);
    }

    public function save(ConfigurationRequest $request, int $organization, string $kind, ?int $record = null): JsonResponse
    {
        $action = $request->isMethod('delete') ? 'archived' : ($record === null ? 'created' : 'updated');
        $result = $this->access->change($request, $organization, 'manage', 'configuration.'.$kind.'.'.$action,
            function () use ($request, $organization, $kind, $record): array {
                if ($record === null) {
                    if ($kind === 'global-defaults') {
                        abort_if(ConfigurationRecord::where('organization_id', $organization)->where('kind', $kind)->exists(), 409);
                    }
                    $row = new ConfigurationRecord();
                    $row->organization_id = $organization;
                    $row->kind = $kind;
                    $row->version = 1;
                } else {
                    $row = ConfigurationRecord::where('organization_id', $organization)->where('kind', $kind)
                        ->lockForUpdate()->findOrFail($record);
                    abort_unless($row->version === $request->integer('expected_version'), 409);
                    $row->version++;
                }
                if ($request->isMethod('delete')) {
                    if ($kind === 'cid-apis' && ConfigurationRecord::where('organization_id', $organization)
                        ->where('kind', 'caller-id-sources')->where('fields->cid_api_id', $record)->exists()) {
                        throw ValidationException::withMessages(['record' => ['Remove this mapping from its caller ID sources before archiving.']]);
                    }
                    $row->save();
                    $row->delete();
                    if ($kind === 'conferences') return $this->conferenceAccess->archive($row);
                } else {
                    $fields = $request->validated('fields');
                    if ($kind === 'lead-filters') {
                        if (!empty($fields['rules'])) {
                            LeadFilterRules::validate($fields['rules'], 'fields.rules');
                        } elseif (count(array_intersect(['field', 'operator', 'value'], array_keys($fields))) !== 3) {
                            throw ValidationException::withMessages(['fields.rules' => ['Add at least one complete condition.']]);
                        }
                    }
                    if ($kind === 'time-conditions') {
                        TimeConditionSchedule::validate($fields);
                    }
                    if ($kind === 'audio-library') {
                        $fields['asset_ref'] ??= $row->fields['asset_ref'] ?? 'audio-'.Str::uuid();
                    }
                    if ($kind==='custom-fields') {
                        $duplicate=ConfigurationRecord::where('organization_id',$organization)->where('kind',$kind)
                            ->where('fields->key',$fields['key'])->when($record!==null,fn ($q)=>$q->where('id','<>',$record))->exists();
                        if ($duplicate) throw ValidationException::withMessages(['fields.key'=>['A definition already uses this field name.']]);
                        if (isset($fields['choices']) && ($fields['type']!=='Choice' || !LeadFieldRules::choices($fields['choices']))) {
                            throw ValidationException::withMessages(['fields.choices'=>['Enter choices only for a Choice field.']]);
                        }
                        if (isset($fields['default_value']) && !LeadFieldRules::validValue($fields['default_value'],$fields)) {
                            throw ValidationException::withMessages(['fields.default_value'=>['Enter a valid default for this field type.']]);
                        }
                    }
                    if ($kind === 'caller-id-sources') {
                        $usesApi = ($fields['strategy'] ?? null) === 'CID API';
                        $mapping = $fields['cid_api_id'] ?? null;
                        if ($usesApi !== ($mapping !== null) || ($usesApi && !ConfigurationRecord::where('organization_id', $organization)
                            ->where('kind', 'cid-apis')->whereKey($mapping)->exists())) {
                            throw ValidationException::withMessages(['fields.cid_api_id' => ['Select a saved mapping for the CID API strategy only.']]);
                        }
                    }
                    if ($kind === 'caller-id-sources' && isset($fields['numbers_csv'])) {
                        $fields['numbers_csv'] = CallerIdPool::normalize($fields['numbers_csv']);
                    }
                    if ($kind === 'extension-profiles') {
                        InventoryProfiles::validateExtension($organization,$fields,$record);
                    }
                    if ($kind === 'remote-agents') {
                        $fields['endpoint'] = RemoteAnswerTarget::resolve($request->user(), $organization, $fields);
                    }
                    if (isset($fields['campaign_id']) && !DB::table('campaigns')->where('organization_id', $organization)
                        ->where('id', $fields['campaign_id'])->whereNull('archived_at')->exists()) {
                        throw ValidationException::withMessages(['fields.campaign_id' => ['Choose an active campaign in this organization.']]);
                    }
                    if (!empty($fields['campaign_ids']) && DB::table('campaigns')->where('organization_id', $organization)
                        ->whereIn('id', $fields['campaign_ids'])->whereNull('archived_at')->count() !== count($fields['campaign_ids'])) {
                        throw ValidationException::withMessages(['fields.campaign_ids' => ['Choose distinct active campaigns in this organization.']]);
                    }
                    if (isset($fields['trunk_code']) && !DB::table('carrier_assets')->where('organization_id', $organization)
                        ->where('code', $fields['trunk_code'])->where('kind', 'carrier')->whereNull('archived_at')->exists()) {
                        throw ValidationException::withMessages(['fields.trunk_code' => ['Choose an active trunk in this organization.']]);
                    }
                    if (in_array($kind, TelephonyPlan::KINDS, true)) {
                        TelephonyPlan::validateProfile($organization, $kind, $request->validated('fields'), $record);
                    }
                    if (in_array($kind, ['agent-scripts', 'audio-library', 'soundboards'], true)) {
                        $fields = MediaConfiguration::validateAndActivate($organization, $kind, $fields, $record);
                    }
                    $row->fill(['name'=>$request->validated('name'),'fields'=>$fields])->save();
                    if ($kind === 'conferences') return $this->conferenceAccess->save($row, $request->validated('access', []));
                    if ($kind === 'audio-library' && $request->validated('audio') !== null) {
                        DB::table('local_audio_clips')->insert([
                            'record_id' => $row->id,
                            'pcm_wave' => PcmClip::normalize($request->validated('audio')),
                        ]);
                    }
                }
                return $row->toArray();
            });
        return ApiResponse::success($request, $result, $record === null ? 201 : 200);
    }
}
