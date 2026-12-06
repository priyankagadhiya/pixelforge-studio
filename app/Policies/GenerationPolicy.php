<?php

namespace App\Policies;

use App\Models\Generation;
use App\Models\User;

class GenerationPolicy
{
    /**
     * A generation, and its image, belong to the user who requested it.
     */
    public function view(User $user, Generation $generation): bool
    {
        return $generation->user_id === $user->id;
    }
}
