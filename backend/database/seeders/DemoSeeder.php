<?php

namespace Database\Seeders;

use App\Models\Allergy;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Encounter;
use App\Models\Followup;
use App\Models\Outcome;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\SoapNote;
use App\Models\Symptom;
use App\Models\User;
use App\Services\Ai\ConsentService;
use App\Services\ReportService;
use App\Services\Reports\ReportFileInspector;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic data for the public demo (DEMO_MODE=true only). Idempotent: does nothing if the demo
 * patients already exist (php artisan demo:reset wipes and reseeds).
 *
 * Every person here is invented. The only clinical text written here is the record of the one finished
 * visit and one junior doctor's handoff summary, typed as a doctor would type them; neither is AI output
 * and neither is stored in AI tables. No AI brief,
 * summary or suggestion is pre-generated: visitors trigger those live. The three sample reports are queued
 * for analysis like a real upload.
 */
class DemoSeeder extends Seeder
{
    public const MARKER_PATIENT = 'Rohan Kulkarni';

    public function run(): void
    {
        if (! config('demo.enabled')) {
            throw new RuntimeException('DemoSeeder only runs with DEMO_MODE=true.');
        }

        $this->call(RolesAndPermissionsSeeder::class);

        if (Patient::count() > 0 && User::where('email', config('demo.users.senior'))->exists()) {
            $this->command?->info('Demo data already present; nothing to do (use php artisan demo:reset).');

            return;
        }

        DB::transaction(function () {
            $users = $this->users();
            $this->clinicalData($users);
        });
    }

    /** @return array{reception: User, junior: Doctor, senior: Doctor, admin: User} */
    private function users(): array
    {
        $make = function (string $key, string $name, string $role, string $mobile): User {
            $user = User::firstOrNew(['email' => config("demo.users.{$key}")]);
            $user->fill([
                'name' => $name,
                'mobile' => $mobile,
                // Random and never shown: demo sign-in goes through POST /api/auth/demo-login only.
                'password' => Hash::make(Str::random(48)),
                'role' => $role,
                'status' => 'active',
            ]);
            $user->email_verified_at = now();
            $user->save();
            $user->syncRoles([$role]);

            return $user;
        };

        $reception = $make('reception', 'Asha Menon', 'front_desk', '+919000000101');
        $juniorUser = $make('junior', 'Dr. Kabir Rao', 'doctor', '+919000000102');
        $seniorUser = $make('senior', 'Dr. Meera Iyer', 'doctor', '+919000000103');
        $admin = $make('admin', 'Clinic Admin', 'clinic_admin', '+919000000104');

        $junior = Doctor::updateOrCreate(['user_id' => $juniorUser->id], [
            'registration_number' => 'DEMO-JR-001', 'specialization' => 'General ENT intake', 'level' => 'junior',
            'qualification' => 'MBBS', 'experience_years' => 2, 'consultation_fee' => 300, 'is_active' => true,
        ]);
        $senior = Doctor::updateOrCreate(['user_id' => $seniorUser->id], [
            'registration_number' => 'DEMO-SR-001', 'specialization' => 'Senior ENT surgeon', 'level' => 'senior',
            'qualification' => 'MBBS, MS (ENT)', 'experience_years' => 14, 'consultation_fee' => 800, 'is_active' => true,
        ]);

        return compact('reception', 'junior', 'senior', 'admin');
    }

