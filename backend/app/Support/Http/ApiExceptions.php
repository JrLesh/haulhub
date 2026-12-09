<?php

namespace App\Support\Http;

use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ApiExceptions
{
    public static function configure(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->respond(function (Response $response): Response {
            $request = request();
            $status = $response->getStatusCode();
            if (! $request->is('api/v1', 'api/v1/*') || $status < 400) {
                return $response;
            }
            [$code, $message] = match ($status) {
                400 => ['BAD_REQUEST', 'Invalid request.'],
                401 => ['UNAUTHENTICATED', 'Authentication required.'],
                403 => ['FORBIDDEN', 'Access denied.'],
                404 => ['NOT_FOUND', 'API resource not found.'],
                405 => ['METHOD_NOT_ALLOWED', 'HTTP method not allowed.'],
                409 => ['CONFLICT', 'The request conflicts with the current resource state.'],
                419 => ['SESSION_EXPIRED', 'Session expired.'],
                422 => ['VALIDATION_FAILED', 'The submitted data is invalid.'],
                429 => ['TOO_MANY_REQUESTS', 'Too many requests.'],
                503 => ['SERVICE_UNAVAILABLE', 'Service temporarily unavailable.'],
                default => $status >= 500 ? ['SERVER_ERROR', 'An unexpected server error occurred.'] : ['REQUEST_FAILED', 'The request could not be completed.'],
            };
            // Only explicitly approved business messages may bypass the generic conflict response.
            if ($status === 409 && $response instanceof \Illuminate\Http\JsonResponse) {
                $data = $response->getData(true);
                $safe = [
                    'Invoice records already exist.',
                    'An invoice issuance request is already pending for this booking.',
                    'Shipment changed. Refresh and retry.',
                    'Invalid shipment transition.',
                    'Collection is outside the active reservation. Contact dispatch.',
                    'Pickup schedule is unavailable. Contact dispatch.',
                    'Collection cannot be recorded before the agreed pickup window.',
                    'Assignment is not currently eligible for collection.',
                    'Carrier verification expires during reservation.',
                    'Vehicle is not approved for collection.',
                    'Required credential missing or expired.',
                ];
                if (in_array($data['message'] ?? null, $safe, true)) {
                    $message = $data['message'];
                }
            }
            $details = [];
            if ($status === 422 && $response instanceof \Illuminate\Http\JsonResponse) {
                $data = $response->getData(true);
                if (is_array($data['errors'] ?? null)) {
                    $details = $data['errors'];
                }
            }
            $result = ApiResponse::error($request, $code, $message, $status, $details);
            // Retain protocol headers and CORS metadata, but not the old body metadata.
            foreach ($response->headers->all() as $name => $values) {
                if (in_array($name, ['allow', 'retry-after', 'www-authenticate', 'vary'], true) || str_starts_with($name, 'access-control-')) {
                    $result->headers->set($name, $values);
                }
            }
            return $result;
        });
    }
}
