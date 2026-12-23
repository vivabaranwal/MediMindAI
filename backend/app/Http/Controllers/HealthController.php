<?php

namespace App\Http\Controllers;

use App\Services\AIGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * GET /up and GET /api/health: is the clinic server usable?
 *
 * Reports the database and whether the AI engine is reachable, using the engine's content-free /health
 * (the model is never called). A sleeping engine shows as "waking"; the probe itself starts waking it.
 * Always 200 while the process runs, so a misconfigured deploy stays up and explains itself here instead
 * of being restarted in a loop. Holds no patient data and no secret values.
 */
class HealthController extends Controller
{
    public function __invoke(AIGatewayService $ai): JsonResponse
    {
        $problems = [];

        try {
            DB::select('select 1');
            $database = 'ok';
        } catch (\Throwable) {
            $database = 'error';
            $problems[] = 'database unreachable (check DB_URL)';
        }

        if ((string) config('app.key') === '') {
            $problems[] = 'APP_KEY not set';
        }

        // Cache on the local disk (not the database) so this works when the database does not.
        $engine = $this->cached('health:engine', 15, fn () => $ai->health());
        if ($engine['state'] === 'not_configured') {
            $problems[] = 'AI engine not configured (FASTAPI_URL / FASTAPI_INTERNAL_SECRET)';
        }
        foreach ($engine['detail']['problems'] ?? [] as $p) {
            $problems[] = 'engine: ' . $p;
        }

        $status = $database !== 'ok' ? 'down' : (($engine['state'] === 'ok' && ! $problems) ? 'ok' : 'degraded');

        return response()->json([
            'status' => $status,
            'database' => $database,
            'engine' => $engine['state'],
            'demo_mode' => (bool) config('demo.enabled'),
            'problems' => array_values($problems),
        ])->header('Cache-Control', 'no-store');
    }

    private function cached(string $key, int $seconds, callable $fn): array
    {
        try {
            $store = Cache::store('file');
            $hit = $store->get($key);
            if (is_array($hit)) {
                return $hit;
            }
            $value = $fn();
            // A waking engine is re-probed sooner so the UI sees it come up.
            $store->put($key, $value, $value['state'] === 'ok' ? $seconds : 5);

            return $value;
        } catch (\Throwable) {
            return $fn();
        }
    }
}