    private function clinicalData(array $u): void
    {
        $today = Carbon::today()->toDateString();
        $consents = app(ConsentService::class);

        $patient = function (array $data, bool $aiConsent, array $allergies = []) use ($consents): Patient {
            $p = Patient::create($data + ['is_active' => true]);
            $consents->record($p, 'data_collection', true);
            $consents->record($p, ConsentService::AI, $aiConsent);
            foreach ($allergies as [$allergen, $reaction, $severity]) {
                Allergy::create(['patient_id' => $p->id, 'allergen' => $allergen, 'reaction' => $reaction, 'severity' => $severity]);
            }

            return $p;
        };

        $token = 0;
        $appointment = function (Patient $p, Doctor $doctor, string $status, string $time, string $complaint, string $triage = 'green') use ($u, $today, &$token): Appointment {
            $a = Appointment::create([
                'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'appointment_date' => $today,
                'appointment_time' => $time, 'slot_token' => ++$token, 'type' => 'regular', 'status' => $status,
                'triage_level' => $triage, 'chief_complaint' => $complaint, 'booked_by' => $u['reception']->id,
            ]);
            // Checked in at the desk a while before the consultations below started (30 minutes ago),
            // so today's wait time in the admin analytics is a real figure from the demo data.
            $a->created_at = now()->subMinutes(30 + 4 * $token);
            $a->save();

            return $a;
        };

        $encounter = fn (Appointment $a, Doctor $doctor, string $status = 'in_progress') => Encounter::create([
            'appointment_id' => $a->id, 'patient_id' => $a->patient_id, 'doctor_id' => $doctor->id,
            'encounter_date' => $today, 'status' => $status, 'started_at' => now()->subMinutes(30),
        ]);

        // ---------------------------------------------------------------- patients (all fictional)
        $rohan = $patient(['name' => self::MARKER_PATIENT, 'age' => 34, 'gender' => 'Male', 'mobile' => '+919000001001',
            'medical_history' => ['Seasonal allergic rhinitis'], 'current_medications' => ['Cetirizine 10 mg as needed']],
            true, [['Penicillin', 'Hives and lip swelling', 'severe']]);
        $kavya = $patient(['name' => 'Kavya Nair', 'age' => 52, 'gender' => 'Female', 'mobile' => '+919000001002',
            'medical_history' => ['Type 2 diabetes'], 'current_medications' => ['Metformin 500 mg twice daily']], true);
        $arjun = $patient(['name' => 'Arjun Mehta', 'age' => 28, 'gender' => 'Male', 'mobile' => '+919000001003'], true);
        $sneha = $patient(['name' => 'Sneha Pillai', 'age' => 41, 'gender' => 'Female', 'mobile' => '+919000001004',
            'medical_history' => ['Hypothyroidism'], 'current_medications' => ['Levothyroxine 50 mcg']], true,
            [['Sulfa drugs', 'Rash', 'moderate']]);
        $imran = $patient(['name' => 'Imran Sheikh', 'age' => 60, 'gender' => 'Male', 'mobile' => '+919000001005',
            'medical_history' => ['Hypertension', 'Ex-smoker'], 'current_medications' => ['Amlodipine 5 mg']], true);
        // No AI consent: shows the consent gate (AI features stay locked, nothing is sent to the engine).
        $meenakshi = $patient(['name' => 'Meenakshi Rao', 'age' => 23, 'gender' => 'Female', 'mobile' => '+919000001006'], false);
        $dev = $patient(['name' => 'Dev Malhotra', 'age' => 9, 'gender' => 'Male', 'mobile' => '+919000001007'], true);
        // Registered, no visit yet: reception can book one.
        $patient(['name' => 'Farah Qureshi', 'age' => 37, 'gender' => 'Female', 'mobile' => '+919000001008'], true,
            [['Penicillin', 'Rash', 'moderate']]);

        // -------------------------------------------------- 2 waiting at reception (booked)
        $appointment($arjun, $u['junior'], 'booked', '10:30:00', 'Sore throat and painful swallowing for 3 days');
        $appointment($sneha, $u['junior'], 'booked', '10:45:00', 'Blocked nose and facial pain for 2 weeks', 'amber');

        // ------------------------------------ 2 checked in, waiting for junior intake (no notes yet)
        $a = $appointment($imran, $u['junior'], 'in_consultation', '10:00:00', 'Hoarse voice for 4 weeks', 'amber');
        $encounter($a, $u['junior']);
        $a = $appointment($meenakshi, $u['junior'], 'in_consultation', '10:15:00', 'Recurrent nosebleeds from the left side');
        $encounter($a, $u['junior']);

        // ----------------------- 2 handed off to the senior doctor (intake typed by the junior doctor)
        $a = $appointment($rohan, $u['senior'], 'in_queue', '09:15:00', 'Right ear pain and discharge for 5 days', 'amber');
        $e = $encounter($a, $u['senior']);
        $this->intake($e, $rohan, ['bp' => '124/80', 'hr' => 92, 'temp' => 100.4, 'spo2' => 98], [
            ['Is there discharge from the ear?', 'Yes, yellowish discharge from the right ear since yesterday'],
            ['Any swelling or tenderness behind the ear?', 'No'],
            ['Any change in hearing?', 'Right ear feels blocked'],
            ['Any dizziness or facial weakness?', 'No'],
        ], [
            // Intake summary as the junior doctor wrote it at handoff (typed, not AI output).
            'subjective' => '34-year-old man with right ear pain for 5 days, now with yellowish discharge from the right ear since yesterday and a blocked feeling in that ear.',
            'timeline' => 'Right ear pain began 5 days ago and has slowly worsened. Yellowish discharge started yesterday; since then the ear has felt blocked.',
            'symptoms' => ['Right ear pain for 5 days', 'Yellowish discharge from the right ear since yesterday', 'Right ear feels blocked', 'Temperature 100.4 °F at triage'],
            'negatives' => ['No swelling or tenderness behind the ear', 'No dizziness', 'No facial weakness'],
            'clinical_notes' => 'HR 92, BP 124/80, SpO2 98% at triage. Ear not examined with an otoscope yet; please examine the canal and drum.',
            'risk_level' => 'medium',
            'red_flags' => [],
        ]);
        $this->report($rohan, $e, 'blood_test', 'cbc-report.pdf', $u['reception']);
        $this->report($rohan, $e, 'blood_test', 'lab-photo.jpg', $u['reception']);

        $a = $appointment($kavya, $u['senior'], 'in_queue', '09:30:00', 'Reduced hearing in the right ear for 3 months');
        $e = $encounter($a, $u['senior']);
        $this->intake($e, $kavya, ['bp' => '132/84', 'hr' => 78, 'temp' => 98.4, 'spo2' => 99], [
            ['Was the hearing loss sudden or gradual?', 'Gradual over about three months'],
            ['Any ringing in the ears?', 'Occasional ringing in the right ear'],
            ['Any ear pain or discharge?', 'No'],
        ]);
        $this->report($kavya, $e, 'audiogram', 'audiogram-scan.png', $u['reception']);

        // -------------------- earlier closed visits (doctor-typed records): Rohan's own past visit for
        // "Previous consultation records", and another patient's closed ear case for "Similar past cases".
        $this->pastVisit($rohan, $u['senior'], Carbon::today()->subMonths(4), 'Sneezing and blocked nose for a week',
            'Seasonal allergic rhinitis', [['Cetirizine 10 mg', '1 tablet', 'Once daily at night', '10 days', '']]);
        $past = $this->pastVisit($imran, $u['senior'], Carbon::today()->subMonths(2), 'Left ear pain and discharge for 4 days',
            'Acute otitis externa with ear discharge, left ear',
            [['Ciprofloxacin 0.3% ear drops', '3 drops', 'Twice daily', '7 days', 'Keep the ear dry'], ['Paracetamol 500 mg', '1 tablet', 'Every 6 hours if needed', '3 days', '']]);
        Outcome::create(['encounter_id' => $past->id, 'patient_id' => $imran->id, 'treatment_worked' => 'improved', 'ai_outcome_label' => 'normal']);

        // ------------------------------- 1 finished visit (record written by the doctor, not by AI)
        $a = $appointment($dev, $u['senior'], 'completed', '09:00:00', 'Left ear ache for 2 days');
        $a->update(['completed_at' => now()->subHour()]);
        $e = $encounter($a, $u['senior'], 'completed');
        $e->update(['completed_at' => now()->subHour()]);
        $this->intake($e, $dev, ['bp' => null, 'hr' => 96, 'temp' => 99.1, 'spo2' => 99], [
            ['Any discharge from the ear?', 'No'],
            ['Recent cold or blocked nose?', 'Yes, a cold last week'],
        ]);
        $note = SoapNote::create([
            'encounter_id' => $e->id, 'patient_id' => $dev->id, 'doctor_id' => $u['senior']->id,
            'subjective' => 'Nine-year-old with left ear ache for two days after a cold last week. No discharge. Sleeping poorly.',
            'objective' => 'Afebrile at review. Left tympanic membrane dull and mildly bulging, no perforation. Right ear normal.',
            'assessment' => 'Left acute otitis media, uncomplicated.',
            'plan' => 'Analgesia and watchful waiting for 48 hours. Return earlier if fever, discharge or worsening pain. Review in one week.',
            'is_ai_generated' => false, 'doctor_signed' => true, 'signed_at' => now()->subHour(),
        ]);
        $e->update(['soap_note_id' => $note->id]);
        Prescription::create([
            'encounter_id' => $e->id, 'patient_id' => $dev->id, 'doctor_id' => $u['senior']->id,
            'medicines' => [
                ['name' => 'Paracetamol syrup 250 mg/5 ml', 'dosage' => '7.5 ml', 'frequency' => 'Every 6 hours if needed', 'duration' => '3 days', 'instructions' => 'Not more than 4 doses a day'],
            ],
            'diagnosis' => 'Left acute otitis media', 'instructions' => 'Keep the ear dry.',
            'followup_date' => Carbon::today()->addDays(7)->toDateString(),
            'is_ai_drafted' => false, 'doctor_approved' => true, 'approved_at' => now()->subHour(),
        ]);
        Followup::create([
            'encounter_id' => $e->id, 'patient_id' => $dev->id, 'doctor_id' => $u['senior']->id,
            'scheduled_date' => Carbon::today()->addDays(7)->toDateString(), 'status' => 'pending', 'medium' => 'whatsapp',
        ]);
    }

