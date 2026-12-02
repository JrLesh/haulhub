<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\System\DatabaseHealth;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HealthController
{
    public function health(Request $request): JsonResponse
    {
        return ApiResponse::success($request, ['service' => 'haulhub', 'status' => 'ok', 'api_version' => 'v1']);
    }

    public function ready(Request $request, DatabaseHealth $database): JsonResponse
    {
        if (! $database->isReady()) {
            return ApiResponse::error($request, 'DATABASE_UNAVAILABLE', 'Database is temporarily unavailable.', 503);
        }
        return ApiResponse::success($request, ['service' => 'haulhub', 'status' => 'ready', 'checks' => ['database' => 'ok']]);
    }
}
