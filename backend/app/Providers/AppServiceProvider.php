<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\Reports\DatabaseReportFileStore::class, fn () => new \App\Services\Reports\DatabaseReportFileStore(
            (int) config('reports.max_bytes')
        ));
        $this->app->singleton(\App\Contracts\ReportFileStore::class, fn ($app) => new \App\Services\Reports\ReportFiles(
            $app->make(\App\Services\Reports\LocalReportFileStore::class),
            $app->make(\App\Services\Reports\DatabaseReportFileStore::class),
            (string) config('reports.storage'),
        ));

        $this->app->bind(
            \App\Contracts\SmsGateway::class,
            \App\Services\Sms\LogSmsGateway::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\PatientRepositoryInterface::class,
            \App\Repositories\PatientRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\AppointmentRepositoryInterface::class,
            \App\Repositories\AppointmentRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\SoapNoteRepositoryInterface::class,
            \App\Repositories\SoapNoteRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\PrescriptionRepositoryInterface::class,
            \App\Repositories\PrescriptionRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\ReportRepositoryInterface::class,
            \App\Repositories\ReportRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\AiBriefRepositoryInterface::class,
            \App\Repositories\AiBriefRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\FollowupRepositoryInterface::class,
            \App\Repositories\FollowupRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\OutcomeRepositoryInterface::class,
            \App\Repositories\OutcomeRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\UserRepositoryInterface::class,
            \App\Repositories\UserRepository::class
        );
        $this->app->bind(
            \App\Repositories\Contracts\AnalyticsRepositoryInterface::class,
            \App\Repositories\AnalyticsRepository::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Per-IP (or per-user) abuse limits. Every limit answers 429 with a friendly JSON message
        // (see bootstrap/app.php).
        RateLimiter::for('demo-login', fn (Request $request) => Limit::perMinute(10)->by('demo:' . $request->ip()));
        // Any state-changing API call: generous for a person clicking through, tight for a script.
        RateLimiter::for('writes', fn (Request $request) => Limit::perMinute((int) config('security.writes_per_minute', 60))
            ->by('w:' . ($request->user()?->id ?? $request->ip())));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by('u:' . ($request->user()?->id ?? $request->ip())));
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by('h:' . $request->ip()));
    }
}
