<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RoundlyConsulting\Teams\Exceptions\TeamHierarchyException;
use RoundlyConsulting\Teams\Facades\Teams;
use RoundlyConsulting\Teams\Models\Team;
use RoundlyConsulting\Testing\Database\DriverMatrix;

/**
 * Two moves that are each fine alone must not both commit into a ring. Start from
 * A under B and C under D, then move B under C and D under A at once: each move's
 * ancestor walk sees the other's parent change only after it commits, so plain reads
 * let both pass and the tree closes into A → B → C → D → A.
 *
 * The second session is a second connection in this process. It runs the B-under-C move
 * inside a transaction it keeps open, holding its locks; the default connection then
 * tries D under A with a short lock timeout. The walk locks every team on the new
 * parent's chain, so the second move waits on D and times out instead of committing.
 */
it('refuses a concurrent move that would close a cycle', function (): void {
    config()->set('teams.nesting.enabled', true);
    config()->set('database.connections.teams_race', DriverMatrix::connectionConfig());

    $a = Team::factory()->create(['name' => 'A']);
    $b = Team::factory()->create(['name' => 'B']);
    $c = Team::factory()->create(['name' => 'C']);
    $d = Team::factory()->create(['name' => 'D']);

    Teams::for($a)->moveUnder($b);
    Teams::for($c)->moveUnder($d);

    $default = DB::getDefaultConnection();
    $race = DB::connection('teams_race');

    try {
        DB::setDefaultConnection('teams_race');
        $race->beginTransaction();

        Teams::for(Team::query()->findOrFail($b->getKey()))->moveUnder(Team::query()->findOrFail($c->getKey()));

        DB::setDefaultConnection($default);
        DB::statement("set lock_timeout = '300ms'");

        expect(fn () => Teams::for(Team::query()->findOrFail($d->getKey()))->moveUnder(Team::query()->findOrFail($a->getKey())))
            ->toThrow(QueryException::class, 'lock timeout');

        $race->commit();
    } finally {
        DB::setDefaultConnection($default);
        DB::statement('reset lock_timeout');

        if ($race->transactionLevel() > 0) {
            $race->rollBack();
        }

        DB::purge('teams_race');
    }

    // Once the first move has committed, the second is a plain cycle.
    expect(fn () => Teams::for(Team::query()->findOrFail($d->getKey()))->moveUnder(Team::query()->findOrFail($a->getKey())))
        ->toThrow(TeamHierarchyException::class);

    $parents = Team::query()->pluck('parent_id', 'id')->all();

    expect($parents[$a->getKey()])->toEqual($b->getKey())
        ->and($parents[$b->getKey()])->toEqual($c->getKey())
        ->and($parents[$c->getKey()])->toEqual($d->getKey())
        ->and($parents[$d->getKey()])->toBeNull();
})->skip(fn (): bool => DriverMatrix::driver() !== 'pgsql', 'needs two PostgreSQL sessions');
