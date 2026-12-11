<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\CallControl\CallEventBroadcaster;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use App\Modules\Provider\CallProvider;
use App\Modules\Provider\MockCallProvider;
use App\Modules\Workspace\MediaConfiguration;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Controls on the signed-in member's current call: warm transfer (consult another extension, join all three, then
 * leave), transfer to the workspace queue, and pausing or resuming the recording. Each action works only on the
 * member's own active call, and every action is recorded. Without live calling nothing is moved and the answer says so.
 */
final class SoftphoneControlController
{
    public function __construct(
        private readonly SoftphoneExtension $extensions,
        private readonly CallProvider $provider,
        private readonly CallEventBroadcaster $stream,
        private readonly SoftphoneCallLookup $calls,
    ) {}

    public function warmStart(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        [$line, $call, $customer] = $this->mine($request, $organization);
        $target = (string) $request->validated('extension');
        $known = collect($this->extensions->directory($organization))->pluck('number')->all();
        abort_unless(in_array($target, $known, true) && $target !== (string) $line->fields['number'], 422, 'Choose another extension in this workspace.');
        abort_if($call !== null && Cache::has($this->key($organization, (int) $call->id)), 409, 'A warm transfer is already in progress.');
        $room = 'c-'.bin2hex(random_bytes(5));
        $outcome = $this->perform($organization, 'warm-start', $customer, [
            'extension' => $target, 'room' => $room, 'agent_channel' => (string) ($call->agent_channel ?? ''), 'from' => (string) $line->fields['number'],
        ]);
        if ($outcome['dispatched'] && $call !== null) {
            Cache::put($this->key($organization, (int) $call->id), ['room' => $room, 'extension' => $target, 'merged' => false], 7200);
        }

        return $this->answer($request, $organization, 'warm-start', ['extension' => $target], $outcome, ['state' => $outcome['dispatched'] ? 'consulting' : 'none']);
    }

    public function warmState(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $this->extensions->resolve($organization, $request->user());
        $call = $line === null ? null : $this->calls->active($organization, SoftphoneExtension::browserEndpoint($line, $request->user()));
        $warm = $call === null ? null : Cache::get($this->key($organization, (int) $call->id));
        $joined = false;
        if (is_array($warm)) {
            $joined = collect((array) Cache::get('confbridge:'.$warm['room'], []))->contains(fn (string $channel): bool => str_starts_with($channel, 'PJSIP/'.$warm['extension'].'-'));
        }

        return ApiResponse::success($request, [
            'state' => ! is_array($warm) ? 'none' : ($warm['merged'] ? 'conference' : 'consulting'),
            'extension' => is_array($warm) ? $warm['extension'] : null,
            'consult_joined' => $joined,
        ])->header('Cache-Control', 'no-store');
    }

    public function warmMerge(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        return $this->finishWarm($request, $organization, 'warm-merge');
    }

    public function warmCancel(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        return $this->finishWarm($request, $organization, 'warm-cancel');
    }

    public function queueTransfer(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        [, , $customer] = $this->mine($request, $organization);
        $queue = (string) $request->validated('queue');
        abort_unless($queue === self::queueName($organization), 422, 'Choose the workspace queue.');
        $outcome = $this->perform($organization, 'queue-transfer', $customer, ['queue' => $queue]);

        return $this->answer($request, $organization, 'queue-transfer', ['queue' => $queue], $outcome, ['queue' => $queue]);
    }

    public function hold(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        [$line, $call, $customer] = $this->mine($request, $organization);
        abort_if($call === null, 409, 'You have no active call.');
        $resolution = MediaConfiguration::resolve($organization, 'hold', null);
        $outcome = $this->perform($organization, 'hold', $customer, [
            'channel' => (string) $call->agent_channel,
            'resolution' => $resolution,
        ]);
        if ($outcome['dispatched']) Cache::put($this->holdKey($organization, (int) $call->id), $resolution, 7200);
        return $this->answer($request, $organization, 'hold', [], $outcome, [
            'held' => $outcome['dispatched'],
            'resolution' => $resolution,
        ]);
    }

    public function unhold(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        [$line, $call, $customer] = $this->mine($request, $organization);
        abort_if($call === null, 409, 'You have no active call.');
        $resolution = MediaConfiguration::resolve($organization, 'unhold', null);
        $outcome = $this->perform($organization, 'unhold', $customer, [
            'channel' => (string) $call->agent_channel,
            'resolution' => $resolution,
        ]);
        Cache::forget($this->holdKey($organization, (int) $call->id));
        return $this->answer($request, $organization, 'unhold', [], $outcome, [
            'held' => false,
            'resolution' => $resolution,
        ]);
    }

