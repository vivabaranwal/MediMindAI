<?php

namespace App\Policies;

use App\Models\Prescription;
use App\Models\User;

class PrescriptionPolicy
{
    use Concerns;

    /** Doctors see drafts; front desk and admins see a prescription only once a doctor approved it. */
    public function view(User $user, Prescription $prescription): bool
    {
        if ($this->isClinician($user)) {
            return true;
        }

        return $prescription->doctor_approved && $user->hasAnyRole(['front_desk', 'clinic_admin']);
    }
}
