<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Teams\Actions\RequestToJoinAction;
use RoundlyConsulting\Teams\DataTransferObjects\RequestToJoinData;
use RoundlyConsulting\Teams\Enums\JoinPolicy;
use RoundlyConsulting\Teams\Enums\JoinRequestStatus;
use RoundlyConsulting\Teams\Events\JoinRequestCreated;
use RoundlyConsulting\Teams\Exceptions\TeamsException;
use RoundlyConsulting\Teams\Facades\Teams;
use RoundlyConsulting\Teams\Models\JoinRequest;
use RoundlyConsulting\Teams\Models\Team;
use RoundlyConsulting\Teams\Tests\User;
use RoundlyConsulting\Testing\Concurrency\Racer;

it('creates a pending request and fires an event', function (): void {
    Event::fake(JoinRequestCreated::class);

    $team = Team::factory()->create();
    $user = User::create();

    $request = app(RequestToJoinAction::class)->execute(new RequestToJoinData(
        team: $team,
        requester: $user,
        message: 'Please add me',
    ));

    expect($request)->toBeInstanceOf(JoinRequest::class)
        ->status->toBe(JoinRequestStatus::Pending)
        ->message->toBe('Please add me');

    Event::assertDispatched(fn (JoinRequestCreated $e) => $e->joinRequest->is($request));
});

it('returns the existing pending request on a repeat call', function (): void {
    $team = Team::factory()->create();
    $user = User::create();

    $action = app(RequestToJoinAction::class);

    $first = $action->execute(new RequestToJoinData(team: $team, requester: $user));
    $second = $action->execute(new RequestToJoinData(team: $team, requester: $user));

    expect($second->is($first))->toBeTrue()
        ->and(JoinRequest::query()->count())->toBe(1);
});

it('persists an expiry when one is supplied', function (): void {
    $team = Team::factory()->create();
    $user = User::create();
    $expiresAt = now()->addDays(14);

    $request = app(RequestToJoinAction::class)->execute(new RequestToJoinData(
        team: $team,
        requester: $user,
        expiresAt: $expiresAt,
    ));

    expect($request->expires_at)->not->toBeNull()
        ->and($request->expires_at->toDateString())->toBe($expiresAt->toDateString());
});

it('defaults to a null expiry when none is supplied', function (): void {
    $team = Team::factory()->create();
    $user = User::create();

    $request = app(RequestToJoinAction::class)->execute(new RequestToJoinData(
        team: $team,
        requester: $user,
    ));

    expect($request->expires_at)->toBeNull();
});

it('leaves no request behind when the auto-approval fails', function (): void {
    $team = Team::factory()->create();
    Teams::for($team)->settings()->setJoinPolicy(JoinPolicy::Open)->setMaxSeats(1);
    $team->addMember(User::create(), 'user');

    expect(fn () => app(RequestToJoinAction::class)->execute(new RequestToJoinData(team: $team, requester: User::create())))
        ->toThrow(TeamsException::class, 'seat limit');

    expect(JoinRequest::query()->count())->toBe(0);
});

it('leaves one pending request when two requests for a team race', function (): void {
    $team = Team::factory()->create();
    $user = User::create();
    $teamKey = $team->getKey();
    $userKey = $user->getKey();

    DB::beginTransaction();

    $first = app(RequestToJoinAction::class)->execute(new RequestToJoinData(team: $team, requester: $user));

    $racer = (new Racer)
        ->run(fn (): string => (string) app(RequestToJoinAction::class)->execute(new RequestToJoinData(
            team: Team::query()->findOrFail($teamKey),
            requester: User::query()->findOrFail($userKey),
        ))->getKey())
        ->waitUntilBlockedOrDone();

    DB::commit();

    expect($racer->outcome())->toBe((string) $first->getKey())
        ->and(JoinRequest::query()->count())->toBe(1);
})->skip(fn (): bool => ! Racer::available(), 'needs a real engine and pcntl + posix');
