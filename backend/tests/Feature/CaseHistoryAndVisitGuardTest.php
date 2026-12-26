<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Encounter;
use App\Models\Outcome;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\User;
use App\Services\Ai\ConsentService;
use App\Services\Clinical\CaseHistoryService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Previous visits and de-identified similar cases for the senior doctor, the one-open-visit-per-day
 * guard at the front desk, and one prescription draft per encounter. All data is fictional.
 */
class CaseHistoryAndVisitGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $seniorUser;
    private Doctor $senior;
    private Doctor $junior;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        [$this->seniorUser, $this->senior] = $this->doctor('s', 'senior', 'Dr Meera Senior');
        [, $this->junior] = $this->doctor('j', 'junior', 'Dr Kabir Junior');
    }

    private function user(UserRole $role, string $tag, ?string $name = null): User
    {
        $u = User::create([
            'name' => $name ?? ucfirst($role->value) . " {$tag}", 'email' => "{$role->value}{$tag}@medimind.test",
            'mobile' => '+9140' . random_int(100000, 999999), 'password' => bcrypt('a-strong-password'),
            'role' => $role->value, 'status' => 'active',
        ]);
        $u->assignRole($role->value);

        return $u;
    }

    private function doctor(string $tag, string $level, string $name): array
    {
        $u = $this->user(UserRole::Doctor, $tag, $name);

        return [$u, Doctor::create(['user_id' => $u->id, 'registration_number' => "REG{$tag}", 'specialization' => 'ENT', 'level' => $level, 'is_active' => true])];
    }

    private function patient(string $name, string $mobile, ?int $age = 34, string $gender = 'Female', bool $dataConsent = true): Patient
    {
        $p = Patient::create(['name' => $name, 'mobile' => $mobile, 'age' => $age, 'gender' => $gender]);
        app(ConsentService::class)->record($p, 'data_collection', $dataConsent);

        return $p;
    }

    /** A visit with its encounter and (optionally) a signed prescription. */
    private function visit(Patient $p, string $date, string $complaint, ?string $diagnosis, array $medicines = [], string $status = 'completed'): Encounter
    {
        $appt = Appointment::create([
            'patient_id' => $p->id, 'doctor_id' => $this->senior->id, 'appointment_date' => $date, 'appointment_time' => '10:00:00',
            'slot_token' => 1, 'type' => 'walk_in', 'status' => $status, 'triage_level' => 'amber', 'chief_complaint' => $complaint,
        ]);
        $enc = Encounter::create([
            'appointment_id' => $appt->id, 'patient_id' => $p->id, 'doctor_id' => $this->senior->id, 'encounter_date' => $date,
            'status' => $status === 'completed' ? 'completed' : 'in_progress', 'started_at' => now(),
            'completed_at' => $status === 'completed' ? now() : null,
        ]);
        if ($diagnosis !== null) {
            Prescription::create([
                'encounter_id' => $enc->id, 'patient_id' => $p->id, 'doctor_id' => $this->senior->id,
                'medicines' => array_map(fn ($n) => ['name' => $n, 'dosage' => '1', 'frequency' => 'BD', 'duration' => '5 days'], $medicines),
                'diagnosis' => $diagnosis, 'instructions' => 'Keep the ear dry', 'followup_date' => $status === 'completed' ? $date : null,
                'doctor_approved' => $status === 'completed', 'approved_at' => $status === 'completed' ? now() : null,
            ]);
        }

        return $enc;
    }

    // ---------------------------------------------------------------- previous visits

    public function test_previous_visits_lists_earlier_completed_visits_only_and_is_audited(): void
    {
        $asha = $this->patient('Asha Verma', '+919800000201');
        $old = $this->visit($asha, '2026-08-02', 'Blocked nose', 'Allergic rhinitis', ['Cetirizine 10mg']);
        $older = $this->visit($asha, '2026-05-10', 'Ear itching', 'Otomycosis', ['Clotrimazole ear drops']);
        $this->visit($asha, '2026-09-01', 'Cough', null, [], 'in_queue'); // not completed
        $current = $this->visit($asha, date('Y-m-d'), 'Right ear pain', null, [], 'in_consultation');
        $this->visit($this->patient('Ravi Kumar', '+919800000202'), '2026-08-03', 'Sore throat', 'Pharyngitis', ['Paracetamol']);

        Sanctum::actingAs($this->seniorUser);
        $res = $this->getJson("/api/encounters/{$current->id}/previous-visits")->assertOk();

        $res->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.encounter_id', $old->id)
            ->assertJsonPath('data.0.date', '2026-08-02')
            ->assertJsonPath('data.0.chief_complaint', 'Blocked nose')
            ->assertJsonPath('data.0.diagnosis', 'Allergic rhinitis')
            ->assertJsonPath('data.0.doctor_name', 'Dr Meera Senior')
            ->assertJsonPath('data.0.medicines', ['Cetirizine 10mg'])
            ->assertJsonPath('data.0.prescription_summary', 'Cetirizine 10mg')
            ->assertJsonPath('data.1.encounter_id', $older->id);

        $this->assertTrue(AuditLog::where('action', "VIEW api/encounters/{$current->id}/previous-visits")->where('resource_id', $current->id)->exists());
    }

    public function test_case_history_is_for_doctors_only(): void
    {
        $current = $this->visit($this->patient('Asha Verma', '+919800000201'), date('Y-m-d'), 'Ear pain', null, [], 'in_consultation');

        Sanctum::actingAs($this->user(UserRole::FrontDesk, 'desk'));
        $this->getJson("/api/encounters/{$current->id}/previous-visits")->assertForbidden();
        $this->getJson("/api/encounters/{$current->id}/similar-cases")->assertForbidden();

        Sanctum::actingAs($this->user(UserRole::ClinicAdmin, 'adm'));
        $this->getJson("/api/encounters/{$current->id}/similar-cases")->assertForbidden();
    }

    // ---------------------------------------------------------------- similar cases

    public function test_similar_cases_are_de_identified_consented_other_patients_best_match_first(): void
    {
        $asha = $this->patient('Asha Verma', '+919800000201');
        // Her own past case matches but must never appear: it is the same patient.
        $this->visit($asha, '2026-07-01', 'Ear discharge', 'Acute otitis externa', ['Ciprofloxacin ear drops']);
        $current = $this->visit($asha, date('Y-m-d'), 'Right ear pain and discharge for 5 days', null, [], 'in_consultation');

        $ravi = $this->patient('Ravi Kumar', '+919800000202', 47, 'Male');
        $exact = $this->visit($ravi, '2026-10-12', 'Left ear pain with discharge', 'Ear pain and discharge, otitis externa', ['Ciprofloxacin ear drops', 'Paracetamol 650mg']);
        Outcome::create(['encounter_id' => $exact->id, 'patient_id' => $ravi->id, 'treatment_worked' => 'improved']);

        $neha = $this->patient('Neha Joshi', '+919800000203', 29, 'Female');
        $this->visit($neha, '2026-09-05', 'Ear discharge after swimming', null); // no signed prescription: matched on the complaint

        $noConsent = $this->patient('Sunil Rao', '+919800000204', 55, 'Male', false);
        $this->visit($noConsent, '2026-10-01', 'Ear pain and discharge', 'Ear discharge', ['Ofloxacin ear drops']);

        $unrelated = $this->patient('Priya Nair', '+919800000205', 61, 'Female');
        $this->visit($unrelated, '2026-10-02', 'Chest pain', 'Musculoskeletal chest pain', ['Ibuprofen']); // shares only "pain"

        Sanctum::actingAs($this->seniorUser);
        $res = $this->getJson("/api/encounters/{$current->id}/similar-cases")->assertOk();
        $data = $res->json('data');

        $this->assertSame('chief_complaint', $data['query']['source']);
        $this->assertSame(['ear', 'pain', 'discharge'], $data['query']['terms']);

        $cases = $data['cases'];
        $this->assertCount(2, $cases);
        $this->assertSame([
            'age_band' => '40-49',
            'sex' => 'Male',
            'diagnosis' => 'Ear pain and discharge, otitis externa',
            'chief_complaint' => null,
            'matched_on' => 'diagnosis',
            'matched_terms' => ['ear', 'pain', 'discharge'],
            'medicines' => ['Ciprofloxacin ear drops', 'Paracetamol 650mg'],
            'follow_up_advised' => true,
            'outcome' => 'improved',
            'visit_month' => '2026-10',
        ], $cases[0]);
        $this->assertEquals(['age_band' => '20-29', 'matched_on' => 'chief_complaint', 'chief_complaint' => 'Ear discharge after swimming', 'medicines' => [], 'outcome' => null],
            array_intersect_key($cases[1], array_flip(['age_band', 'matched_on', 'chief_complaint', 'medicines', 'outcome'])));

        // Nothing that identifies another patient leaves the server.
        $body = $res->getContent();
        foreach (['Ravi', 'Kumar', 'Neha', 'Sunil', 'Priya', '+91980000020', 'MM-', '"patient_id"', '"id"', '"encounter_id"'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }

    public function test_similar_cases_prefer_the_current_diagnosis_and_are_empty_when_nothing_matches(): void
    {
        $asha = $this->patient('Asha Verma', '+919800000201');
        $current = $this->visit($asha, date('Y-m-d'), 'Ear pain', null, [], 'in_consultation');
        Prescription::create([
            'encounter_id' => $current->id, 'patient_id' => $asha->id, 'doctor_id' => $this->senior->id,
            'medicines' => [], 'diagnosis' => 'Otomycosis', 'doctor_approved' => false,
        ]);
        $this->visit($this->patient('Ravi Kumar', '+919800000202'), '2026-10-12', 'Ear pain', 'Acute otitis media', ['Amoxicillin']);

        Sanctum::actingAs($this->seniorUser);
        $this->getJson("/api/encounters/{$current->id}/similar-cases")->assertOk()
            ->assertJsonPath('data.query.source', 'diagnosis')
            ->assertJsonPath('data.query.terms', ['otomycosis'])
            ->assertJsonCount(0, 'data.cases');
    }

    public function test_keywords_are_normalised(): void
    {
        $k = app(CaseHistoryService::class);
        $this->assertSame(['otitis', 'media'], $k->keywords('Acute Otitis Media (left)'));
        $this->assertSame(['ear', 'infection'], $k->keywords('Ear infections, bilateral, 3 days'));
        $this->assertSame([], $k->keywords(null));
    }

    // ---------------------------------------------------------------- one open visit per day

    public function test_a_second_open_visit_on_the_same_day_is_refused_with_its_token(): void
    {
        $asha = $this->patient('Asha Verma', '+919800000201');
        Sanctum::actingAs($this->user(UserRole::FrontDesk, 'desk'));
        $payload = ['patient_id' => $asha->id, 'appointment_date' => date('Y-m-d'), 'appointment_time' => '10:00', 'type' => 'walk_in', 'chief_complaint' => 'Ear pain'];

        $first = $this->postJson('/api/appointments', $payload)->assertCreated()->json('data');

        $this->postJson('/api/appointments', $payload)->assertStatus(409)
            ->assertJsonPath('code', 'visit_already_open')
            ->assertJsonPath('data.appointment_id', $first['id'])
            ->assertJsonPath('data.slot_token', $first['slot_token'])
            ->assertJsonPath('message', "This patient is already in the queue for " . date('Y-m-d') . " (token #{$first['slot_token']}). Open that visit instead of adding another.");
        $this->assertSame(1, Appointment::where('patient_id', $asha->id)->count());

        // Once that visit is closed, the patient may be queued again the same day.
        Appointment::find($first['id'])->update(['status' => 'cancelled']);
        $this->postJson('/api/appointments', $payload)->assertCreated();

        // The history row carries the token, which the reception profile shows.
        $tokens = collect($this->getJson('/api/appointments/history?from=' . date('Y-m-d') . '&to=' . date('Y-m-d'))->assertOk()->json('data'))
            ->pluck('slot_token')->sort()->values()->all();
        $this->assertSame([1, 2], $tokens);
    }

    // ---------------------------------------------------------------- one draft per encounter

    public function test_repeated_draft_saves_update_one_prescription(): void
    {
        $asha = $this->patient('Asha Verma', '+919800000201');
        $current = $this->visit($asha, date('Y-m-d'), 'Ear pain', null, [], 'in_consultation');
        Sanctum::actingAs($this->seniorUser);

        $one = $this->postJson('/api/prescriptions', [
            'encounter_id' => $current->id,
            'medicines' => [['name' => 'Paracetamol', 'dosage' => '650mg', 'frequency' => 'TDS', 'duration' => '3 days']],
        ])->assertOk()->json('data.id');
        $two = $this->postJson('/api/prescriptions', [
            'encounter_id' => $current->id,
            'medicines' => [
                ['name' => 'Paracetamol', 'dosage' => '650mg', 'frequency' => 'TDS', 'duration' => '3 days'],
                ['name' => 'Ciprofloxacin ear drops', 'dosage' => '3 drops', 'frequency' => 'BD', 'duration' => '7 days'],
            ],
        ])->assertOk()->json('data.id');

        $this->assertSame($one, $two);
        $this->assertSame(1, Prescription::where('encounter_id', $current->id)->count());
        $this->assertCount(2, Prescription::find($one)->medicines);
    }
}
