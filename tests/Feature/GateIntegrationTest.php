<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use RoundlyConsulting\Teams\Facades\Teams;
use RoundlyConsulting\Teams\Models\Team;
use RoundlyConsulting\Teams\Tests\User;

beforeEach(function () {
    Teams::roles()->register('manager', 'Manager', ['manage-billing']);
});

it('allows a permitted ability through the gate', function () {
    $team = Team::factory()->create();
    $user = User::create();
    $team->addMember($user, 'manager');

    expect(Gate::forUser($user)->allows('teams.manage-billing', $team))->toBeTrue();
});

it('denies a missing permission through the gate', function () {
    $team = Team::factory()->create();
    $user = User::create();
    $team->addMember($user, 'manager');

    expect(Gate::forUser($user)->allows('teams.delete-everything', $team))->toBeFalse();
});

it('ignores abilities outside the configured prefix', function () {
    $team = Team::factory()->create();
    $user = User::create();
    $team->addMember($user, 'manager');

    expect(Gate::forUser($user)->allows('unrelated.ability', $team))->toBeFalse();
});

it('ignores prefixed abilities when no team is passed', function () {
    $user = User::create();

    expect(Gate::forUser($user)->allows('teams.manage-billing'))->toBeFalse();
});

it('authorizes the owner ability for the owner only', function () {
    $owner = User::create();
    $other = User::create();
    $team = Team::factory()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);
    $team->addMember($owner, 'admin');

    expect(Gate::forUser($owner)->allows('teams.owner', $team))->toBeTrue()
        ->and(Gate::forUser($other)->allows('teams.owner', $team))->toBeFalse();
});

it('falls through the owner branch when no team is passed', function () {
    $user = User::create();

    expect(Gate::forUser($user)->allows('teams.owner'))->toBeFalse();
});

it('refuses the owner ability to an owner who is no longer a member', function () {
    $owner = User::create();
    $team = Team::factory()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);

    expect(Gate::forUser($owner)->allows('teams.owner', $team))->toBeFalse();

    $team->addMember($owner, 'admin');
    expect(Gate::forUser($owner)->allows('teams.owner', $team))->toBeTrue();

    $team->removeMember($owner);
    expect(Gate::forUser($owner)->allows('teams.owner', $team))->toBeFalse();
});

it('refuses the owner ability to an owner whose membership expired', function () {
    $owner = User::create();
    $team = Team::factory()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);
    $team->addMember($owner, 'admin', expiresAt: now()->subMinute());

    expect(Gate::forUser($owner)->allows('teams.owner', $team))->toBeFalse();
});

it('grants nothing on a trashed team', function () {
    $owner = User::create();
    $manager = User::create();
    $team = Team::factory()->create([
        'owner_type' => $owner->getMorphClass(),
        'owner_id' => $owner->getKey(),
    ]);
    $team->addMember($owner, 'admin');
    $team->addMember($manager, 'manager');

    $team->delete();

    expect(Gate::forUser($owner)->allows('teams.owner', $team))->toBeFalse()
        ->and(Gate::forUser($manager)->allows('teams.manage-billing', $team))->toBeFalse();
});
