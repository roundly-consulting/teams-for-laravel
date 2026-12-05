<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use RoundlyConsulting\Teams\Models\Invite;
use RoundlyConsulting\Teams\Models\JoinRequest;
use RoundlyConsulting\Teams\Models\Team;
use RoundlyConsulting\Teams\Tests\User;
use RoundlyConsulting\Testing\Database\DriverMatrix;

/**
 * MySQL's TIMESTAMP ends at 2038-01-19, so a host date past it failed the insert on every
 * expiry column. They are DATETIME since 0009 (PostgreSQL and SQLite never had the limit).
 */
it('stores expiries and start dates past 2038', function (): void {
    $farOff = Carbon::parse('2040-01-01 12:00:00');

    $team = Team::factory()->create();
    $user = User::create();

    $member = $team->addMember($user, 'user');
    $member->forceFill(['expires_at' => $farOff, 'starts_at' => $farOff])->save();

    $invite = Invite::factory()->for($team)->create(['expires_at' => $farOff]);
    $request = JoinRequest::factory()->for($team)->create(['expires_at' => $farOff]);

    expect($member->fresh()?->expires_at?->toDateTimeString())->toBe('2040-01-01 12:00:00')
        ->and($member->fresh()?->starts_at?->toDateTimeString())->toBe('2040-01-01 12:00:00')
        ->and($invite->fresh()?->expires_at?->toDateTimeString())->toBe('2040-01-01 12:00:00')
        ->and($request->fresh()?->expires_at?->toDateTimeString())->toBe('2040-01-01 12:00:00');
})->skip(fn (): bool => ! in_array(DriverMatrix::driver(), ['mysql', 'mariadb'], true), 'the TIMESTAMP limit is MySQL-only');
