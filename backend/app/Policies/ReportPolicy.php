<?php

namespace App\Policies;

use App\Models\Report;
use App\Models\User;

class ReportPolicy
{
    use Concerns;

    public function view(User $user, Report $report): bool
    {
        return $this->isStaff($user) || $this->ownsPatient($user, $report->patient_id);
    }

    /** The extracted text is clinical working material: clinicians and the uploading desk/admin only. */
    public function viewText(User $user, Report $report): bool
    {
        return $this->isStaff($user);
    }

    public function delete(User $user, Report $report): bool
    {
        return $this->isStaff($user);
    }
}
