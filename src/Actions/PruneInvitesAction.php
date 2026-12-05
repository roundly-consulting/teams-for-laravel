<?php

declare(strict_types=1);

namespace RoundlyConsulting\Teams\Actions;

use RoundlyConsulting\Teams\Support\InviteModel;

final readonly class PruneInvitesAction
{
    /**
     * Force-delete invites that expired more than a month ago, revoked and exhausted
     * (soft-deleted) ones included. Eloquent's builder `forceDelete()` skips global
     * scopes anyway; `withTrashed()` says so instead of relying on it.
     */
    public function execute(): int
    {
        return InviteModel::query()
            ->withTrashed()
            ->where('expires_at', '<=', now()->subMonth())
            ->forceDelete();
    }
}