    /** A completed visit on an earlier day with its signed prescription, as the doctor recorded it. */
    private function pastVisit(Patient $p, Doctor $doctor, Carbon $day, string $complaint, string $diagnosis, array $medicines): Encounter
    {
        $at = $day->copy()->setTime(10, 30);
        $a = Appointment::create([
            'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'appointment_date' => $day->toDateString(),
            'appointment_time' => '10:00:00', 'slot_token' => 1, 'type' => 'regular', 'status' => 'completed',
            'triage_level' => 'green', 'chief_complaint' => $complaint, 'completed_at' => $at,
        ]);
        $a->created_at = $day->copy()->setTime(10, 0);
        $a->save();
        $e = Encounter::create([
            'appointment_id' => $a->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id, 'encounter_date' => $day->toDateString(),
            'status' => 'completed', 'started_at' => $day->copy()->setTime(10, 12), 'completed_at' => $at,
        ]);
        Prescription::create([
            'encounter_id' => $e->id, 'patient_id' => $p->id, 'doctor_id' => $doctor->id,
            'medicines' => array_map(fn ($m) => array_combine(['name', 'dosage', 'frequency', 'duration', 'instructions'], $m), $medicines),
            'diagnosis' => $diagnosis, 'instructions' => 'Return if symptoms worsen.',
            'followup_date' => $day->copy()->addDays(7)->toDateString(),
            'is_ai_drafted' => false, 'doctor_approved' => true, 'approved_at' => $at,
        ]);

        return $e;
    }

    /** @param array|null $summary the junior doctor's handoff summary, typed (never AI output) */
    private function intake(Encounter $e, Patient $p, array $vitals, array $qa, ?array $summary = null): void
    {
        Symptom::create([
            'encounter_id' => $e->id, 'patient_id' => $p->id, 'collected_via' => 'form',
            'symptoms' => [
                'vitals' => array_filter($vitals, fn ($v) => $v !== null),
                'questions' => array_map(fn ($q) => ['text' => $q[0], 'answer' => $q[1], 'status' => 'accepted', 'category' => 'History'], $qa),
                'summary' => $summary, // typed handoff summary where given; no AI summary is pre-generated
            ],
            'red_flags' => [],
            'transcription' => '',
            'ai_processed' => false,
        ]);
    }

    private function report(Patient $p, Encounter $e, string $type, string $file, User $by): void
    {
        $bytes = file_get_contents(database_path("seeders/files/{$file}"));
        $checked = app(ReportFileInspector::class)->inspect($bytes);
        app(ReportService::class)->createFromBytes($bytes, $checked, $file, [
            'patient_id' => $p->id, 'encounter_id' => $e->id, 'report_type' => $type,
        ], $by->id);
    }
}
