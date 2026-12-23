<?php

namespace App\Console\Commands;

use App\Models\Patient;
use App\Models\User;
use App\Services\AIGatewayService;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Wipe the public demo and reseed it. DEMO_MODE only: this deletes every patient record.
 *
 * Order: remove each patient's vectors in the engine (best effort; a sleeping engine must not block the
 * reset), wipe clinical tables, remove users that are not demo users or super admins, reseed.
 */
class DemoReset extends Command
{
    protected $signature = 'demo:reset {--force : Do not ask for confirmation}';

    protected $description = 'Wipe and reseed the synthetic demo data (DEMO_MODE only)';

    public const LAST_RESET_KEY = 'demo:last_reset';

    /** Child tables first. */
    private const TABLES = [
        'followups', 'outcomes', 'prescriptions', 'soap_notes', 'diagnoses', 'surgeries', 'symptoms', 'ai_briefs',
        'ai_analysis_log', 'reports', 'report_blobs', 'encounters', 'appointments', 'patient_consents', 'allergies',
        'patients', 'audit_logs', 'personal_access_tokens', 'sessions', 'failed_jobs',
    ];

    public function handle(AIGatewayService $ai): int
    {
        if (! config('demo.enabled')) {
            $this->error('demo:reset only runs with DEMO_MODE=true (it deletes every patient record).');

            return self::FAILURE;
        }

        if (! $this->option('force') && $this->input->isInteractive()
            && ! $this->confirm('This deletes every patient record and reseeds the demo. Continue?')) {
            return self::FAILURE;
        }

        $this->call('db:seed', ['--class' => \Database\Seeders\RolesAndPermissionsSeeder::class, '--force' => true]);

        $purged = 0;
        foreach (Patient::query()->pluck('id') as $patientId) {
            try {
                $ai->deletePatientVectors((int) $patientId);
                $purged++;
            } catch (\Throwable $e) {
                $this->warn("Could not remove vectors of patient {$patientId}: " . class_basename($e));
            }
        }

        DB::transaction(function () {
            foreach (self::TABLES as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->delete(); // query builder: also clears the append-only audit log
                }
            }
            // Analysis jobs for reports that no longer exist would just no-op; clear them anyway.
            if (Schema::hasTable('jobs')) {
                DB::table('jobs')->where('payload', 'like', '%AnalyzeReportJob%')->delete();
            }

            $keep = User::role('super_admin')->pluck('id')->merge(
                User::whereIn('email', array_values((array) config('demo.users')))->pluck('id')
            );
            $others = User::whereNotIn('id', $keep)->pluck('id');
            DB::table('doctors')->whereIn('user_id', $others)->delete();
            DB::table('model_has_roles')->where('model_type', User::class)->whereIn('model_id', $others)->delete();
            DB::table('users')->whereIn('id', $others)->delete();
        });

        $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
        Cache::forever(self::LAST_RESET_KEY, now()->toIso8601String());

        $this->info("Demo data reset. Vectors removed for {$purged} patient(s).");

        return self::SUCCESS;
    }
}
