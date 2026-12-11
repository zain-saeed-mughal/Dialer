<?php

declare(strict_types=1);

namespace App\Modules\Workspace;

use App\Modules\Foundation\Http\ApiRequest;

final class OverviewRequest extends ApiRequest
{
    public function rules(): array
    {
        return self::windowRules() + ['campaign' => ['sometimes', 'integer', 'min:1']];
    }
}
