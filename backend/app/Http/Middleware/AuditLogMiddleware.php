<?php

namespace App\Http\Middleware;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Append-only audit trail.
 *  - Every write by an authenticated user (field NAMES only, never values).
 *  - Every successful VIEW of a single patient record, report (detail, file, extracted text), encounter
 *    (incl. SOAP note and brief) and prescription: who looked at which record, and when.
 * List endpoints are not logged as views. The trail has no update/delete route and the model refuses
 * changes (see AuditLog).
 */
class AuditLogMiddleware
{
    /** GET routes that open one patient's record, with the route parameter (or query key) naming it. */
    private const VIEWS = [
        'api/patients/{patient}' => 'patient',
        'api/reports/{id}' => 'id',
        'api/reports/{id}/download' => 'id',
        'api/reports/{id}/text' => 'id',
        'api/encounters/{id}' => 'id',
        'api/encounters/{id}/soap' => 'id',
        'api/encounters/{id}/previous-visits' => 'id',
        'api/encounters/{id}/similar-cases' => 'id',
        'api/ai/briefs/{encounterId}' => 'encounterId',
        'api/prescriptions' => '?encounter_id',
        'api/appointments/{id}/prescription' => 'id',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();
        if (! $user || $request->is('api/auth/logout')) {
            return $response;
        }

        $route = $request->route();
        $isWrite = in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $viewKey = $route && $request->isMethod('GET') ? (self::VIEWS[$route->uri()] ?? null) : null;

        if (! $isWrite && ($viewKey === null || ! $response->isSuccessful())) {
            return $response;
        }

        $resourceType = null;
        $resourceId = null;
        if ($route) {
            $resourceType = str_replace('Controller', '', class_basename($route->getControllerClass() ?? ''));
            if ($viewKey !== null && str_starts_with($viewKey, '?')) {
                $resourceId = $request->query(substr($viewKey, 1));
            } elseif ($viewKey !== null) {
                $resourceId = $route->parameter($viewKey);
            } else {
                $params = $route->parameters();
                $resourceId = $params ? reset($params) : null;
            }
            if (is_object($resourceId) && method_exists($resourceId, 'getKey')) {
                $resourceId = $resourceId->getKey();
            }
        }

        // Record WHICH fields were submitted, never their values: payloads are clinical text and
        // credentials, and the audit trail must not become a second copy of patient data.
        $fields = $isWrite ? array_values(array_diff(
            array_keys($request->except(['password', 'password_confirmation', 'otp', 'token'])),
            ['_token']
        )) : [];

        AuditLog::create([
            'user_id' => $user->id,
            'action' => ($isWrite ? $request->method() : 'VIEW') . ' ' . $request->path(),
            'resource_type' => $resourceType,
            'resource_id' => is_numeric($resourceId) ? (int) $resourceId : null,
            'old_values' => null,
            'new_values' => $fields ?: null,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        return $response;
    }
}
