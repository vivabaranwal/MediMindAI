<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Encounter;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The whole clinic path, end to end through the public API, with the AI engine faked at the HTTP
 * boundary using its real response contract (medimind-ai-engine/app/schemas):
 *
 * reception registers + books -> checks in -> junior intake (questions, answers, summary with a red flag)
 * -> handoff to the senior -> brief (POST generates, GET returns) -> grounded chat -> SOAP generate, edit,
 * sign -> prescription: penicillin blocked by the allergy rule, allowed only with an explicit override,
 * approved -> follow-up -> visit completed -> admin sees analytics and the audit trail.
 * Plus: a patient without consent gets ai_consent_required and nothing reaches the engine.
 */
class FullClinicWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'workflow-test-secret-0123456789';

    private User $reception;
    private User $juniorUser;
    private User $seniorUser;
    private User $admin;
    private Doctor $junior;
    private Doctor $senior;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['services.fastapi.secret' => self::SECRET, 'services.fastapi.url' => 'http://engine.test']);

        $this->reception = $this->staff('front_desk', 'reception@clinic.test');
        $this->juniorUser = $this->staff('doctor', 'junior@clinic.test');
        $this->seniorUser = $this->staff('doctor', 'senior@clinic.test');
        $this->admin = $this->staff('clinic_admin', 'admin@clinic.test');
        $this->junior = Doctor::create(['user_id' => $this->juniorUser->id, 'registration_number' => 'J-1', 'specialization' => 'ENT', 'level' => 'junior', 'is_active' => true]);
        $this->senior = Doctor::create(['user_id' => $this->seniorUser->id, 'registration_number' => 'S-1', 'specialization' => 'ENT', 'level' => 'senior', 'is_active' => true]);

        Http::fake([
            'engine.test/internal/v1/intake/questions' => Http::response([
                'questions' => [
                    ['text' => 'Is there any discharge from the ear?', 'category' => 'Symptom Details'],
                    ['text' => 'Any swelling or tenderness behind the ear?', 'category' => 'Red Flags'],
                ],
                'disclaimer' => 'AI-generated content for clinician review only.', 'meta' => $this->meta(),
            ]),
            'engine.test/internal/v1/intake/summary' => Http::response([
                'subjective' => 'Adult with five days of right ear pain and discharge.', 'timeline' => '5 days, worsening',
                'symptoms' => ['ear pain', 'ear discharge', 'swelling behind the ear'], 'negatives' => ['no facial weakness'],
                'clinical_notes' => 'Possible complicated otitis media.', 'risk_level' => 'high', 'risk_floor_applied' => true,
                'red_flags' => ['mastoid tenderness or swelling'], 'disclaimer' => 'AI-generated', 'meta' => $this->meta(),
            ]),
            'engine.test/internal/v1/briefs' => Http::response([
                'brief' => 'Five days of right otalgia with discharge and post-auricular swelling.', 'risk_level' => 'high',
                'risk_rationale' => 'Post-auricular swelling raises concern for mastoid involvement.', 'risk_floor_applied' => false,
                'red_flags' => ['mastoid tenderness or swelling'], 'suggested_questions' => ['Any headache or neck stiffness?'],
                'disclaimer' => 'AI-generated', 'meta' => $this->meta(),
            ]),
            'engine.test/internal/v1/chat' => Http::response([
                'answer' => 'The patient is allergic to penicillin (hives).',
                'citations' => [['source_id' => 'chart', 'label' => 'Patient chart', 'snippet' => 'Allergies: Penicillin (reaction: hives)']],
                'insufficient_information' => false, 'disclaimer' => 'AI-generated', 'meta' => $this->meta(),
            ]),
            'engine.test/internal/v1/soap' => Http::response([
                'subjective' => 'Five days of right ear pain with discharge.', 'objective' => 'Physical examination not documented.',
                'assessment' => 'Findings may suggest acute otitis media; mastoid involvement to be excluded.',
                'plan' => 'Consider examination, analgesia and review.', 'disclaimer' => 'AI-generated', 'meta' => $this->meta(),
            ]),
            'engine.test/internal/v1/prescriptions/check' => Http::response(['alerts' => [], 'disclaimer' => 'x', 'meta' => $this->meta()]),
        ]);
    }

    public function test_the_whole_clinic_workflow(): void
    {
        // ------------------------------------------------ 1. reception: register + book + check in
        Sanctum::actingAs($this->reception);
        $patientId = $this->postJson('/api/patients', [
            'name' => 'Test Patient One', 'age' => 41, 'gender' => 'Male', 'mobile' => '+919111100001',
            'address' => '12 Example Street', 'allergies' => [['allergen' => 'Penicillin', 'reaction' => 'hives', 'severity' => 'severe']],
            'data_consent' => true, 'ai_consent' => true,
        ])->assertCreated()->json('data.id');

        $appointmentId = $this->postJson('/api/appointments', [
            'patient_id' => $patientId, 'appointment_date' => now()->toDateString(), 'appointment_time' => '10:30',
            'chief_complaint' => 'Right ear pain and discharge for 5 days',
        ])->assertCreated()->assertJsonPath('data.doctor_id', $this->junior->id)->json('data.id');

        $this->patchJson("/api/appointments/{$appointmentId}/status", ['status' => 'in_consultation'])->assertOk();
        $encounterId = Encounter::where('appointment_id', $appointmentId)->value('id');
        $this->assertNotNull($encounterId, 'checking in opens the encounter');

        // ------------------------------------------------ 2. junior: AI intake, summary, handoff
        Sanctum::actingAs($this->juniorUser);
        $this->getJson('/api/appointments/queue?doctor_id=' . $this->junior->id)->assertOk()->assertJsonPath('data.0.id', $appointmentId);

        $questions = $this->postJson("/api/appointments/{$appointmentId}/intake/questions", [
            'chief_complaint' => 'Right ear pain and discharge for 5 days', 'vitals' => ['temp' => 100.8, 'hr' => 96],
        ])->assertOk()->assertJsonPath('data.disclaimer', 'AI-generated content for clinician review only.')->json('data.questions');
        $this->assertCount(2, $questions);

        $qa = [
            ['question' => $questions[0]['text'], 'answer' => 'Yes, yellow discharge'],
            ['question' => $questions[1]['text'], 'answer' => 'Yes, swelling behind the right ear'],
        ];
        $summary = $this->postJson("/api/appointments/{$appointmentId}/intake/summary", [
            'chief_complaint' => 'Right ear pain and discharge for 5 days', 'qa' => $qa,
        ])->assertOk()->json('data');
        $this->assertSame('high', $summary['risk_level']);
        $this->assertSame(['mastoid tenderness or swelling'], $summary['red_flags']);

        $this->postJson("/api/appointments/{$appointmentId}/assessment", [
            'triage_level' => 'red', 'doctor_id' => $this->senior->id, 'chief_complaint' => 'Right ear pain and discharge for 5 days',
            'vitals' => ['bp' => '128/82', 'hr' => 96, 'temp' => '100.8', 'spo2' => 98],
            'symptoms' => array_map(fn ($q) => ['text' => $q['question'], 'answer' => $q['answer'], 'status' => 'accepted'], $qa),
            'summary' => $summary,
        ])->assertOk()->assertJsonPath('data.doctor_id', $this->senior->id);

        // ------------------------------------------------ 3. senior: brief, chat, SOAP, prescription
        Sanctum::actingAs($this->seniorUser);
        $this->getJson("/api/ai/briefs/{$encounterId}")->assertNotFound()->assertJsonPath('code', 'brief_not_generated');
        $this->postJson("/api/ai/briefs/{$encounterId}/regenerate")->assertOk()->assertJsonPath('data.risk_level', 'high');
        $this->getJson("/api/ai/briefs/{$encounterId}")->assertOk()
            ->assertJsonPath('data.brief_text', 'Five days of right otalgia with discharge and post-auricular swelling.');

        $this->postJson("/api/encounters/{$encounterId}/chat", ['query' => 'Does the patient have any drug allergy?'])
            ->assertOk()->assertJsonPath('data.citations.0.source_id', 'chart');

        $this->postJson("/api/encounters/{$encounterId}/soap/generate")->assertOk()->assertJsonPath('data.is_ai_generated', true);
        $this->putJson("/api/encounters/{$encounterId}/soap", [
            'subjective' => 'Five days of right ear pain with discharge.',
            'objective' => 'Right TM bulging; tender post-auricular swelling.',
            'assessment' => 'Right acute otitis media, rule out mastoiditis.',
            'plan' => 'CT temporal bone if no improvement; analgesia; review in 48 h.',
        ])->assertOk();
        $this->postJson("/api/encounters/{$encounterId}/sign")->assertOk();
        $this->getJson("/api/encounters/{$encounterId}/soap")->assertOk()->assertJsonPath('data.doctor_signed', true);

        // The allergy rule flags penicillin-class drugs whatever the AI says.
        $this->postJson('/api/prescriptions/check', [
            'patient_id' => $patientId, 'medications' => [['name' => 'Amoxicillin-Clavulanate 625 mg']],
        ])->assertOk()->assertJsonPath('data.alerts.0.severity', 'critical');

        $rxId = $this->postJson('/api/prescriptions', [
            'encounter_id' => $encounterId, 'diagnosis' => 'Right acute otitis media',
            'medicines' => [['name' => 'Amoxicillin-Clavulanate 625 mg', 'dosage' => '1 tab', 'frequency' => 'BD', 'duration' => '7 days']],
        ])->assertOk()->json('data.id');

        $this->postJson("/api/prescriptions/{$rxId}/approve")
            ->assertStatus(422)->assertJsonPath('code', 'critical_allergy_alert'); // blocked
        $this->postJson("/api/prescriptions/{$rxId}/approve", ['acknowledge_critical' => true])
            ->assertOk()->assertJsonPath('data.doctor_approved', true); // explicit override, then approved

        // ------------------------------------------------ 4. follow-up, 5. visit completed
        $this->postJson('/api/followups', [
            'encounter_id' => $encounterId, 'patient_id' => $patientId,
            'scheduled_date' => now()->addDays(7)->toDateString(), 'medium' => 'whatsapp',
        ])->assertCreated();
        $this->postJson("/api/encounters/{$encounterId}/complete")->assertOk();
        $this->assertSame('completed', Encounter::find($encounterId)->status);
        $this->assertDatabaseHas('appointments', ['id' => $appointmentId, 'status' => 'completed']);

        // ------------------------------------------------ 6. admin: analytics + audit trail
        Sanctum::actingAs($this->admin);
        $overview = $this->getJson('/api/admin/overview')->assertOk()->json('data');
        $this->assertSame(1, $overview['patients']);
        $this->assertSame(1, $overview['appointments_today']);
        $this->getJson('/api/analytics/clinic')->assertOk()->assertJsonPath('success', true);

        $actions = collect($this->getJson('/api/admin/audit-logs?per_page=100')->assertOk()->json('data'))->pluck('action');
        foreach ([
            'POST api/patients', 'POST api/appointments', "POST api/appointments/{$appointmentId}/intake/questions",
            "POST api/appointments/{$appointmentId}/assessment", "POST api/ai/briefs/{$encounterId}/regenerate",
            "VIEW api/ai/briefs/{$encounterId}", "POST api/encounters/{$encounterId}/sign",
            "POST api/prescriptions/{$rxId}/approve", 'POST api/followups', "POST api/encounters/{$encounterId}/complete",
        ] as $expected) {
            $this->assertContains($expected, $actions, "audit trail is missing: {$expected}");
        }
        $this->assertSame([], array_values(array_filter(
            AuditLog::pluck('new_values')->flatten()->all(),
            fn ($v) => in_array($v, ['Test Patient One', 'Penicillin'], true)
        )), 'the audit trail stores field names, never values');

        // The engine never received the patient's name, mobile or address.
        Http::assertNotSent(fn (Request $r) => str_contains($r->body(), 'Test Patient One')
            || str_contains($r->body(), '9111100001') || str_contains($r->body(), 'Example Street'));
        // Every engine call carried the shared secret.
        Http::assertSent(fn (Request $r) => $r->header('X-Internal-Secret') === [self::SECRET]);
    }

    public function test_a_patient_without_consent_gets_ai_consent_required_and_nothing_reaches_the_engine(): void
    {
        Sanctum::actingAs($this->reception);
        $patientId = $this->postJson('/api/patients', [
            'name' => 'No Consent Patient', 'mobile' => '+919111100002', 'ai_consent' => false,
        ])->assertCreated()->json('data.id');
        $appointmentId = $this->postJson('/api/appointments', [
            'patient_id' => $patientId, 'appointment_date' => now()->toDateString(), 'appointment_time' => '11:00',
            'chief_complaint' => 'Nosebleeds',
        ])->assertCreated()->json('data.id');
        $this->patchJson("/api/appointments/{$appointmentId}/status", ['status' => 'in_consultation'])->assertOk();
        $encounterId = Encounter::where('appointment_id', $appointmentId)->value('id');

        Sanctum::actingAs($this->juniorUser);
        $this->postJson("/api/appointments/{$appointmentId}/intake/questions", ['chief_complaint' => 'Nosebleeds'])
            ->assertStatus(403)->assertJsonPath('code', 'ai_consent_required');
        Sanctum::actingAs($this->seniorUser);
        $this->postJson("/api/ai/briefs/{$encounterId}/regenerate")->assertStatus(403)->assertJsonPath('code', 'ai_consent_required');
        $this->postJson("/api/encounters/{$encounterId}/chat", ['query' => 'Allergies?'])->assertStatus(403);

        Http::assertNothingSent();
    }

    private function staff(string $role, string $email): User
    {
        $u = User::create([
            'name' => ucfirst($role) . ' User', 'email' => $email, 'mobile' => '+91' . random_int(7000000000, 7999999999),
            'password' => bcrypt('a-strong-password'), 'role' => $role, 'status' => 'active',
        ]);
        $u->assignRole($role);

        return $u;
    }

    private function meta(): array
    {
        return ['model' => 'gemini-3.5-flash-lite', 'input_tokens' => 120, 'output_tokens' => 60, 'latency_ms' => 900, 'prompt_version' => 'test'];
    }
}
