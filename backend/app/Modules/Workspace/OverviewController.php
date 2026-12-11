<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class OverviewController
{
    public function __invoke(OverviewRequest $request, int $organization): JsonResponse
    {
        $actor = $request->user();
        $tenant = DirectoryAccess::scope($actor, $organization);
        $now = CarbonImmutable::now('UTC');
        $zone = DB::table('organization_settings_versions')->where('organization_id', $organization)
            ->orderByDesc('version')->value('timezone') ?? 'UTC';
        $localNow = $now->setTimezone($zone);
        $campaign = DashboardFilters::campaign($request, $organization);
        $from = $request->filled('from') ? CarbonImmutable::parse($request->input('from'))->utc() : $localNow->startOfDay()->utc();
        $to = $request->filled('to') ? CarbonImmutable::parse($request->input('to'))->utc() : $localNow->addDay()->startOfDay()->utc();
        $agents = DB::table('agent_registrations')->where('organization_id', $organization)->whereNull('deleted_at');
        $calls = DB::table('call_records')->where('organization_id', $organization)->when($campaign, fn($q) => $q->where('campaign_id', $campaign));
        $rangeCalls = $rangeInbound = $rangeOutbound = $rangeTalk = $rangeAnswered = null;
        $campaigns = DB::table('campaigns')->where('organization_id', $organization)->whereNull('archived_at');
        $suppressions = \App\Modules\Compliance\ContactEligibility::activeSuppressions($organization);
        $activity = DB::table('identity_audit_events')->where('scope', 'organization:'.$organization)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(8);
        $history = $recentCalls = $callsToday = $callsThisMonth = $averageTalk = $inboundToday = $outboundToday = null;
        if ($actor->hasPermission('calls.read')) {
            $observed = (clone $calls)->whereIn('direction', ['inbound','outbound'])->where('started_at', '<=', $now);
            $today = (clone $observed)->where('started_at', '>=', $localNow->startOfDay()->utc());
            $callsToday = $today->count();
            $inboundToday = (clone $today)->where('direction', 'inbound')->count();
            $outboundToday = (clone $today)->where('direction', 'outbound')->count();
            $callsThisMonth = (clone $observed)->where('started_at', '>=', $localNow->startOfMonth()->utc())->count();
            // Only single-leg fixtures identify an unambiguous answered conversation.
            $talk = DB::table('call_legs')->whereColumn('call_id', 'call_records.id')
                ->whereColumn('ended_at', '>=', 'answered_at')->where('ended_at', '<=', $now)
                ->where('call_records.leg_count', 1)
                ->selectRaw('round(extract(epoch from (ended_at - answered_at)))::integer');
            $period = (clone $observed)->where('started_at', '>=', $from)->where('started_at', '<', $to);
            $rangeCalls = (clone $period)->count();
            $rangeInbound = (clone $period)->where('direction','inbound')->count();
            $rangeOutbound = (clone $period)->where('direction','outbound')->count();
            $rangeAnswered = (clone $period)->whereExists(fn($q) => $q->selectRaw('1')->from('call_legs')->whereColumn('call_id','call_records.id')->whereNotNull('answered_at')->where('answered_at','<=',$now))->count();
            $rangeSeconds = DB::query()->fromSub((clone $period)->selectSub($talk,'seconds'),'answered')->avg('seconds');
            $rangeTalk = $rangeSeconds === null ? null : (int)round((float)$rangeSeconds);
            $seconds = DB::query()->fromSub($today->selectSub($talk, 'seconds'), 'answered')->avg('seconds');
            $averageTalk = $seconds === null ? null : (int) round((float) $seconds);
            $recentCalls = $observed->select('id', 'started_at', 'direction', 'state', 'leg_count')
                ->selectSub($talk, 'talk_seconds')->orderByDesc('started_at')->orderByDesc('id')->limit(10)
                ->get()->map(static function ($call): array {
                    return [...(array) $call, 'started_at' => CarbonImmutable::parse($call->started_at)->utc()->toISOString()];
                })->all();
            $start = $now->startOfDay()->subDays(6);
            $totals = (clone $calls)->whereBetween('started_at', [$start, $now])
                ->selectRaw("to_char(started_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') AS day, count(*) AS total")
                ->groupBy('day')->pluck('total', 'day');
            $history = [];
            for ($date = $start; $date <= $now; $date = $date->addDay()) {
                $day = $date->toDateString();
                $history[] = ['day' => $day, 'count' => (int) ($totals[$day] ?? 0)];
            }
        }

        $latestActivity = $latestChanges = null;
        if ($actor->hasPermission('identity.audit.read')) {
            $fields = ['id', 'action', 'created_at'];
            $latestActivity = (clone $activity)->get($fields)->all();
            $latestChanges = $activity->where(function ($query): void {
                $query->where('action', 'like', 'campaigns.%')
                    ->orWhere('action', 'like', 'carriers.%')
                    ->orWhere('action', 'like', 'organization.%')
                    ->orWhereIn('action', ['routing.draft_saved', 'inbound.destination_approved',
                        'inbound.destination_registered', 'inbound.flow_saved', 'integration.mapping.created',
                        'integration.subscription.created', 'billing.rate.created']);
            })->get($fields)->all();
        }

        $assets = DB::table('carrier_assets')->where('organization_id', $organization)->whereNull('archived_at');
        $assetCounts = $actor->hasPermission('carriers.read')
            ? $assets->whereIn('kind', ['endpoint', 'carrier'])->groupBy('kind')->selectRaw('kind, count(*) as total')->pluck('total', 'kind')
            : null;
        $campaignCounts = $actor->hasPermission('campaigns.read')
            ? $campaigns->selectRaw('count(*) as total, count(*) filter (where current_version > 0) as published')->first()
            : null;
        $readCalls = $actor->hasPermission('calls.read');
        $readInbound = $actor->hasPermission('inbound.read');
        $inboundCount = null;
        $callCount = null;
        if ($readCalls && $readInbound) {
            $counts = $calls->selectRaw("count(*) as total, count(*) filter (where direction = 'inbound') as inbound")->first();
            $callCount = (int) $counts->total;
            $inboundCount = (int) $counts->inbound;
        } elseif ($readCalls) {
            $callCount = $calls->count();
        } elseif ($readInbound) {
            $inboundCount = $calls->where('direction', 'inbound')->count();
        }
        return ApiResponse::success($request, [
            'organization' => ['id' => $tenant->id, 'name' => $tenant->name], 'observed_at' => $now->toISOString(),
            'timezone' => $zone,
            'metrics' => [
                'extensions' => $assetCounts === null ? null : (int) $assetCounts->get('endpoint', 0),
                'sip_trunks' => $assetCounts === null ? null : (int) $assetCounts->get('carrier', 0),
                'numbers' => $actor->hasPermission('inbound.read') ? DB::table('inbound_destinations')->where('organization_id', $organization)->where('kind', 'did')->count() : null,
                'dial_patterns' => $actor->hasPermission('routing.read') ? DB::table('configuration_records')->where('organization_id', $organization)->where('kind', 'dial-patterns')->whereNull('deleted_at')->count() : null,
                'range_calls' => $rangeCalls,
                'range_inbound' => $rangeInbound,
                'range_outbound' => $rangeOutbound,
                'range_answered' => $rangeAnswered,
                'range_talk_seconds' => $rangeTalk,
                'calls_today' => $callsToday,
                'inbound_today' => $inboundToday,
                'outbound_today' => $outboundToday,
                'calls_this_month' => $callsThisMonth,
                'average_talk_seconds' => $averageTalk,
                'agents' => $actor->hasPermission('agents.read') ? (clone $agents)->count() : null,
                'campaigns' => $campaignCounts === null ? null : (int) $campaignCounts->total,
                'published_campaigns' => $campaignCounts === null ? null : (int) $campaignCounts->published,
                'calls' => $callCount,
                'inbound_observations' => $inboundCount,
                'outbound_simulations' => $actor->hasPermission('dialing.read')
                    ? DB::table('dialing_simulations')->where('organization_id', $organization)->count() : null,
                'suppressions' => $actor->hasPermission('compliance.read') ? $suppressions->count() : null,
            ],
            'retention_reviews_due' => $actor->hasPermission('compliance.manage') && $actor->can('manage', $tenant)
                ? DB::table('consent_records')->where('organization_id', $organization)
                    ->where('retention_review_at', '<=', $now)->count()
                : null,
            'agent_states' => $actor->hasPermission('agents.read') ? $agents->selectRaw('state, count(*) as count')->groupBy('state')->orderBy('state')->get()->all() : null,
            'call_history' => $history,
            'recent_calls' => $recentCalls,
            'recent_activity' => $latestActivity,
            'recent_changes' => $latestChanges,
        ]);
    }
}
