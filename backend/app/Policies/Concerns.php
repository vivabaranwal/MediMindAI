<?php

namespace App\Policies;

use App\Models\User;

/**
 * Shared role checks. The deployment is one clinic (there is no clinic_id in the schema), so "ownership"
 * means: clinic staff in the right role, or, for the patient role, the patient's own record only.
 */
trait Concerns
{
    protected function isStaff(User $user): bool
    {
        return $user->hasAnyRole(['front_desk', 'doctor', 'clinic_admin', 'super_admin']);
    }

    protected function isClinician(User $user): bool
    {
        return $user->hasAnyRole(['doctor', 'super_admin']);
    }

    protected function ownsPatient(User $user, ?int $patientId): bool
    {
        return $patientId !== null && $user->hasRole('patient')
            && \App\Models\Patient::whereKey($patientId)->where('user_id', $user->id)->exists();
    }
}
