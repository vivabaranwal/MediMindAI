<?php

namespace App\Policies;

use App\Models\Encounter;
use App\Models\User;

class EncounterPolicy
{
    use Concerns;

    public function view(User $user, Encounter $encounter): bool
    {
        return $this->isClinician($user);
    }
}
