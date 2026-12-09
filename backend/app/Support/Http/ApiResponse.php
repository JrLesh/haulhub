<?php

namespace App\Support\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ApiResponse
{
    public static function requestId(Request $request): string
    {
        if (! $request->attributes->has('haulhub_request_id')) {
            $request->attributes->set('haulhub_request_id', (string) Str::uuid());
        }
        return $request->attributes->get('haulhub_request_id');
    }

    public static function success(Request $request, array $data, int $status = 200): JsonResponse
    {
        return self::make($request, ['data' => $data], $status);
    }

    public static function error(Request $request, string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }
        return self::make($request, ['error' => $error], $status);
    }

    private static function make(Request $request, array $body, int $status): JsonResponse
    {
        $id = self::requestId($request);
        $body['meta'] = ['request_id' => $id];
        return response()->json($body, $status, ['X-Request-ID' => $id, 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer']);
    }
}
