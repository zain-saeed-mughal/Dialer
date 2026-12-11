<?php

declare(strict_types=1);

namespace App\Modules\Monitoring;

use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Foundation\Http\ProbeRequest;
use App\Modules\Identity\IdentityInput;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MonitoringController
{
    public function snapshot(ProbeRequest $request, int $organization, MonitoringSnapshot $snapshots, MonitoringStream $stream): JsonResponse
    {
        $this->authorize($request, $organization);
        return ApiResponse::success($request, [...$snapshots->read($organization), 'stream' => $stream->connection($organization, $request)]);
    }

    public function report(MonitoringReportRequest $request, int $organization, MonitoringReport $report): JsonResponse
    {
        $this->authorize($request, $organization);
        return ApiResponse::success($request, $report->read($organization, $request->validated('source', 'auto'),
            $request->user()->hasPermission('campaigns.read', $organization),
            \App\Modules\Workspace\DashboardFilters::campaign($request, $organization)));
    }

    public function subscribe(Request $request, int $organization, MonitoringStream $stream): JsonResponse
    {
        $this->authorize($request, $organization);
        $input = IdentityInput::read($request, [
            'channel_name' => ['required', 'string', 'max:150'],
            'socket_id' => ['required', 'string', 'regex:/^\d{1,20}\.\d{1,20}$/D'],
        ]);
        $channel = 'private-'.$stream->channel($organization, $request->session()->getId());
        abort_unless(hash_equals($channel, $input['channel_name']), 403);
        abort_unless($stream->connection($organization, $request), 503);
        return ApiResponse::success($request, $stream->sign($channel, $input['socket_id']));
    }

    private function authorize(Request $request, int $organization): void
    {
        abort_unless($request->user()->hasPermission('monitoring.read'), 403);
        DirectoryAccess::scope($request->user(), $organization);
        abort_unless($request->user()->hasPermission('monitoring.read', $organization), 403);
    }
}
