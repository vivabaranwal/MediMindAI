<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Encounter;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Rules that matter once the API is on a public URL: body caps, rate limits, CORS, safe errors, headers,
 * record ownership, view auditing, OTP gating, the health route and engine wake-up handling.
 */
class PublicDeploymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['services.fastapi.url' => 'http://engine.test', 'services.fastapi.secret' => 'security-test-secret-0123456789']);
    }

    private function user(string $role, string $tag): User
    {
        $u = User::create(['name' => "{$role} {$tag}", 'email' => "{$tag}@sec.test", 'mobile' => '+9194444' . random_int(10000, 99999),
            'password' => bcrypt('a-strong-password'), 'role' => $role, 'status' => 'active']);
        $u->assignRole($role);

        return $u;
    }

    // -------------------------------------------------------------- abuse limits

    public function test_oversized_body_is_rejected_before_parsing(): void
    {
        Sanctum::actingAs($this->user('front_desk', 'a'));
        $this->call('POST', '/api/patients', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_LENGTH' => (string) (600 * 1024),
        ], str_repeat('x', 600 * 1024))->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
        $this->assertSame(0, Patient::count());
    }

    public function test_write_rate_limit_returns_a_friendly_429(): void
    {
        config(['security.writes_per_minute' => 3]);
        Sanctum::actingAs($this->user('front_desk', 'b'));
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/patients', ['name' => "P{$i}", 'mobile' => "+91955550000{$i}"])->assertCreated();
        }
        $this->postJson('/api/patients', ['name' => 'P9', 'mobile' => '+919555500009'])
            ->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'nobody@x.test', 'password' => 'wrong']);
        }
        $this->postJson('/api/auth/login', ['email' => 'nobody@x.test', 'password' => 'wrong'])->assertStatus(429);
    }

    // --------------------------------------------------------------- web basics

    public function test_cors_refuses_an_unknown_origin_and_allows_the_frontend(): void
    {
        config(['cors.allowed_origins' => ['https://medimind.vercel.app']]);

        $evil = $this->call('OPTIONS', '/api/auth/options', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        // The browser blocks the response unless the header names its own origin; it never does for this one.
        $this->assertNotSame('https://evil.example', $evil->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $evil->headers->get('Access-Control-Allow-Origin'));

        $good = $this->call('OPTIONS', '/api/auth/options', [], [], [], [
            'HTTP_ORIGIN' => 'https://medimind.vercel.app', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        $this->assertSame('https://medimind.vercel.app', $good->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $good->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_cors_config_never_combines_a_wildcard_with_credentials(): void
    {
        $this->assertTrue(config('cors.supports_credentials'));
        $this->assertNotContains('*', config('cors.allowed_origins'));
    }

    public function test_error_responses_contain_no_stack_trace_or_paths(): void
    {
        config(['app.debug' => false]);
        Route::middleware('api')->get('/api/__boom', fn () => throw new \RuntimeException('secret internals at /var/www/html/app/Foo.php'));

        $r = $this->getJson('/api/__boom')->assertStatus(500)->assertJsonPath('code', 'server_error');
        foreach (['trace', 'exception', 'file', 'line'] as $key) {
            $this->assertArrayNotHasKey($key, $r->json());
        }
        $this->assertStringNotContainsString('/var/www', $r->getContent());
        $this->assertStringNotContainsString('secret internals', $r->getContent());
    }

    public function test_security_headers_are_set(): void
    {
        $r = $this->getJson('/api/auth/options');
        $r->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString("frame-ancestors 'none'", $r->headers->get('Content-Security-Policy'));
    }

    // ------------------------------------------------------- ownership by role

    public function test_changing_an_id_does_not_reach_records_of_another_role_or_patient(): void
    {
        $doctorUser = $this->user('doctor', 'doc');
        $doctor = Doctor::create(['user_id' => $doctorUser->id, 'registration_number' => 'D1', 'specialization' => 'ENT', 'level' => 'senior', 'is_active' => true]);
        $mine = $this->user('patient', 'mine');
        $myRecord = Patient::create(['name' => 'Mine', 'mobile' => '+919666600001', 'user_id' => $mine->id]);
        $other = Patient::create(['name' => 'Someone Else', 'mobile' => '+919666600002']);
        Storage::fake();
        Storage::put('reports/x.pdf', '%PDF-1.4');
        $report = Report::create(['patient_id' => $other->id, 'report_type' => 'xray', 'file_name' => 'x.pdf', 'file_path' => 'reports/x.pdf', 'mime_type' => 'application/pdf']);
        $appt = \App\Models\Appointment::create(['patient_id' => $other->id, 'doctor_id' => $doctor->id, 'appointment_date' => today(),
            'appointment_time' => '10:00:00', 'slot_token' => 1, 'type' => 'regular', 'status' => 'in_queue', 'chief_complaint' => 'x']);
        $enc = Encounter::create(['appointment_id' => $appt->id, 'patient_id' => $other->id, 'doctor_id' => $doctor->id, 'encounter_date' => today(), 'status' => 'in_progress']);
        $rx = Prescription::create(['encounter_id' => $enc->id, 'patient_id' => $other->id, 'doctor_id' => $doctor->id,
            'medicines' => [['name' => 'Paracetamol', 'dosage' => '1', 'frequency' => 'BD', 'duration' => '3d']], 'doctor_approved' => false]);

        // A patient account cannot open someone else's record, report, encounter or prescription.
        Sanctum::actingAs($mine);
        $this->getJson("/api/patients/{$other->id}")->assertForbidden();
        $this->getJson("/api/patients/{$myRecord->id}")->assertForbidden(); // clinic records are staff-only routes
        $this->getJson("/api/reports/{$report->id}")->assertForbidden();
        $this->get("/api/reports/{$report->id}/download")->assertForbidden();
        $this->getJson("/api/encounters/{$enc->id}")->assertForbidden();
        $this->getJson("/api/prescriptions?encounter_id={$enc->id}")->assertForbidden();

        // Reception cannot open clinical notes or an unapproved prescription.
        Sanctum::actingAs($this->user('front_desk', 'desk'));
        $this->getJson("/api/encounters/{$enc->id}")->assertForbidden();
        $this->getJson("/api/encounters/{$enc->id}/soap")->assertForbidden();
        $this->getJson("/api/appointments/{$appt->id}/prescription")->assertStatus(404); // only signed ones exist for the desk

        // An admin cannot approve a doctor's prescription.
        Sanctum::actingAs($this->user('clinic_admin', 'adm'));
        $this->postJson("/api/prescriptions/{$rx->id}/approve")->assertForbidden();

        // Ids that do not exist are 404, not 500.
        Sanctum::actingAs($doctorUser);
        $this->getJson('/api/reports/999999')->assertNotFound();
        $this->getJson('/api/patients/999999')->assertNotFound();
        $this->getJson('/api/encounters/999999')->assertNotFound();
        $this->assertFalse((bool) $rx->fresh()->doctor_approved);
    }

    // ------------------------------------------------------------------- audit

    public function test_viewing_a_record_is_audited_and_the_trail_cannot_be_edited(): void
    {
        $desk = $this->user('front_desk', 'aud');
        $patient = Patient::create(['name' => 'Audited', 'mobile' => '+919777700001']);
        Sanctum::actingAs($desk);

        $this->getJson("/api/patients/{$patient->id}")->assertOk();
        $this->getJson('/api/patients')->assertOk(); // lists are not logged as views

        $log = AuditLog::sole();
        $this->assertSame("VIEW api/patients/{$patient->id}", $log->action);
        $this->assertSame($desk->id, $log->user_id);
        $this->assertSame($patient->id, $log->resource_id);

        $this->expectException(\LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    // -------------------------------------------------------------------- OTP

    public function test_otp_is_hidden_and_refused_in_production_without_an_sms_provider(): void
    {
        $this->app['env'] = 'production';
        config(['otp.sms_driver' => 'log']);

        $this->getJson('/api/auth/options')->assertOk()->assertJsonPath('otp', false)->assertJsonPath('password', true);
        $this->postJson('/api/auth/send-otp', ['mobile' => '+919888800001'])
            ->assertStatus(403)->assertJsonPath('code', 'otp_unavailable');
        $this->postJson('/api/auth/login', ['mobile' => '+919888800001', 'otp' => '123456'])
            ->assertStatus(403)->assertJsonPath('code', 'otp_unavailable');
    }

    public function test_otp_is_offered_with_a_real_sms_driver(): void
    {
        $this->app['env'] = 'production';
        config(['otp.sms_driver' => 'twilio']);
        $this->getJson('/api/auth/options')->assertJsonPath('otp', true);
    }

    // ---------------------------------------------------------------- health

    public function test_health_reports_database_and_engine_without_calling_the_model(): void
    {
        Http::fake(['engine.test/health' => Http::response(['status' => 'ok', 'llm_provider' => 'gemini', 'llm' => 'configured',
            'vector_store' => 'configured', 'internal_auth' => 'configured', 'problems' => []])]);

        $this->getJson('/up')->assertOk()->assertJson(['status' => 'ok', 'database' => 'ok', 'engine' => 'ok']);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('engine', 'ok');
        Http::assertSent(fn (Request $r) => $r->url() === 'http://engine.test/health');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/internal/'));
    }

    public function test_health_says_waking_when_the_engine_sleeps_and_names_missing_config(): void
    {
        \Illuminate\Support\Facades\Cache::store('file')->flush();
        Http::fake(fn () => throw new ConnectionException('asleep'));
        $this->getJson('/up')->assertOk()->assertJson(['status' => 'degraded', 'engine' => 'waking']);

        \Illuminate\Support\Facades\Cache::store('file')->flush();
        config(['services.fastapi.secret' => '']);
        $this->getJson('/up')->assertOk()->assertJsonPath('engine', 'not_configured')
            ->assertJson(fn ($j) => $j->where('problems', fn ($p) => collect($p)->contains(fn ($x) => str_contains($x, 'FASTAPI_INTERNAL_SECRET')))->etc());
        \Illuminate\Support\Facades\Cache::store('file')->flush();
    }

    // ------------------------------------------------------- engine connection

    public function test_platform_502_is_retried_once_then_succeeds(): void
    {
        $doc = $this->user('doctor', 'retry');
        Doctor::create(['user_id' => $doc->id, 'registration_number' => 'R1', 'specialization' => 'ENT', 'is_active' => true]);
        $patient = Patient::create(['name' => 'Retry', 'mobile' => '+919999900001']);
        app(\App\Services\Ai\ConsentService::class)->record($patient, 'ai_assistance', true);
        Http::fakeSequence('engine.test/internal/v1/prescriptions/check')
            ->push('<html>Bad gateway</html>', 502) // the platform waking the instance, no engine envelope
            ->push(['alerts' => [], 'disclaimer' => 'x', 'meta' => ['model' => 'm', 'latency_ms' => 1, 'prompt_version' => 'v']]);
        Sanctum::actingAs($doc);

        $this->postJson('/api/prescriptions/check', ['patient_id' => $patient->id, 'medications' => [['name' => 'Paracetamol']]])->assertOk();
        Http::assertSentCount(2);
    }

    public function test_rate_limited_and_sleeping_engine_map_to_stable_codes(): void
    {
        $doc = $this->user('doctor', 'busy');
        Doctor::create(['user_id' => $doc->id, 'registration_number' => 'B1', 'specialization' => 'ENT', 'is_active' => true]);
        $patient = Patient::create(['name' => 'Busy', 'mobile' => '+919999900002']);
        app(\App\Services\Ai\ConsentService::class)->record($patient, 'ai_assistance', true);
        Sanctum::actingAs($doc);
        $check = fn () => $this->postJson('/api/prescriptions/check', ['patient_id' => $patient->id, 'medications' => [['name' => 'Paracetamol']], 'diagnosis' => 'x']);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['engine.test/*' => Http::response(['error' => ['code' => 'llm_rate_limited', 'message' => 'busy']], 503)]);
        // Allergy rules still answer when the AI is busy; the model part reports the stable code.
        $r = $check();
        $this->assertContains($r->status(), [200, 503]);
        $this->assertSame(1, count(Http::recorded()), 'an engine error with its own code is never replayed');

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['engine.test/*' => Http::response(['error' => ['code' => 'llm_rate_limited', 'message' => 'busy']], 503)]);
        $e = null;
        try {
            app(\App\Services\AIGatewayService::class)->brief(['encounter_id' => 1]);
        } catch (\App\Exceptions\AiServiceException $e) {
        }
        $this->assertSame('llm_rate_limited', $e?->errorCode);
        $this->assertSame('The AI is busy on the free tier. Please try again in a minute.', $e?->getMessage());

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['engine.test/internal/v1/briefs' => Http::response(['error' => ['code' => 'llm_not_configured', 'message' => 'x']], 503)]);
        try {
            app(\App\Services\AIGatewayService::class)->brief(['encounter_id' => 1]);
        } catch (\App\Exceptions\AiServiceException $e) {
        }
        $this->assertSame('ai_not_configured', $e->errorCode);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => throw new ConnectionException('asleep'));
        try {
            app(\App\Services\AIGatewayService::class)->brief(['encounter_id' => 1]);
        } catch (\App\Exceptions\AiServiceException $e) {
        }
        $this->assertSame('ai_unreachable', $e->errorCode);
        $this->assertStringContainsString('waking up', $e->getMessage());
    }

    public function test_engine_timeout_allows_for_a_cold_start(): void
    {
        $this->assertGreaterThanOrEqual(120, (int) config('ai.timeouts.default'));
    }
}
