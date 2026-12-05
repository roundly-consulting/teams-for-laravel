<?php

declare(strict_types=1);

use RoundlyConsulting\Teams\Actions\PruneInvitesAction;
use RoundlyConsulting\Teams\Models\Invite;

it('force-deletes invites that expired over a month ago', function () {
    $stale = Invite::factory()->create(['expires_at' => now()->subMonths(2)]);
    $recent = Invite::factory()->create(['expires_at' => now()->subDays(2)]);

    $pruned = app(PruneInvitesAction::class)->execute();

    expect($pruned)->toBe(1)
        ->and(Invite::withTrashed()->find($stale->id))->toBeNull()
        ->and(Invite::find($recent->id))->not->toBeNull();
});

it('force-deletes revoked and exhausted invites that expired over a month ago', function () {
    $revoked = Invite::factory()->create(['expires_at' => now()->subMonths(2)]);
    $revoked->delete();
    $recentlyRevoked = Invite::factory()->create(['expires_at' => now()->subDays(2)]);
    $recentlyRevoked->delete();

    $pruned = app(PruneInvitesAction::class)->execute();

    expect($pruned)->toBe(1)
        ->and(Invite::withTrashed()->find($revoked->id))->toBeNull()
        ->and(Invite::withTrashed()->find($recentlyRevoked->id))->not->toBeNull();
});
