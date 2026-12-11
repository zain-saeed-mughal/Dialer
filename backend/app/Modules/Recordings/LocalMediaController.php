<?php

declare(strict_types=1);

namespace App\Modules\Recordings;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Workspace\ConfigurationRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LocalMediaController
{
    public function __invoke(LocalMediaRequest $request, int $organization, int $record, DirectoryAccess $access): JsonResponse
    {
        $board = $request->routeIs('media.slots.*');
        $records = ConfigurationRecord::where('organization_id',$organization)->where('kind',$board?'soundboards':'audio-library');
        $clips = DB::table('local_audio_clips as c')->join('configuration_records as r','r.id','=','c.record_id')
            ->where('r.organization_id',$organization)->where('r.kind','audio-library')->whereNull('r.deleted_at')
            ->where(function ($query) {
                $query->whereRaw("r.fields->>'purpose' is null")
                    ->orWhereRaw("r.fields->>'purpose' in ('General','Announcement','Soundboard','Music on Hold','Hold music')");
            });
        $layouts = ConfigurationRecord::where('organization_id', $organization)
            ->where('kind', 'soundboard-layout')->where('name', (string) $record);
        if ($request->isMethodSafe()) {
            DirectoryAccess::scope($request->user(),$organization);
            $row = $records->findOrFail($record);
            if ($board) {
                $ids = (clone $clips)->join('soundboard_clip_slots as s','s.clip_id','=','c.record_id')
                    ->where('s.board_id',$record)->orderBy('s.position')->pluck('c.record_id')->all();
                $groups = $layouts->first()?->fields['groups'] ?? [];
                $values = [
                    'available' => $clips->orderBy('r.name')->orderBy('r.id')->get(['r.id','r.name'])->all(),
                    'clip_ids' => $ids,
                    'groups' => array_map(fn ($group) => [
                        'name' => $group['name'],
                        'clip_ids' => array_values(array_intersect($group['clip_ids'], $ids)),
                    ], $groups),
                ];
            } else {
                $values = ['audio' => $clips->where('c.record_id',$record)->value('c.pcm_wave')];
            }
            return ApiResponse::success($request,['version'=>$row->version,...$values]);
        }
        $data = $access->change($request,$organization,'manage',$board?'soundboard.slots.saved':'audio.clip.saved',
            function () use ($board,$request,$records,$clips,$record,$layouts,$organization) {
                $row = $records->lockForUpdate()->findOrFail($record);
                abort_unless($row->version === $request->integer('expected_version'),409);
                if ($board) {
                    $ids = $request->validated('clip_ids');
                    $groups = $request->validated('groups', []);
                    if ($groups && array_merge(...array_column($groups, 'clip_ids')) !== $ids) {
                        throw ValidationException::withMessages(['groups' => ['Group order must match the order of the clips.']]);
                    }
                    if ($clips->whereIn('c.record_id',$ids)->count() !== count($ids)) {
                        throw ValidationException::withMessages(['clip_ids'=>['Choose available audio clips from this organization.']]);
                    }
                    DB::table('soundboard_clip_slots')->where('board_id',$record)->delete();
                    foreach ($ids as $position=>$clip) DB::table('soundboard_clip_slots')->insert(['board_id'=>$record,'clip_id'=>$clip,'position'=>$position]);
                    $layout = $layouts->first() ?? new ConfigurationRecord();
                    if ($groups || $layout->exists) {
                        $layout->organization_id = $organization;
                        $layout->kind = 'soundboard-layout';
                        $layout->name = (string) $record;
                        $layout->version = $row->version + 1;
                        $layout->fields = ['groups' => $groups];
                        $layout->save();
                    }
                    $values = ['clip_ids'=>$ids, 'groups'=>$groups];
                } else {
                    $audio = PcmClip::normalize($request->validated('audio'));
                    DB::table('local_audio_clips')->updateOrInsert(['record_id'=>$record],['pcm_wave'=>$audio]);
                    $values = ['audio'=>$audio];
                }
                $row->increment('version');
                return ['version'=>$row->version,...$values];
            });
        return ApiResponse::success($request,$data);
    }
}
