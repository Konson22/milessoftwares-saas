<?php

namespace App\Policies;

use App\Models\Resource;
use App\Models\User;

class ResourcePolicy
{
    public function create(User $user): bool
    {
        return $user->hasPermission('resources.manage');
    }

    /** Details, hours, rules and photos. */
    public function update(User $user, Resource $resource): bool
    {
        return $user->hasPermission('resources.manage')
            || ($user->hasPermission('resources.manage_assigned') && $user->manages($resource));
    }

    /** Managers, approval policy, units and administrative status. */
    public function administer(User $user, Resource $resource): bool
    {
        return $user->hasPermission('resources.manage');
    }

    public function block(User $user, Resource $resource): bool
    {
        return $user->hasPermission('blocks.manage')
            && ($user->hasPermission('resources.manage') || $user->manages($resource));
    }
}
