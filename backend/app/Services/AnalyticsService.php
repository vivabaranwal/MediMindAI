<?php

namespace App\Services;

use App\Repositories\Contracts\AnalyticsRepositoryInterface;

class AnalyticsService
{
    protected AnalyticsRepositoryInterface $analyticsRepository;

    public function __construct(AnalyticsRepositoryInterface $analyticsRepository)
    {
        $this->analyticsRepository = $analyticsRepository;
    }

    public function getDoctorMetrics(int $doctorId): array
    {
        $completedEncounters = $this->analyticsRepository->getCompletedEncountersCount($doctorId);
        $avgDurationSeconds = $this->analyticsRepository->getAverageEncounterDuration($doctorId);
        
        return [
            'completed_encounters_count' => $completedEncounters,
            'average_consultation_duration_minutes' => round($avgDurationSeconds / 60, 2),
        ];
    }

    public function getClinicMetrics(): array
    {
        $today = date('Y-m-d');
        $totalAppointments = $this->analyticsRepository->getAppointmentsCountByDate($today);
        $noShowCount = $this->analyticsRepository->getNoShowCountByDate($today);
        $avgWaitSeconds = $this->analyticsRepository->getAverageWaitingTimeByDate($today);

        $noShowRate = $totalAppointments > 0 ? round(($noShowCount / $totalAppointments) * 100, 2) : 0.0;

        return [
            'total_appointments_today' => $totalAppointments,
            // Whole minutes, or null when no visit has started today (shown as "—", never as 0).
            'average_waiting_time_minutes' => $avgWaitSeconds === null ? null : (int) round($avgWaitSeconds / 60),
            'no_show_rate_percentage' => $noShowRate,
            'completed_encounters_total' => $this->analyticsRepository->getCompletedEncountersTotal(),
        ];
    }

    public function getOutcomeTrends(): array
    {
        $summary = $this->analyticsRepository->getOutcomeSummary();
        $total = $summary['total'];
        $improved = $summary['improved'];
        $escalated = $summary['escalated'];

        $recoveryRate = $total > 0 ? round(($improved / $total) * 100, 2) : 0.0;
        $escalationRate = $total > 0 ? round(($escalated / $total) * 100, 2) : 0.0;

        return [
            'total_outcomes' => $total,
            'recovery_rate_percentage' => $recoveryRate,
            'escalation_rate_percentage' => $escalationRate,
        ];
    }
}