    private function holdKey(int $organization, int $callId): string
    {
        return 'dialer:hold:' . $organization . ':' . $callId;
    }

    public function recording(SoftphoneControlRequest $request, int $organization): JsonResponse
    {
        [, , $customer] = $this->mine($request, $organization);
        $action = (string) $request->validated('action');
        $outcome = $this->perform($organization, 'recording', $customer, ['state' => $action]);

        return $this->answer($request, $organization, 'recording-'.$action, ['action' => $action], $outcome, ['recording' => $outcome['dispatched'] ? ($action === 'pause' ? 'paused' : 'recording') : 'unavailable']);
    }

    public static function queueName(int $organization): string
    {
        return 'org'.$organization.'support';
    }

    private function finishWarm(SoftphoneControlRequest $request, int $organization, string $operation): JsonResponse
    {
        [, $call, $customer] = $this->mine($request, $organization);
        abort_if($call === null, 409, 'You have no active call.');
        $warm = Cache::get($this->key($organization, (int) $call->id));
        abort_unless(is_array($warm), 409, 'No warm transfer is in progress.');
        $consult = collect((array) Cache::get('confbridge:'.$warm['room'], []))->first(fn (string $channel): bool => str_starts_with($channel, 'PJSIP/'.$warm['extension'].'-'));
        $outcome = $this->perform($organization, $operation, $customer, ['room' => $warm['room'], 'consult_channel' => (string) $consult]);
        if ($outcome['dispatched']) {
            if ($operation === 'warm-merge') {
                Cache::put($this->key($organization, (int) $call->id), [...$warm, 'merged' => true], 7200);
            } else {
                Cache::forget($this->key($organization, (int) $call->id));
            }
        }

        return $this->answer($request, $organization, $operation, ['extension' => $warm['extension']], $outcome,
            ['state' => $operation === 'warm-merge' ? 'conference' : 'none', 'extension' => $warm['extension']]);
    }

    /** @return array{0: \App\Modules\Workspace\ConfigurationRecord, 1: ?object, 2: ?string} */
    private function mine(SoftphoneControlRequest $request, int $organization): array
    {
        DirectoryAccess::scope($request->user(), $organization, 'useSoftphone');
        $line = $this->extensions->resolve($organization, $request->user());
        abort_if($line === null, 422, 'No active softphone extension is assigned to you.');
        $call = $this->calls->active($organization, SoftphoneExtension::browserEndpoint($line, $request->user()));

        return [$line, $call, $call === null ? null : $this->calls->customerChannel((int) $call->id)];
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{mode: string, dispatched: bool, provider_ref: string}
     */
    private function perform(int $organization, string $operation, ?string $customer, array $parameters): array
    {
        $input = $parameters + ['channel' => (string) $customer];
        $live = $customer !== null && $this->provider->supports($operation);
        try {
            return $live ? $this->provider->perform($organization, $operation, $input) : (new MockCallProvider())->perform($organization, $operation, $input);
        } catch (RuntimeException) {
            abort(409, 'The call server did not accept the request.');
        }
    }

    /**
     * @param array<string, mixed> $logged
     * @param array{mode: string, dispatched: bool, provider_ref: string} $outcome
     * @param array<string, mixed> $extra
     */
    private function answer(SoftphoneControlRequest $request, int $organization, string $operation, array $logged, array $outcome, array $extra): JsonResponse
    {
        $id = DB::table('call_control_actions')->insertGetId([
            'organization_id' => $organization, 'call_id' => null, 'operation' => $operation, 'mode' => $outcome['mode'],
            'parameters' => json_encode($logged + ['source' => 'softphone', 'user_id' => $request->user()->getKey()], JSON_THROW_ON_ERROR),
            'key_id' => null, 'created_at' => now(),
        ]);
        $this->stream->publish($organization, ['operation' => $operation, 'action_id' => $id, 'call_id' => null, 'correlation_id' => null, 'at' => now()->utc()->toISOString()]);

        return ApiResponse::success($request, ['id' => $id, 'mode' => $outcome['mode'], 'dispatched' => $outcome['dispatched']] + $extra);
    }

    private function key(int $organization, int $call): string
    {
        return 'warm:'.$organization.':'.$call;
    }
}
