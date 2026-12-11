<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Modules\Foundation\Http\ApiRequest;

final class SoftphoneControlRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('softphone.read') && $this->user()->tokenCan('softphone.read');
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'softphone.warm.start' => ['extension' => ['required', 'string', 'regex:/^[0-9]{2,8}$/D']],
            'softphone.queue-transfer' => ['queue' => ['required', 'string', 'regex:/^org[0-9]{1,9}support$/D']],
            'softphone.recording' => ['action' => ['required', 'string', 'in:pause,resume']],
            'softphone.hold', 'softphone.unhold' => [],
            default => [],
        };
    }
}
