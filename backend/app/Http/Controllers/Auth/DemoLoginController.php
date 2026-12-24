<?php

namespace App\Http\Controllers\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/auth/demo-login { role: reception|junior|senior|admin }
 *
 * Exists only with DEMO_MODE=true (404 otherwise). Signs the visitor in as the seeded demo user for that
 * role, without any password being shown or typed. Rate-limited per IP and written to the audit log.
 */
class DemoLoginController extends LoginController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(config('demo.enabled'), 404);

        $users = (array) config('demo.users');
        $role = $request->validate([
            'role' => ['required', 'string', Rule::in(array_keys($users))],
        ])['role'];

        $user = User::where('email', $users[$role])->where('status', 'active')->first();
        if (! $user) {
            return response()->json([
                'success' => false,
                'code' => 'demo_not_ready',
                'message' => 'The demo data is still being prepared. Please try again in a minute.',
            ], 503);
        }

        $response = $this->signIn($request, $user);

        AuditLog::create([
            'user_id' => $user->id,
            'action' => "DEMO_LOGIN {$role}",
            'resource_type' => 'User',
            'resource_id' => $user->id,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        return $response;
    }
}
