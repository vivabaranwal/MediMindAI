<?php

namespace App\Repositories\Contracts;

interface AnalyticsRepositoryInterface
{
    public function getCompletedEncountersCount(int $doctorId): int;

    public function getAverageEncounterDuration(int $doctorId): float;

    public function getAppointmentsCountByDate(string $date): int;

    public function getNoShowCountByDate(string $date): int;

    /** Seconds from check-in to consultation start, or null when no encounter has started. */
    public function getAverageWaitingTimeByDate(string $date): ?float;

    public function getCompletedEncountersTotal(): int;

    public function getOutcomeSummary(): array;
}
