<?php

namespace App\Jobs;

use App\Services\AIGatewayService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Wakes a sleeping AI engine (Render free instances sleep after 15 idle minutes and take up to ~60 s to
 * start). Queued when an AI call finds the engine unreachable; it pings the content-free /health until the
 * engine answers, so the user's retry a minute later finds it awake. Never calls the model.
 */
class WarmEngineJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 8;
    public int $uniqueFor = 180;

    public static function dispatchOnce(): void
    {
        // With the sync queue (tests, artisan tinker) there is no background to wait in.
        if (config('queue.default') === 'sync') {
            return;
        }
        static::dispatch();
    }

    public function handle(AIGatewayService $ai): void
    {
        $state = $ai->health(25)['state'];
        if ($state === 'waking' && $this->attempts() < $this->tries) {
            $this->release(10);
        }
    }
}
