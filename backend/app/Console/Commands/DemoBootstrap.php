<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Run by the container entrypoint on every start. With DEMO_MODE=true it resets the demo when it was never
 * seeded or the last reset is older than DEMO_MAX_AGE_HOURS: a sleeping free instance misses the 03:00
 * schedule, so the reset also happens on the first wake-up after it.
 */
class DemoBootstrap extends Command
{
    protected $signature = 'demo:bootstrap';

    protected $description = 'Seed or refresh the demo data if needed (DEMO_MODE only)';

    public function handle(): int
    {
        if (! config('demo.enabled')) {
            $this->line('DEMO_MODE is off; nothing to do.');

            return self::SUCCESS;
        }

        $last = Cache::get(DemoReset::LAST_RESET_KEY);
        $stale = ! $last || Carbon::parse($last)->lt(now()->subHours((int) config('demo.max_age_hours')));
        $missing = ! \App\Models\User::where('email', config('demo.users.senior'))->exists();

        if ($stale || $missing) {
            $this->info($missing ? 'Demo data missing: seeding.' : "Last demo reset {$last}: resetting.");

            return $this->call('demo:reset', ['--force' => true]);
        }

        $this->line("Demo data is fresh (last reset {$last}).");

        return self::SUCCESS;
    }
}
