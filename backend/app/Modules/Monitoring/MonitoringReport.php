<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Provider\MockReportObservations;
use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MonitoringReport
{
    private const LIMIT = 500;
    /** Calls that ended within this window are listed as recent, with the party that hung up. */
    private const RECENT_MINUTES = 15;
    private const RECENT_LIMIT = 10;

    public function __construct(
        private readonly MockReportObservations $fixtures,
        private readonly ProviderRead $provider,
    ) {}

    public function read(int $organization, string $source, bool $canReadCampaigns, ?int $campaign = null): array
    {
        if ($campaign === null && in_array($source, ['service-desk', 'after-hours'], true)) {
            return $this->sample($source);
        }

        $now = now()->utc();
        $since = $now->copy()->subHours(2);
        $fresh = $now->copy()->subMinutes(2);
        $calls = DB::table('call_records as c')->where('c.organization_id', $organization)
            ->when($campaign, fn($q) => $q->where('c.campaign_id',$campaign))
            ->whereBetween('c.started_at', [$since, $now])
            ->orderByDesc('c.started_at')->orderByDesc('c.id')->limit(self::LIMIT + 1)
            ->select('c.id', 'c.direction', 'c.state', 'c.queue_code', 'c.started_at', 'c.ended_at', 'c.last_event_at', 'c.customer_number', 'c.hangup_party')
            ->get();
        $agents = DB::table('agent_registrations')->where('organization_id', $organization)
            ->whereNull('deleted_at')->orderByRaw('observed_at DESC NULLS LAST')->orderBy('id')
            ->limit(self::LIMIT + 1)->get(['id', 'name', 'state', 'observed_at']);

        if ($campaign === null && $source === 'auto' && $calls->isEmpty()
            && !$agents->contains(fn ($agent): bool => $agent->observed_at && Carbon::parse($agent->observed_at)->between($since, $now))
            && app()->environment('local', 'testing') && config('dialer.provider') === 'mock') {
            return $this->sample('service-desk');
        }

        $limited = $calls->count() > self::LIMIT || $agents->count() > self::LIMIT;
        $calls = $calls->take(self::LIMIT);
        $legs = DB::table('call_legs')->whereIn('call_id', $calls->pluck('id'))
            ->whereIn('state', ['active', 'completed'])->get(['call_id', 'started_at', 'answered_at', 'ended_at'])->groupBy('call_id');
        $active = [];
        $answered = 0;
        foreach ($calls as $call) {
            $callLegs = $legs->get($call->id, collect());
            $answered += (int) $callLegs->contains(fn ($leg): bool => $leg->answered_at !== null);
            if ($call->state !== 'active' || !Carbon::parse($call->last_event_at)->between($fresh, $now)) {
                continue;
            }
            $connected = $callLegs->contains(fn ($leg): bool => $leg->answered_at !== null && $leg->ended_at === null);
            $state = $connected ? 'Connected' : ($call->direction === 'inbound' && $call->queue_code ? 'Waiting' : 'Dialing');
            $active[] = [
                'id' => (string) $call->id, 'direction' => $call->direction, 'state' => $state,
                'queue' => $call->queue_code, 'agent' => null, 'campaign' => null, 'trunk' => null,
                'customer_number' => self::mask($call->customer_number), 'hung_up_by' => null,
                'seconds' => (int) Carbon::parse($call->started_at)->diffInSeconds($now),
                'observed_at' => Carbon::parse($call->last_event_at)->utc()->toISOString(),
            ];
        }
        $recentSince = $now->copy()->subMinutes(self::RECENT_MINUTES);
        $recent = $calls->filter(fn ($call): bool => $call->state === 'completed' && $call->ended_at
                && Carbon::parse($call->ended_at)->between($recentSince, $now))
            ->sortByDesc(fn ($call) => Carbon::parse($call->ended_at)->getTimestamp())->take(self::RECENT_LIMIT)
            ->map(fn ($call): array => [
                'id' => (string) $call->id, 'direction' => $call->direction, 'queue' => $call->queue_code,
                'agent' => null, 'campaign' => null, 'customer_number' => self::mask($call->customer_number),
                'hung_up_by' => $call->hangup_party,
                'seconds' => (int) Carbon::parse($call->started_at)->diffInSeconds(Carbon::parse($call->ended_at)),
                'ended_at' => Carbon::parse($call->ended_at)->utc()->toISOString(),
            ])->values()->all();
        $roster = $agents->take(self::LIMIT)->map(fn ($agent): array => [
            'id' => (string) $agent->id, 'name' => $agent->name, 'campaign' => null,
            'state' => !$agent->observed_at ? 'Unobserved' :
                (Carbon::parse($agent->observed_at)->between($fresh, $now) ? $this->agentState($agent->state) : 'Stale'),
            'observed_at' => $agent->observed_at ? Carbon::parse($agent->observed_at)->utc()->toISOString() : null,
        ])->all();
        $series = [];
        $allLegs = $legs->flatten(1);
        $freshCalls = array_fill_keys(array_column($active, 'id'), true);
        for ($point = $since->copy()->addMinutes(10); $calls->isNotEmpty() && $point->lte($now); $point->addMinutes(10)) {
            $start = $point->copy()->subMinutes(10);
            $bucket = $calls->filter(fn ($call): bool => Carbon::parse($call->started_at)->between($start, $point)
                && Carbon::parse($call->started_at)->gt($start));
            $series[] = [
                'at' => $point->toISOString(),
                'channels' => $allLegs->filter(fn ($leg): bool => $leg->started_at && Carbon::parse($leg->started_at)->lte($point)
                    && ($leg->ended_at ? Carbon::parse($leg->ended_at)->gt($point) : isset($freshCalls[$leg->call_id])))->count(),
                'agents' => null,
                'attempts' => $bucket->count(),
                'answered' => $bucket->filter(fn ($call): bool => $legs->get($call->id, collect())
                    ->contains(fn ($leg): bool => $leg->answered_at !== null))->count(),
                'drop_percent' => null,
            ];
        }

        return ['source' => 'workspace', 'as_of' => $now->toISOString(), 'limited' => $limited,
            'attempts' => $calls->count(), 'answered' => $answered, 'abandoned' => null, 'calls' => $active,
            'recent_calls' => $recent, 'agents' => $roster,
            'campaigns' => $canReadCampaigns ? $this->campaigns($organization) : [], 'carriers' => [], 'samples' => $series];
    }

    private function campaigns(int $organization): array
    {
        $records = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at')
            ->whereNotNull('provider_key')->orderBy('name')->limit(100)->get(['name', 'provider_key']);
        $result = [];
        foreach ($records as $record) {
            try {
                $metrics = $this->provider->campaignOperations($organization, 'mock:'.$organization.':'.$record->provider_key)['metrics'] ?? null;
            } catch (ProviderUnavailable) {
                $metrics = null;
            }
            if ($metrics !== null) {
                $result[] = ['name' => $record->name, 'attempts' => $metrics['calls_today'], 'answered' => null,
                    'waiting' => $metrics['waiting'], 'connected' => $metrics['connected'], 'dialing' => $metrics['dialing'],
                    'drop_percent' => $metrics['abandon_rate'], 'online' => $metrics['online']];
            }
        }
        return $result;
    }

    private function sample(string $source): array
    {
        $fixture = $this->fixtures->scenario($source);
        $stamp = fn (string $time): string => Carbon::parse('2026-12-01 '.$time, 'UTC')->toISOString();
        $calls = collect($fixture['calls'] ?? []);
        $active = $calls->whereIn('state', ['Connected', 'Ringing', 'Waiting'])->values();
        $activeRows = $active->map(fn (array $call): array => [
            'id' => $call['id'], 'direction' => $call['direction'],
            'state' => $call['state'] === 'Ringing' ? ($call['direction'] === 'inbound' && $call['queue'] ? 'Waiting' : 'Dialing') : $call['state'],
            'queue' => $call['queue'], 'agent' => $call['agent'], 'campaign' => $call['campaign'], 'trunk' => $call['trunk'],
            'customer_number' => self::mask($call['customer_number'] ?? null), 'hung_up_by' => null,
            'seconds' => $call['state'] === 'Connected' ? $call['talk'] : $call['wait'], 'observed_at' => $stamp($call['at']),
        ]);
        $recentRows = $calls->where('state', 'Ended')->sortByDesc('at')->take(self::RECENT_LIMIT)->map(fn (array $call): array => [
            'id' => $call['id'], 'direction' => $call['direction'], 'queue' => $call['queue'], 'agent' => $call['agent'],
            'campaign' => $call['campaign'], 'customer_number' => self::mask($call['customer_number'] ?? null),
            'hung_up_by' => $call['hangup'] ?? null, 'seconds' => (int) $call['wait'] + (int) $call['talk'],
            'ended_at' => $stamp($call['at']),
        ])->values();
        $agents = $calls->filter(fn (array $row): bool => !!$row['agent'])->groupBy('agent')
            ->map(fn (Collection $rows, string $name): array => [
                'id' => $name, 'name' => $name, 'state' => $active->where('agent', $name)->contains('state', 'Connected') ? 'On call' : 'Ready',
                'campaign' => ($active->where('agent', $name)->last() ?? $rows->last())['campaign'],
                'observed_at' => $stamp($rows->last()['at']),
            ])->values()->all();
        $campaigns = $calls->groupBy('campaign')->map(function (Collection $rows, string $name) use ($activeRows, $agents): array {
            $active = $activeRows->where('campaign', $name);
            return ['name' => $name, 'attempts' => $rows->count(), 'answered' => $rows->sum('connected'),
                'waiting' => $active->where('state', 'Waiting')->count(), 'connected' => $active->where('state', 'Connected')->count(),
                'dialing' => $active->where('state', 'Dialing')->count(), 'drop_percent' => round(100 * $rows->sum('abandoned') / $rows->count(), 1),
                'online' => collect($agents)->where('campaign', $name)->count()];
        })->values()->all();
        $carriers = $calls->groupBy('trunk')->map(fn (Collection $rows, string $name): array => [
            'name' => $name, 'attempts' => $rows->count(), 'answered' => $rows->sum('connected'), 'pdd_ms' => round($rows->avg('pdd'), 1),
        ])->values()->all();
        $samples = array_map(function (array $sample) use ($calls, $stamp): array {
            $bucket = $calls->where('at', $sample['minute']);
            return ['at' => $stamp($sample['minute']), 'channels' => $sample['channels'], 'agents' => $sample['agents'],
                'attempts' => $bucket->count(), 'answered' => $bucket->sum('connected'),
                'drop_percent' => $bucket->isEmpty() ? null : round(100 * $bucket->sum('abandoned') / $bucket->count(), 1)];
        }, $fixture['samples'] ?? []);

        return ['source' => $source, 'as_of' => $stamp($calls->max('at') ?? '00:00'), 'limited' => false,
            'attempts' => $calls->count(), 'answered' => $calls->sum('connected'), 'abandoned' => $calls->sum('abandoned'),
            'calls' => $activeRows->all(), 'recent_calls' => $recentRows->all(), 'agents' => $agents, 'campaigns' => $campaigns,
            'carriers' => $carriers, 'samples' => $samples];
    }

    /** Live screens show only the start and the last four digits of a customer's number. */
    public static function mask(?string $number): ?string
    {
        if ($number === null || strlen($number) < 8) {
            return null;
        }
        return substr($number, 0, max(2, strlen($number) - 7)).' ••• '.substr($number, -4);
    }

    private function agentState(string $state): string
    {
        return match ($state) {
            'available' => 'Ready',
            'connected' => 'On call',
            'paused' => 'Paused',
            'wrap_up' => 'Wrap-up',
            'offline' => 'Offline',
            default => 'Unknown',
        };
    }
}
