<?php

namespace App\Policies;

use App\Models\TicketAgent;
use App\Models\User;

class TicketAgentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_owner === true;
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, TicketAgent $agent): bool
    {
        return $this->viewAny($user);
    }
}
