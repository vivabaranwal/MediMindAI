<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\Report;
use App\Models\User;
use App\Services\Ai\ConsentService;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    private function enableDemo(): void
    {
        config(['demo.enabled' => true, 'services.fastapi.url' => 'http://engine.test', 'services.fastapi.secret' => 'demo-test-secret-0123456789']);
        Storage::fake();
        Queue::fake(); // the sample reports are queued, not analysed, here
        $this->seed(DemoSeeder::class);
    }

    public function test_demo_login_is_404_when_demo_mode_is_off(): void
    {
        $this->postJson('/api/auth/demo-login', ['role' => 'reception'])->assertNotFound();
        $this->getJson('/api/auth/options')->assertOk()->assertJsonPath('demo', false);
    }

    public function test_demo_login_signs_in_as_each_role_and_is_audited(): void
    {
        $this->enableDemo();
        $this->getJson('/api/auth/options')->assertJsonPath('demo', true);

        foreach (['reception' => 'front_desk', 'junior' => 'doctor', 'senior' => 'doctor', 'admin' => 'clinic_admin'] as $role => $expected) {
            $r = $this->postJson('/api/auth/demo-login', ['role' => $role])->assertOk()->assertJsonPath('user.role', $expected);
            $this->assertArrayNotHasKey('password', $r->json('user'));
            $this->getJson('/api/user', ['Authorization' => 'Bearer ' . $r->json('access_token')])->assertOk();
            $this->app['auth']->forgetGuards();
        }
        $this->assertSame(4, AuditLog::where('action', 'like', 'DEMO_LOGIN %')->count());
        $this->postJson('/api/auth/demo-login', ['role' => 'super_admin'])->assertStatus(422);
    }

    public function test_demo_login_is_rate_limited_per_ip(): void
    {
        $this->enableDemo();
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/demo-login', ['role' => 'reception'])->assertOk();
            $this->app['auth']->forgetGuards();
        }
        $this->postJson('/api/auth/demo-login', ['role' => 'reception'])
            ->assertStatus(429)->assertJsonPath('code', 'rate_limited')
            ->assertJsonPath('message', 'Too many requests. Please wait a minute and try again.');
    }

    public function test_seeder_builds_every_workflow_stage_with_fictional_data_and_no_ai_output(): void
    {
        $this->enableDemo();

        $this->assertSame(8, Patient::count());
        $this->assertSame(['booked' => 2, 'completed' => 3, 'in_consultation' => 2, 'in_queue' => 2],
            Appointment::selectRaw('status, count(*) as n')->groupBy('status')->orderBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(['Asha Menon', 'Dr. Kabir Rao', 'Dr. Meera Iyer', 'Clinic Admin'],
            User::orderBy('id')->get()->pluck('name')->all());

        $consents = app(ConsentService::class);
        $this->assertSame(1, Patient::all()->reject(fn ($p) => $consents->hasAiConsent($p))->count());
        $this->assertTrue(Patient::whereHas('allergies')->get()->contains(fn ($p) => $p->allergies->contains('allergen', 'Penicillin')));

        $this->assertSame(0, \App\Models\AiBrief::count(), 'no AI output is pre-generated');
        $this->assertSame(0, \App\Models\SoapNote::where('is_ai_generated', true)->count());
        $this->assertSame(1, \App\Models\SoapNote::where('doctor_signed', true)->count());
        $this->assertSame(3, \App\Models\Prescription::where('doctor_approved', true)->count()); // today's + two earlier visits
        $this->assertSame(1, \App\Models\Followup::count());

        // The senior doctor's demo case has the junior's typed handoff summary (not AI output).
        $rohan = Patient::all()->firstWhere('name', DemoSeeder::MARKER_PATIENT);
        $intake = \App\Models\Symptom::where('patient_id', $rohan->id)->first();
        $summary = $intake->symptoms['summary'];
        $this->assertNotEmpty($summary['subjective']);
        $this->assertStringContainsString('5 days', $summary['timeline']);
        $this->assertContains('Right ear feels blocked', $summary['symptoms']);
        $this->assertContains('No swelling or tenderness behind the ear', $summary['negatives']);
        $this->assertFalse((bool) $intake->ai_processed);

        // Rohan's case shows one earlier visit of his own and one de-identified similar case.
        $history = app(\App\Services\Clinical\CaseHistoryService::class);
        $current = $intake->encounter;
        $this->assertSame(['Seasonal allergic rhinitis'], array_column($history->previousVisits($current), 'diagnosis'));
        $similar = $history->similarCases($current)['cases'];
        $this->assertCount(1, $similar);
        $this->assertSame(['60-69', 'Male', 'improved'], [$similar[0]['age_band'], $similar[0]['sex'], $similar[0]['outcome']]);

        $this->assertSame(['application/pdf', 'image/jpeg', 'image/png'], Report::orderBy('mime_type')->pluck('mime_type')->all());
        $this->assertTrue(Report::all()->every(fn ($r) => $r->status === 'pending_analysis'));
        Queue::assertPushed(\App\Jobs\AnalyzeReportJob::class, 3);

        // Idempotent.
        $this->seed(DemoSeeder::class);
        $this->assertSame(8, Patient::count());
    }

    public function test_demo_reset_wipes_purges_vectors_and_reseeds(): void
    {
        $this->enableDemo();
        Http::fake(['engine.test/*' => Http::response(['patient_id' => 1, 'deleted' => true])]);
        $visitorPatient = Patient::create(['name' => 'Visitor Added', 'mobile' => '+919222200001']);
        $extraUser = User::create(['name' => 'Visitor Staff', 'email' => 'visitor@x.test', 'mobile' => '+919222200002',
            'password' => bcrypt('x-long-password'), 'role' => 'front_desk', 'status' => 'active']);

        $this->artisan('demo:reset', ['--force' => true])->assertSuccessful();

        $this->assertSame(8, Patient::count());
        $this->assertNull(Patient::find($visitorPatient->id));
        $this->assertNull(User::find($extraUser->id));
        $this->assertSame(4, User::count());
        Http::assertSentCount(9); // one vector purge per patient that existed (8 demo + 1 visitor)
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), "/patients/{$visitorPatient->id}/vectors"));
    }

    public function test_demo_reset_still_reseeds_when_the_engine_is_asleep(): void
    {
        $this->enableDemo();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('asleep'));

        $this->artisan('demo:reset', ['--force' => true])->assertSuccessful();
        $this->assertSame(8, Patient::count());
    }

    public function test_demo_reset_refuses_without_demo_mode(): void
    {
        $this->artisan('demo:reset', ['--force' => true])->assertFailed();
    }

    public function test_bootstrap_resets_only_when_stale(): void
    {
        $this->enableDemo();
        Http::fake(['engine.test/*' => Http::response(['deleted' => true])]);

        $this->artisan('demo:bootstrap')->expectsOutputToContain('resetting')->assertSuccessful(); // never reset yet
        $this->artisan('demo:bootstrap')->expectsOutputToContain('fresh')->assertSuccessful();

        $this->travel(25)->hours();
        $this->artisan('demo:bootstrap')->expectsOutputToContain('resetting')->assertSuccessful();
    }

    public function test_daily_reset_is_scheduled_at_3am_india_time(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'demo:reset'));
        $this->assertNotNull($event);
        $this->assertSame('0 3 * * *', $event->expression);
        $this->assertSame('Asia/Kolkata', $event->timezone);
    }
}
