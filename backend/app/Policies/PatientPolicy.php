<?php

namespace App\Policies;

use App\Models\Patient;
use App\Models\User;

class PatientPolicy
{
    use Concerns;

    public function view(User $user, Patient $patient): bool
    {
        return $this->isStaff($user) || $this->ownsPatient($user, $patient->id);
    }

    public function update(User $user, Patient $patient): bool
    {
        return $this->isStaff($user);
    }
}
