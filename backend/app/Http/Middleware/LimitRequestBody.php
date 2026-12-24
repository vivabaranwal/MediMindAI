<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse oversized bodies before the app parses them. nginx enforces the same cap at the server level
 * (client_max_body_size); this keeps the rule when the app runs behind another server, and in tests.
 * JSON bodies get a much smaller cap than file uploads.
 */
class LimitRequestBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $length = (int) $request->server('CONTENT_LENGTH', $request->headers->get('Content-Length', 0));
        $isUpload = str_starts_with((string) $request->headers->get('Content-Type'), 'multipart/form-data');
        $limit = $isUpload ? (int) config('security.max_body_bytes') : (int) config('security.max_json_body_bytes');

        if ($length > $limit) {
            return response()->json([
                'success' => false,
                'code' => 'payload_too_large',
                'message' => $isUpload ? 'The file is too large.' : 'The request is too large.',
            ], 413);
        }

        return $next($request);
    }
}
