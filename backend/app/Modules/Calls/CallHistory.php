<?php

declare(strict_types=1);

namespace App\Modules\Calls;

use App\Modules\Provider\ProviderRead;
use App\Modules\Provider\ProviderUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class CallHistory
{
    public function __construct(private readonly ProviderRead $provider) {}

    /** Caller holds a tenant write lock for the entire replay and projection. */
    public function replay(int $organization, string $scenario): array
    {
        $inserted = $duplicates = 0;
        $calls = [];
        $partiesChanged = false;
        foreach ($this->provider->callEvents($organization, $scenario) as $input) {
            $id = ["required", "string", "max:120", 'regex:/^[A-Za-z0-9_.:-]+$/D'];
            if (
                !is_array($input) ||
                ($input["organization_id"] ?? null) !== $organization ||
                Validator::make($input, [
                    "event_id" => $id,
                    "correlation_id" => $id,
                    "leg_ref" => $id,
                    "kind" => "required|in:started,answered,ended",
                    "observed_at" => ["required", "date_format:Y-m-d\TH:i:s\Z"],
                ])->fails()
            ) {
                throw new ProviderUnavailable();
            }
            $call = CallRecord::firstOrCreate(
                ["organization_id" => $organization, "correlation_id" => $input["correlation_id"]],
                ["last_event_at" => $input["observed_at"]],
            );
            $campaignId = $input['campaign_id'] ?? null;
            if ($campaignId !== null) {
                if (!is_int($campaignId) || !DB::table('campaigns')->where('organization_id',$organization)->where('id',$campaignId)->exists()
                    || ($call->campaign_id !== null && (int)$call->campaign_id !== $campaignId)) {
                    throw new ProviderUnavailable();
                }
                if ($call->campaign_id === null) { $call->campaign_id=$campaignId; $call->save(); $partiesChanged=true; }
            }
            $direction = $input["direction"] ?? "unknown";
            $queue = $input["queue_code"] ?? null;
            if (
                !in_array($direction, ["inbound", "outbound", "unknown"], true) ||
                ($queue !== null &&
                    ($direction !== "inbound" ||
                        !is_string($queue) ||
                        !preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $queue)))
            ) {
                throw new ProviderUnavailable();
            }
            if ($direction !== "unknown") {
                if (
                    $call->direction &&
                    $call->direction !== "unknown" &&
                    ($call->direction !== $direction || $call->queue_code !== $queue)
                ) {
                    throw new ProviderUnavailable();
                }
                $call->forceFill(["direction" => $direction, "queue_code" => $queue])->save();
            }
            if ($this->recordParties($call, $input)) {
                $partiesChanged = true;
            }
            $event = [
                "organization_id" => $organization,
                "event_id" => $input["event_id"],
                "call_id" => $call->id,
                "leg_ref" => $input["leg_ref"],
                "kind" => $input["kind"],
                "observed_at" => $input["observed_at"],
            ];
            $prior = DB::table("call_events")
                ->where(["organization_id" => $organization, "event_id" => $input["event_id"]])
                ->first();
            if ($prior) {
                if (
                    (int) $prior->call_id !== $call->id ||
                    $prior->leg_ref !== $input["leg_ref"] ||
                    $prior->kind !== $input["kind"] ||
                    !Carbon::parse($prior->observed_at)->equalTo(Carbon::parse($input["observed_at"]))
                ) {
                    throw new ProviderUnavailable();
                }
                $duplicates++;
            } else {
                DB::table("call_events")->insert($event);
                $inserted++;
            }
            $calls[$call->id] = $call;
        }
        foreach ($calls as $call) {
            $this->project($call);
        }
        if ($inserted > 0 || $partiesChanged) {
            DB::afterCommit(fn() => event("calls.observations.changed", [$organization]));
        }
        return [
            "inserted" => $inserted,
            "duplicates" => $duplicates,
            "calls" => count($calls),
            "source" => "synthetic",
        ];
    }

    /**
     * Optional provider fields: the customer's E.164 number and, on an "ended" event, which party hung up.
     * A value that contradicts one already recorded for the call is rejected like any other inconsistency.
     */
    private function recordParties(CallRecord $call, array $input): bool
    {
        $number = $input["customer_number"] ?? null;
        $party = $input["hangup_party"] ?? null;
        if (
            ($number !== null && (!is_string($number) || !preg_match('/^\+[1-9][0-9]{6,14}$/D', $number))) ||
            ($party !== null && (!in_array($party, ["agent", "customer", "system"], true) || $input["kind"] !== "ended"))
        ) {
            throw new ProviderUnavailable();
        }
        $changes = [];
        foreach (["customer_number" => $number, "hangup_party" => $party] as $column => $value) {
            if ($value === null) {
                continue;
            }
            if ($call->{$column} !== null && $call->{$column} !== $value) {
                throw new ProviderUnavailable();
            }
            if ($call->{$column} === null) {
                $changes[$column] = $value;
            }
        }
        return $changes !== [] && $call->forceFill($changes)->save();
    }

    private function project(CallRecord $call): void
    {
        $events = DB::table("call_events")
            ->where("call_id", $call->id)
            ->orderBy("observed_at")
            ->orderBy("event_id")
            ->get();
        $gap = false;
        $open = false;
        foreach ($events->groupBy("leg_ref") as $ref => $sequence) {
            $start = $sequence->firstWhere("kind", "started")?->observed_at;
            $answer = $sequence->firstWhere("kind", "answered")?->observed_at;
            $end = $sequence->last(fn($event) => $event->kind === "ended")?->observed_at;
            $incomplete =
                !$start ||
                ($answer && $answer < $start) ||
                ($end && ($end < $start || ($answer && $end < $answer)));
            $gap = $gap || $incomplete;
            $open = $open || !$end;
            DB::table("call_legs")->updateOrInsert(
                ["call_id" => $call->id, "leg_ref" => $ref],
                [
                    "state" => $incomplete ? "incomplete" : ($end ? "completed" : "active"),
                    "started_at" => $start,
                    "answered_at" => $answer,
                    "ended_at" => $end,
                ],
            );
        }
        $call
            ->forceFill([
                "state" => $gap ? "incomplete" : ($open ? "active" : "completed"),
                "has_gaps" => $gap,
                "leg_count" => $events->pluck("leg_ref")->unique()->count(),
                "started_at" => $events->firstWhere("kind", "started")?->observed_at,
                "ended_at" => $open
                    ? null
                    : $events->last(fn($event) => $event->kind === "ended")?->observed_at,
                "last_event_at" => $events->last()->observed_at,
            ])
            ->save();
    }

    public function detail(CallRecord $call): array
    {
        $stamp = static fn(?string $time) => $time ? Carbon::parse($time)->utc()->toISOString() : null;
        $legs = DB::table("call_legs")->where("call_id", $call->id)->orderBy("leg_ref")->get()->map(
            fn($leg) => [
                "leg_ref" => $leg->leg_ref,
                "state" => $leg->state,
                "started_at" => $stamp($leg->started_at),
                "answered_at" => $stamp($leg->answered_at),
                "ended_at" => $stamp($leg->ended_at),
            ],
        );
        $timeline = DB::table("call_events")
            ->where("call_id", $call->id)
            ->orderBy("observed_at")
            ->orderBy("event_id")
            ->get()
            ->map(
                fn($event) => [
                    "event_id" => $event->event_id,
                    "kind" => $event->kind,
                    "leg_ref" => $event->leg_ref,
                    "observed_at" => $stamp($event->observed_at),
                ],
            );
        return [...$call->summary(), "legs" => $legs->all(), "timeline" => $timeline->all()];
    }
}
