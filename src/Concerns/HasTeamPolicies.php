<?php

declare(strict_types=1);

namespace RoundlyConsulting\Teams\Concerns;

use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Teams\Models\Team;

/**
 * Helpers for hand-written team-scoped policies, keeping policy methods terse.
 */
trait HasTeamPolicies
{
    /**
     * The owner of a live team who is still an active member of it — see Team::ownerCanAct().
     */
    protected function owns(Model $user, Team $team): bool
    {
        return $team->ownerCanAct($user);
    }

    protected function allows(Model $user, Team $team, string $permission): bool
    {
        return $team->memberHasPermission($user, $permission);
    }
}
