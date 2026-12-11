<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiRequest;
use App\Modules\Foundation\Http\ApiResponse;
use App\Modules\Organizations\DirectoryAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class MediaResolutionController extends ApiRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user->hasPermission('recordings.read') && $user->hasPermission('campaigns.read');
    }

    public function rules(): array
    {
        return [
            'event' => ['required', 'string', 'max:64'],
            'campaign_id' => ['sometimes', 'integer:strict', 'min:1'],
        ];
    }

    public function __invoke(int $organization): JsonResponse
    {
        DirectoryAccess::scope($this->user(), $organization);
        $campaignId = $this->validated('campaign_id');
        if ($campaignId !== null) {
            $exists = DB::table('campaigns')->where('organization_id', $organization)->where('id', $campaignId)->whereNull('archived_at')->exists();
            if (!$exists) abort(422, 'Choose an active campaign in this organization.');
        }
        $resolution = MediaConfiguration::resolve($organization, (string) $this->validated('event'), $campaignId);
        return ApiResponse::success($this, $resolution);
    }
}
