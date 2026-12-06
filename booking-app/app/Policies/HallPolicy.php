<?php

namespace App\Policies;

use App\Models\Hall;
use App\Models\User;

class HallPolicy
{
    public function create(User $user): bool
    {
        return $user->hasPermission('halls.manage');
    }

    /** Details, hours, equipment and photos. */
    public function update(User $user, Hall $hall): bool
    {
        return $user->hasPermission('halls.manage')
            || ($user->hasPermission('halls.manage_assigned') && $user->manages($hall));
    }

    /** Managers, approval policy and administrative status. */
    public function administer(User $user, Hall $hall): bool
    {
        return $user->hasPermission('halls.manage');
    }

    public function block(User $user, Hall $hall): bool
    {
        return $user->hasPermission('blocks.manage')
            && ($user->hasPermission('halls.manage') || $user->manages($hall));
    }
}
