<?php

declare(strict_types=1);

namespace RoundlyConsulting\Teams\Actions;

use RoundlyConsulting\Teams\Events\TeamMoved;
use RoundlyConsulting\Teams\Models\Team;
use RoundlyConsulting\Teams\Support\TeamHierarchy;
use RoundlyConsulting\Teams\Support\TeamModel;

/**
 * Place a team under `$parent`, or detach it to a root with null. Needs
 * `teams.nesting.enabled`; a cycle or a subtree pushed past `teams.nesting.max_depth`
 * throws TeamHierarchyException and changes nothing.
 *
 * The team, the new parent and every ancestor of the new parent (the guard's walk) are
 * locked for the transaction, so two concurrent moves that would each be fine alone (A
 * under B and B under A, or a ring through four teams) cannot both commit into a cycle:
 * the later one waits, then sees the earlier one's parent change. Two such moves that lock
 * in opposite orders deadlock; the engine aborts one, the transaction runs it again (up to
 * three attempts), and the retry fails the cycle check.
 */
final readonly class MoveTeamAction
{
    public function execute(Team $team, ?Team $parent): Team
    {
        return $team->getConnection()->transaction(function () use ($team, $parent): Team {
            TeamModel::query()
                ->withTrashed()
                ->whereKey(array_values(array_filter([$team->getKey(), $parent?->getKey()], static fn (mixed $key): bool => $key !== null)))
                ->lockForUpdate()
                ->get();

            $previous = $team->getRawOriginal(TeamHierarchy::PARENT_COLUMN);

            if ($parent === null) {
                $team->parent()->dissociate();
            } else {
                $team->parent()->associate($parent);
            }

            $team->save();

            TeamMoved::dispatch($team, $parent, is_int($previous) || is_string($previous) ? $previous : null);

            return $team;
        }, 3);
    }
}
