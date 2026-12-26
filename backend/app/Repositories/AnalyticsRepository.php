<?php

namespace App\Repositories;

use App\Models\Appointment;
use App\Models\Encounter;
use App\Models\Outcome;
use App\Repositories\Contracts\AnalyticsRepositoryInterface;
use Carbon\Carbon;

class AnalyticsRepository implements AnalyticsRepositoryInterface
{
    public function getCompletedEncountersCount(int $doctorId): int
    {
        return Encounter::where('doctor_id', $doctorId)
            ->where('status', 'completed')
            ->count();
    }

    public function getAverageEncounterDuration(int $doctorId): float
    {
        $encounters = Encounter::where('doctor_id', $doctorId)
            ->where('status', 'completed')
            ->whereNotNull('started_at')
            ->whereNotNull('completed_at')
            ->get();

        if ($encounters->isEmpty()) {
            return 0.0;
        }

        $totalSeconds = 0;
        foreach ($encounters as $encounter) {
            $totalSeconds += abs($encounter->completed_at->diffInSeconds($encounter->started_at));
        }

        return $totalSeconds / $encounters->count();
    }

    public function getAppointmentsCountByDate(string $date): int
    {
        return Appointment::whereDate('appointment_date', $date)->count();
    }

    public function getNoShowCountByDate(string $date): int
    {
        return Appointment::whereDate('appointment_date', $date)
            ->where('status', 'no_show')
            ->count();
    }

    /**
     * Average wait, in seconds, from check-in (the moment the visit was queued at the front desk)
     * to consultation start, over the date's encounters that have started. Null when none have.
     *
     * The appointment's own date/time fields are the clinic's wall-clock time as typed at the desk,
     * not a UTC instant, so they are not used here; both timestamps below are stored in UTC.
     */
    public function getAverageWaitingTimeByDate(string $date): ?float
    {
        $encounters = Encounter::whereDate('encounter_date', $date)
            ->whereNotNull('started_at')
            ->whereHas('appointment')
            ->with('appointment')
            ->get();

        $waits = $encounters
            ->map(function (Encounter $e) {
                $checkIn = $e->appointment?->created_at;

                return $checkIn && $e->started_at->greaterThanOrEqualTo($checkIn)
                    ? $checkIn->diffInSeconds($e->started_at, true)
                    : null;
            })
            ->filter(fn ($s) => $s !== null);

        return $waits->isEmpty() ? null : (float) $waits->avg();
    }

    public function getCompletedEncountersTotal(): int
    {
        return Encounter::where('status', 'completed')->count();
    }

    public function getOutcomeSummary(): array
    {
        $total = Outcome::count();
        $improved = Outcome::where('treatment_worked', 'improved')->count();
        $escalated = Outcome::where('ai_outcome_label', 'escalated')->count();

        return [
            'total' => $total,
            'improved' => $improved,
            'escalated' => $escalated,
        ];
    }
}
